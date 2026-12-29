<?php

namespace App\Services\Payroll;

use App\Models\PayItem;
use App\Models\Payroll;
use App\Models\PayrollAdjustment;
use App\Models\PayrollEntry;
use App\Models\Payslip;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Support\Money;
use App\Support\PayrollCalculator;
use App\Support\Permissions;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Taking less than the rules make, and removing a deduction. Whoever prepares payroll asks, with a reason,
 * and all of it is taken until someone else approves. Only the owner needs nobody.
 */
class Deductions
{
    public function __construct(private PayrollService $service, private PayrollNotices $notices, private AuditLogger $audit) {}

    /**
     * @param  int|null  $amount  what is taken instead; null for all of it again
     * @param  bool  $remove  a deduction that was added by hand goes away
     * @param  int  $seen  the version whoever asks had on the screen
     */
    public function ask(Payroll $payroll, Payslip $slip, string $key, ?int $amount, bool $remove, ?string $reason, WorkspaceMember $member, User $by, int $seen): Payroll
    {
        $made = null;
        $payroll = $this->service->edit($payroll, function (Payroll $payroll) use ($slip, $key, $amount, $remove, $reason, $member, $by, $seen, &$made) {
            abort_if($payroll->version !== $seen, 409, 'This payroll changed since you opened it. Look at it once more.');
            $slip = $payroll->payslips()->findOrFail($slip->id);
            $line = $remove ? self::lineOf($slip, $key) : $this->line($slip, $key);
            abort_unless($line && $slip->user_id && PayrollCalculator::canAgree($line, $payroll->frozen['items'] ?? []), 422, 'That cannot be changed here.');
            abort_if($remove && ! str_starts_with($key, 'entry-'), 422, 'Only a deduction that was added by hand can be removed.');
            abort_if($payroll->adjustments()->where('user_id', $slip->user_id)->where('line', $key)->where('status', PayrollAdjustment::WAITING)->exists(), 422, 'A change of this deduction already waits for approval.');

            $was = $line['agreed']['was'] ?? $line['amount'];
            $amount = $remove ? 0 : $amount;
            abort_if($amount === null && ! isset($line['agreed']), 422, 'All of it is taken already.');
            // One that comes to nothing can still be a mistake to take out.
            if (! $remove && $amount !== null && $amount >= $was) {
                throw ValidationException::withMessages(['amount' => 'Enter less than what was worked out.']);
            }
            // Taking more than is taken now does nobody a favour. The same again does: it would count for all
            // that was added to the deduction since somebody approved.
            $free = $member->role === WorkspaceMember::OWNER || $amount === null || (! $remove && $amount > $line['amount']);
            $made = $payroll->adjustments()->create([
                'user_id' => $slip->user_id, 'line' => $key, 'label' => $line['label'], 'currency' => $slip->currency,
                'was' => $was, 'amount' => $amount, 'removes' => $remove, 'reason' => $reason, 'created_by' => $by->id,
                ...($free ? ['status' => PayrollAdjustment::APPROVED, 'decided_by' => $by->id, 'decided_at' => now()] : ['status' => PayrollAdjustment::WAITING]),
            ]);
            if ($free) {
                $this->carryOut($payroll, $made);
            }
        });
        $workspace = $payroll->workspace;
        $waits = $made->status === PayrollAdjustment::WAITING;
        $this->audit->record($waits ? 'payroll.deduction_asked' : 'payroll.deduction_changed', $workspace, $by, ['payroll' => $payroll->name, 'member_id' => $slip->user_id], $payroll);
        if ($waits) {
            $deciders = WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->get()->filter(fn (WorkspaceMember $other) => $this->mayDecide($other, $made))->pluck('user_id');
            $this->notices->tell($workspace, $deciders, 'deduction-asked', $this->tag($made), $by);
        }

        return $payroll;
    }

    /** @param  int  $seen  what the deduction was worked out as on the screen of whoever decides */
    public function decide(Workspace $workspace, PayrollAdjustment $row, WorkspaceMember $member, User $by, bool $approve, int $seen, ?string $note): PayrollAdjustment
    {
        abort_unless($this->mayDecide($member, $row), 403, 'Someone else has to decide on this.');
        $this->assertWaiting($row->fresh());
        $payroll = $this->service->edit($row->payroll, function (Payroll $payroll) use (&$row, $by, $approve, $seen, $note) {
            $row = $payroll->adjustments()->findOrFail($row->id);
            $this->assertWaiting($row);
            $data = ['status' => $approve ? PayrollAdjustment::APPROVED : PayrollAdjustment::DECLINED, 'decided_by' => $by->id, 'decided_at' => now(), 'note' => $note];
            if ($approve) {
                $slip = $payroll->payslips()->where('user_id', $row->user_id)->first();
                $line = $slip ? self::lineOf($slip, $row->line) : null;
                $was = $line ? $line['agreed']['was'] ?? $line['amount'] : null;
                abort_if($was === null || $slip->currency !== $row->currency, 422, 'That deduction is not in the payroll any more. Decline it.');
                abort_if($was !== $seen, 409, 'The deduction changed since you opened this. Look at it once more.');
                abort_if(! $row->removes && $row->amount >= $was, 422, 'The deduction is not larger than that any more. Decline it.');
                // What it is measured against is what they saw when they approved.
                $data['was'] = $was;
            }
            $row->update($data);
            if ($approve) {
                $this->carryOut($payroll, $row);
            }
        });
        $this->audit->record('payroll.deduction_decided', $workspace, $by, ['payroll' => $payroll->name, 'member_id' => $row->user_id, 'approved' => $approve], $payroll);
        $this->notices->settled($workspace, $this->tag($row));
        $this->notices->tell($workspace, array_filter([$row->created_by]), $approve ? 'deduction-approved' : 'deduction-declined', $this->tag($row), $by);
        $this->notices->changed($workspace);

        return $row;
    }

    /** Taken back while nobody decided. All of the deduction stays. */
    public function withdraw(Payroll $payroll, PayrollAdjustment $row, User $by): Payroll
    {
        $payroll = $this->service->edit($payroll, function (Payroll $payroll) use ($row) {
            $fresh = $payroll->adjustments()->findOrFail($row->id);
            $this->assertWaiting($fresh);
            $fresh->update(['status' => PayrollAdjustment::WITHDRAWN]);
        });
        $this->audit->record('payroll.deduction_withdrawn', $payroll->workspace, $by, ['payroll' => $payroll->name, 'member_id' => $row->user_id], $payroll);
        $this->notices->settled($payroll->workspace, $this->tag($row));

        return $payroll;
    }

    /** The owner always. Nobody else on what they asked for themself, or on their own pay. */
    public function mayDecide(WorkspaceMember $member, PayrollAdjustment $row): bool
    {
        return $member->role === WorkspaceMember::OWNER
            || ($member->allows(Permissions::PAYROLL_DEDUCTIONS) && ! in_array((int) $member->user_id, [$row->user_id, $row->created_by], true));
    }

    /** @return Collection<int, PayrollAdjustment> what waits for this person */
    public function waitingFor(Workspace $workspace, WorkspaceMember $member): Collection
    {
        if (! $member->allows(Permissions::PAYROLL_DEDUCTIONS)) {
            return collect();
        }

        return PayrollAdjustment::query()->with(['payroll', 'user', 'creator', 'decider'])->where('status', PayrollAdjustment::WAITING)
            ->whereHas('payroll', fn ($query) => $query->where('workspace_id', $workspace->id)->where('status', Payroll::DRAFT))
            ->orderBy('id')->get()->filter(fn (PayrollAdjustment $row) => $this->mayDecide($member, $row))->values()->toBase();
    }

    /**
     * The deduction itself, or what one entry has a part in: several of a pay item by the unit make one line
     * together, and an entry that comes to nothing makes none. Null when it is not there any more.
     *
     * @return array<string, mixed>|null
     */
    public static function lineOf(Payslip $slip, string $key): ?array
    {
        $lines = collect($slip->figures['lines'] ?? []);
        if (($line = $lines->firstWhere('key', $key)) || ! str_starts_with($key, 'entry-')) {
            return $line;
        }
        $entries = PayrollEntry::query()->where('payroll_id', $slip->payroll_id)->where('user_id', $slip->user_id)->where('kind', PayItem::DEDUCTION)->get();
        if (! $entry = $entries->find((int) substr($key, strlen('entry-')))) {
            return null;
        }
        $whole = $entry->pay_item_id ? $lines->firstWhere('key', 'item-'.$entry->pay_item_id) : null;
        $units = $entries->where('pay_item_id', $entry->pay_item_id)->sum('quantity');

        return [
            'kind' => 'deduction', 'key' => $key, 'label' => $entry->label, 'code' => null,
            'amount' => $whole && $units > 0 ? Money::share($whole['amount'], (int) round($entry->quantity * 100), (int) round($units * 100)) : 0,
            'how' => $entry->quantity ? rtrim(rtrim(number_format($entry->quantity, 2, '.', ''), '0'), '.').($entry->quantity == 1 ? ' unit' : ' units') : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function line(Payslip $slip, string $key): ?array
    {
        return collect($slip->figures['lines'] ?? [])->firstWhere('key', $key);
    }

    /** The smaller amount is read when the payroll is worked out. Only an entry has to go. */
    private function carryOut(Payroll $payroll, PayrollAdjustment $row): void
    {
        if ($row->removes) {
            PayrollEntry::query()->where('payroll_id', $payroll->id)->where('user_id', $row->user_id)->where('kind', PayItem::DEDUCTION)
                ->whereKey((int) substr($row->line, strlen('entry-')))->delete();
        }
    }

    private function assertWaiting(PayrollAdjustment $row): void
    {
        abort_unless($row->status === PayrollAdjustment::WAITING, 409, 'This was already settled.');
    }

    private function tag(PayrollAdjustment $row): string
    {
        return self::tagOf($row->id);
    }

    public static function tagOf(int $id): string
    {
        return 'deduction-'.$id;
    }
}
