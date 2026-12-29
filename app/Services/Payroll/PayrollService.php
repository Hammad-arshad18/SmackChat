<?php

namespace App\Services\Payroll;

use App\Models\PayAccount;
use App\Models\Payroll;
use App\Models\PayrollAdjustment;
use App\Models\PayrollEntry;
use App\Models\PayrollSetting;
use App\Models\PaySchedule;
use App\Models\Payslip;
use App\Models\PayTerm;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Support\PayrollCalculator;
use App\Support\Permissions;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What can happen to a payroll: draft, submitted, approved, paid, or cancelled before it is paid.
 * Every change locks the company's payroll settings, so there is one at a time: two drafts cannot
 * take the same loan installment, and nobody approves figures that are being worked out again.
 */
class PayrollService
{
    public function __construct(private PayrollBuilder $builder, private PayrollNotices $notices, private AuditLogger $audit) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function locked(Workspace $workspace, Closure $change): mixed
    {
        return DB::transaction(function () use ($workspace, $change) {
            PayrollSetting::query()->where('workspace_id', $workspace->id)->lockForUpdate()->first();

            return $change();
        });
    }

    // ---- making one --------------------------------------------------------------------------

    /**
     * The period to start next: after the last payroll, or the one that ended last when there is none.
     *
     * @return array{string, string}
     */
    public function duePeriod(PaySchedule $schedule, string $today): array
    {
        $last = $this->regular($schedule)->max('period_to');

        return $last ? $schedule->periods()->after(substr($last, 0, 10)) : $schedule->periods()->before($today);
    }

    /**
     * Periods of the last year that ended and have no payroll, newest first, with how many people had a salary then.
     *
     * @param  Collection<int, PayTerm>  $terms  from termsOfMembers()
     * @return list<array{period_from: string, period_to: string, people: int}>
     */
    public function pastPeriods(PaySchedule $schedule, string $today, Collection $terms): array
    {
        $taken = $this->regular($schedule)->get(['id', 'period_from', 'period_to'])
            ->map(fn (Payroll $payroll) => [$payroll->period_from->toDateString(), $payroll->period_to->toDateString()]);

        return collect($schedule->periods()->between(Carbon::parse($today)->subYearNoOverflow()->toDateString(), $today))
            ->filter(fn (array $period) => $period[1] < $today && ! $taken->contains(fn (array $other) => $other[0] <= $period[1] && $other[1] >= $period[0]))
            ->reverse()
            ->map(fn (array $period) => [
                'period_from' => $period[0],
                'period_to' => $period[1],
                'people' => $terms->filter(fn (PayTerm $term) => $term->effective_from->toDateString() <= $period[1])
                    ->unique('user_id')->where('pay_schedule_id', $schedule->id)->count(),
            ])->values()->all();
    }

    /** @return Collection<int, PayTerm> what everyone who works here earns and earned, newest first, without the amounts */
    public function termsOfMembers(Workspace $workspace): Collection
    {
        return PayTerm::query()->where('workspace_id', $workspace->id)
            ->whereIn('user_id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->select('user_id'))
            ->orderByDesc('effective_from')->get(['id', 'user_id', 'pay_schedule_id', 'effective_from']);
    }

    /** The regular payrolls of a schedule that count. */
    private function regular(PaySchedule $schedule): HasMany
    {
        return $schedule->payrolls()->where('kind', Payroll::REGULAR)->where('status', '!=', Payroll::CANCELLED);
    }

    public function createRegular(Workspace $workspace, PaySchedule $schedule, string $date, ?string $payOn, User $by): Payroll
    {
        [$from, $to] = $schedule->periods()->around($date);

        return $this->create($workspace, $by, [
            'pay_schedule_id' => $schedule->id,
            'kind' => Payroll::REGULAR,
            'name' => $this->periodName($from, $to),
            'period_from' => $from,
            'period_to' => $to,
            'pay_on' => $payOn ?? Carbon::parse($to)->addDays($schedule->pay_after_days)->toDateString(),
        ], [], function () use ($workspace, $schedule, $from, $to) {
            $clash = Payroll::query()->where('workspace_id', $workspace->id)->where('kind', Payroll::REGULAR)->where('pay_schedule_id', $schedule->id)
                ->where('status', '!=', Payroll::CANCELLED)->whereDate('period_from', '<=', $to)->whereDate('period_to', '>=', $from)->exists();
            if ($clash) {
                throw ValidationException::withMessages(['date' => 'There is already a payroll for that period.']);
            }
        });
    }

    /** @param  list<int>  $people */
    public function createExtra(Workspace $workspace, string $name, string $payOn, array $people, User $by): Payroll
    {
        return $this->create($workspace, $by, ['kind' => Payroll::EXTRA, 'name' => $name, 'period_from' => $payOn, 'period_to' => $payOn, 'pay_on' => $payOn], $people);
    }

    /** The last pay of someone who leaves: from where the last payroll stopped, up to their last day. */
    public function createSettlement(Workspace $workspace, User $person, string $lastDay, ?string $payOn, User $by): Payroll
    {
        $terms = PayTerm::query()->with('schedule')->where('workspace_id', $workspace->id)->where('user_id', $person->id)->orderBy('effective_from')->get();
        $current = $terms->last(fn (PayTerm $term) => $term->effective_from->toDateString() <= $lastDay);
        if (! $current) {
            throw ValidationException::withMessages(['user_id' => 'Set their salary first.']);
        }

        $paid = Payslip::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->where('status', '!=', Payslip::LEFT_OUT)
            ->whereHas('payroll', fn ($query) => $query->whereIn('kind', [Payroll::REGULAR, Payroll::SETTLEMENT])->where('status', '!=', Payroll::CANCELLED))
            ->with('payroll')->get()->max(fn (Payslip $slip) => $slip->payroll->period_to->toDateString());
        $from = $paid ? Carbon::parse($paid)->addDay()->toDateString() : $current->schedule->periods()->around($lastDay)[0];
        $since = $this->builder->serviceSince($workspace, $person->id);

        return $this->create($workspace, $by, [
            'pay_schedule_id' => $current->pay_schedule_id,
            'kind' => Payroll::SETTLEMENT,
            'name' => 'Final settlement',
            'period_from' => min($from, $lastDay),
            'period_to' => $lastDay,
            'pay_on' => $payOn ?? $lastDay,
            'options' => [
                'salary' => $from <= $lastDay,
                // Paid for days after the last one: someone has to take that back by hand.
                'paid_until' => $from > $lastDay && $paid > $lastDay ? $paid : null,
                'service_from' => $since,
                'unused_days' => $this->builder->unusedLeave($workspace, $person, $lastDay, $since),
            ],
        ], [$person->id], function () use ($workspace, $person, $lastDay) {
            $open = Payslip::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)
                ->whereHas('payroll', fn ($query) => $query->where('kind', Payroll::SETTLEMENT)->where('status', '!=', Payroll::CANCELLED)->whereDate('period_to', '>=', $lastDay))->exists();
            if ($open) {
                throw ValidationException::withMessages(['user_id' => 'They already have a final settlement.']);
            }
            $account = PayAccount::query()->firstOrNew(['workspace_id' => $workspace->id, 'user_id' => $person->id], ['method' => 'bank']);
            $account->fill(['left_on' => $lastDay])->save();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $people  for a payroll that does not find its people by schedule
     */
    private function create(Workspace $workspace, User $by, array $data, array $people, ?Closure $check = null): Payroll
    {
        $payroll = $this->locked($workspace, function () use ($workspace, $by, $data, $people, $check) {
            $check?->__invoke();
            $settings = PayrollSetting::for($workspace);
            $last = Payroll::query()->where('workspace_id', $workspace->id)->whereNotNull('rates')->latest('id')->first();
            $payroll = Payroll::query()->create([
                ...$data,
                'workspace_id' => $workspace->id,
                'status' => Payroll::DRAFT,
                'version' => 1,
                'currency' => $settings->currency,
                // A place to start from. They are shown, and can be changed until it is submitted.
                'rates' => $last?->currency === $settings->currency ? $last->rates : [],
                'created_by' => $by->id,
            ]);
            $payroll->setRelation('workspace', $workspace);
            foreach (User::query()->whereKey($people)->get() as $person) {
                $payroll->payslips()->create(['workspace_id' => $workspace->id, 'user_id' => $person->id, 'name' => $person->name, 'currency' => $settings->currency, 'figures' => []]);
            }
            $this->builder->build($payroll);

            return $payroll;
        });
        $this->audit->record('payroll.created', $workspace, $by, ['payroll' => $payroll->name, 'kind' => $payroll->kind], $payroll);
        $this->notices->changed($workspace);

        return $payroll;
    }

    private function periodName(string $from, string $to): string
    {
        [$first, $last] = [Carbon::parse($from), Carbon::parse($to)];

        return $first->day === 1 && $last->isSameDay($first->copy()->endOfMonth())
            ? $first->format('F Y')
            : $first->format('j M').' – '.$last->format('j M Y');
    }

    // ---- working on a draft ------------------------------------------------------------------

    /** Changes a draft and works it out again. */
    public function edit(Payroll $payroll, ?Closure $change = null): Payroll
    {
        $workspace = $payroll->workspace;
        [$payroll, $changed] = $this->locked($workspace, function () use ($payroll, $change) {
            $payroll = $this->in($payroll, Payroll::DRAFT, 'Only a draft can be changed.');
            $change && $change($payroll);
            $changed = $this->builder->build($payroll) || $change;
            if ($changed) {
                $payroll->increment('version');
            }

            return [$payroll, $changed];
        });
        // Opening a draft works it out again. Mostly that finds nothing new, and nobody has to look.
        if ($changed) {
            $this->notices->changed($workspace);
        }

        return $payroll;
    }

    public function setSlipStatus(Payroll $payroll, Payslip $slip, string $status): Payroll
    {
        return $this->edit($payroll, fn () => $slip->update(['status' => $status]));
    }

    /**
     * A smaller deduction than the rules make, because that is what was agreed on. Each one is a row of its
     * own, so what it was before, why it changed and who changed it stay known.
     *
     * @param  int|null  $amount  what is taken instead; null for all of it again
     * @param  int  $seen  the version whoever changes it had on the screen
     */
    public function agree(Payroll $payroll, Payslip $slip, string $key, ?int $amount, ?string $reason, User $by, int $seen): Payroll
    {
        $payroll = $this->edit($payroll, function (Payroll $payroll) use ($slip, $key, $amount, $reason, $by, $seen) {
            abort_if($payroll->version !== $seen, 409, 'This payroll changed since you opened it. Look at it once more.');
            $slip = $payroll->payslips()->findOrFail($slip->id);
            $line = collect($slip->figures['lines'] ?? [])->firstWhere('key', $key);
            abort_unless($line && $slip->user_id && PayrollCalculator::canAgree($line, $payroll->frozen['items'] ?? []), 422, 'That cannot be changed here.');
            $was = $line['agreed']['was'] ?? $line['amount'];
            abort_if($amount === null && ! isset($line['agreed']), 422, 'All of it is taken already.');
            if ($amount !== null && $amount >= $was) {
                throw ValidationException::withMessages(['amount' => 'Enter less than what was worked out.']);
            }
            PayrollAdjustment::query()->create([
                'payroll_id' => $payroll->id, 'user_id' => $slip->user_id, 'line' => $key, 'label' => $line['label'], 'currency' => $slip->currency,
                'was' => $was, 'amount' => $amount, 'reason' => $reason, 'created_by' => $by->id,
            ]);
        });
        $this->audit->record('payroll.deduction_changed', $payroll->workspace, $by, ['payroll' => $payroll->name, 'member_id' => $slip->user_id], $payroll);

        return $payroll;
    }

    // ---- approval ----------------------------------------------------------------------------

    /** @param  int  $seen  the version whoever submits had on the screen */
    public function submit(Payroll $payroll, User $by, int $seen): Payroll
    {
        $workspace = $payroll->workspace;
        $ready = $this->locked($workspace, function () use ($payroll, $by, $seen) {
            $payroll = $this->in($payroll, Payroll::DRAFT, 'This payroll was already submitted.');
            // Attendance, a salary or a loan may have changed since. Kept either way, so they see the new figures.
            if ($this->builder->build($payroll)) {
                $payroll->increment('version');

                return false;
            }
            if ($payroll->version !== $seen) {
                return false;
            }

            $slips = $payroll->payslips()->where('status', '!=', Payslip::LEFT_OUT)->get();
            abort_if($slips->isEmpty(), 422, 'There is nobody in this payroll.');
            abort_if($slips->contains(fn (Payslip $slip) => collect($slip->figures['problems'])->contains('blocks', true)), 422, 'Some payslips have a problem that has to be solved first.');

            $accounts = PayAccount::query()->where('workspace_id', $payroll->workspace_id)->whereIn('user_id', $slips->pluck('user_id'))->get()->keyBy('user_id');
            // What is approved is also where the money goes: an account changed later waits for the next payroll.
            $slips->each(fn (Payslip $slip) => $slip->update(['account' => $accounts->get($slip->user_id)?->snapshot()]));
            $payroll->update(['status' => Payroll::SUBMITTED, 'submitted_by' => $by->id, 'submitted_at' => now(), 'note' => null, 'version' => $payroll->version + 1]);

            return true;
        });
        $this->notices->changed($workspace);
        abort_unless($ready, 409, 'The figures changed since you opened this payroll. Look at it once more, then submit.');

        $this->audit->record('payroll.submitted', $workspace, $by, ['payroll' => $payroll->name], $payroll);
        $this->notices->tell($workspace, $this->notices->holders($workspace, Permissions::PAYROLL_APPROVE), 'submitted', $payroll->id.'-submitted', $by);

        return $payroll->refresh();
    }

    public function mayApprove(Payroll $payroll, WorkspaceMember $member): bool
    {
        return $member->allows(Permissions::PAYROLL_APPROVE)
            && ((int) $payroll->submitted_by !== (int) $member->user_id
                || $member->role === WorkspaceMember::OWNER
                || PayrollSetting::for($payroll->workspace)->allRules()['one_person']);
    }

    public function approve(Payroll $payroll, WorkspaceMember $member, User $by, int $seen): Payroll
    {
        $workspace = $payroll->workspace;
        $payroll = $this->locked($workspace, function () use ($payroll, $member, $by, $seen) {
            $payroll = $this->in($payroll, Payroll::SUBMITTED, 'This payroll is not waiting for approval any more.');
            abort_unless($this->mayApprove($payroll, $member), 403, 'Someone else has to approve what you submitted.');
            abort_if($payroll->version !== $seen, 409, 'This payroll changed since you opened it. Look at it once more.');
            $payroll->update(['status' => Payroll::APPROVED, 'approved_by' => $by->id, 'approved_at' => now(), 'version' => $payroll->version + 1]);

            return $payroll;
        });
        $this->audit->record('payroll.approved', $workspace, $by, ['payroll' => $payroll->name], $payroll);
        $this->notices->changed($workspace);
        $this->notices->settled($workspace, $payroll->id.'-submitted');
        $this->notices->tell($workspace, array_filter([$payroll->submitted_by]), 'approved', $payroll->id.'-approved', $by);
        $this->show($payroll);

        return $payroll->refresh();
    }

    public function sendBack(Payroll $payroll, User $by, ?string $note): Payroll
    {
        $workspace = $payroll->workspace;
        $submitter = $payroll->submitted_by;
        $payroll = $this->locked($workspace, function () use ($payroll, $note) {
            $payroll = $this->in($payroll, Payroll::SUBMITTED, 'This payroll is not waiting for approval any more.');

            return $this->backToDraft($payroll, $note);
        });
        $this->audit->record('payroll.sent_back', $workspace, $by, ['payroll' => $payroll->name], $payroll);
        $this->notices->changed($workspace);
        $this->notices->settled($workspace, $payroll->id.'-submitted');
        $this->notices->tell($workspace, array_filter([$submitter]), 'sent-back', $payroll->id.'-back', $by);

        return $payroll;
    }

    /** Approved too early. Not once any of it is paid: a mistake in that is put right in the next payroll. */
    public function reopen(Payroll $payroll, User $by): Payroll
    {
        $workspace = $payroll->workspace;
        $payroll = $this->locked($workspace, function () use ($payroll) {
            $payroll = $this->in($payroll, Payroll::APPROVED, 'Only an approved payroll can be opened again.');
            $this->assertUnpaid($payroll);

            return $this->backToDraft($payroll, null);
        });
        $this->audit->record('payroll.reopened', $workspace, $by, ['payroll' => $payroll->name], $payroll);
        $this->notices->changed($workspace);

        return $payroll;
    }

    public function cancel(Payroll $payroll, User $by): Payroll
    {
        $workspace = $payroll->workspace;
        $payroll = $this->locked($workspace, function () use ($payroll) {
            $payroll = Payroll::query()->findOrFail($payroll->id);
            abort_if(in_array($payroll->status, [Payroll::PAID, Payroll::CANCELLED], true), 422, 'This payroll can no longer be cancelled.');
            $this->assertUnpaid($payroll);
            $payroll->payslips->each(fn (Payslip $slip) => $this->builder->release($slip));
            if ($payroll->kind === Payroll::SETTLEMENT) {
                $members = WorkspaceMember::query()->where('workspace_id', $payroll->workspace_id)->select('user_id');
                PayAccount::query()->where('workspace_id', $payroll->workspace_id)->whereIn('user_id', $payroll->payslips->pluck('user_id'))->whereIn('user_id', $members)->update(['left_on' => null]);
            }
            $payroll->update(['status' => Payroll::CANCELLED, 'released_at' => null, 'version' => $payroll->version + 1]);

            return $payroll;
        });
        $this->audit->record('payroll.cancelled', $workspace, $by, ['payroll' => $payroll->name], $payroll);
        $this->notices->settled($workspace, $payroll->id.'-submitted');
        $this->notices->changed($workspace);

        return $payroll;
    }

    // ---- paying ------------------------------------------------------------------------------

    /**
     * Notes that the money went out. SmackChat does not send any.
     *
     * @param  list<int>|null  $slipIds  null for everyone who is not held back
     */
    public function pay(Payroll $payroll, User $by, string $on, ?string $reference, ?array $slipIds): Payroll
    {
        $workspace = $payroll->workspace;
        $payroll = $this->locked($workspace, function () use ($payroll, $on, $reference, $slipIds) {
            $payroll = Payroll::query()->findOrFail($payroll->id);
            abort_unless($payroll->isFinal(), 422, 'A payroll has to be approved before it is paid.');
            $payroll->payslips()->whereNull('paid_on')
                ->when($slipIds === null, fn ($query) => $query->where('status', Payslip::INCLUDED), fn ($query) => $query->whereKey($slipIds)->where('status', '!=', Payslip::LEFT_OUT))
                ->get()
                ->each(fn (Payslip $slip) => $slip->update(['paid_on' => $on, 'paid_reference' => $reference, 'status' => Payslip::INCLUDED]));

            if ($payroll->status !== Payroll::PAID && ! $payroll->payslips()->where('status', Payslip::INCLUDED)->whereNull('paid_on')->exists()) {
                $payroll->update(['status' => Payroll::PAID, 'paid_at' => now(), 'version' => $payroll->version + 1]);
            }

            return $payroll;
        });
        $this->audit->record('payroll.paid', $workspace, $by, ['payroll' => $payroll->name, 'payslips' => $slipIds === null ? 'all' : count($slipIds)], $payroll);
        $this->notices->changed($workspace);
        $this->show($payroll);

        return $payroll->refresh();
    }

    /** Payslips are shown once, at the moment the company chose. */
    public function show(Payroll $payroll): void
    {
        if ($payroll->released_at !== null || ! $payroll->isFinal()) {
            return;
        }
        $workspace = $payroll->workspace;
        $now = match (PayrollSetting::for($workspace)->allRules()['show_payslips']) {
            'approved' => true,
            'payday' => now()->timezone($workspace->timezone)->toDateString() >= $payroll->pay_on->toDateString(),
            default => $payroll->status === Payroll::PAID,
        };
        // Two requests at once: only one of them sends the notifications.
        if (! $now || ! Payroll::query()->whereKey($payroll->id)->whereNull('released_at')->update(['released_at' => now()])) {
            return;
        }
        $this->notices->changed($workspace);
        $this->notices->tell($workspace, $payroll->payslips()->where('status', Payslip::INCLUDED)->whereNotNull('user_id')->pluck('user_id'), 'payslip', $payroll->id.'-payslip');
    }

    // ---- corrections -------------------------------------------------------------------------

    /**
     * What the payroll before would be today, where that is something else: attendance corrected or
     * leave approved after it was paid. Only suggested. A person decides whether to add it.
     *
     * @return list<array{user_id: int, payslip_id: int, label: string, amount: int, currency: string}>
     */
    public function corrections(Payroll $payroll): array
    {
        $before = $payroll->kind !== Payroll::REGULAR ? null : Payroll::query()->with('workspace')
            ->where('workspace_id', $payroll->workspace_id)->where('kind', Payroll::REGULAR)->where('pay_schedule_id', $payroll->pay_schedule_id)
            ->whereIn('status', [Payroll::APPROVED, Payroll::PAID])->whereDate('period_to', '<', $payroll->period_from)
            ->orderByDesc('period_to')->first();
        if (! $before) {
            return [];
        }

        $here = $payroll->payslips()->where('status', '!=', Payslip::LEFT_OUT)->pluck('user_id');
        $slips = $before->payslips()->where('status', '!=', Payslip::LEFT_OUT)->whereIn('user_id', $here)->get()->keyBy('user_id');
        $again = $this->builder->again($before, $slips->keys()->map(fn ($id) => (int) $id)->all());
        $made = PayrollEntry::query()->whereIn('corrects_payslip_id', $slips->pluck('id'))
            ->whereHas('payroll', fn ($query) => $query->where('status', '!=', Payroll::CANCELLED))->get()->groupBy('corrects_payslip_id');
        $list = [];

        foreach ($slips as $id => $slip) {
            if ($again[$id]['currency'] !== $slip->currency) {
                continue;
            }
            $settled = $made->get($slip->id, collect())->sum(fn (PayrollEntry $entry) => $entry->kind === 'earning' ? $entry->amount : -$entry->amount);
            $difference = $again[$id]['totals']['gross'] - $slip->total('gross') - $settled;
            if ($difference !== 0) {
                $list[] = ['user_id' => (int) $id, 'payslip_id' => $slip->id, 'label' => 'Correction for '.$before->name, 'amount' => $difference, 'currency' => $slip->currency];
            }
        }

        return $list;
    }

    // ---- helpers -----------------------------------------------------------------------------

    /** The payroll as it is now, inside the lock. */
    private function in(Payroll $payroll, string $status, string $otherwise): Payroll
    {
        $fresh = Payroll::query()->with('workspace')->findOrFail($payroll->id);
        abort_unless($fresh->status === $status, 422, $otherwise);

        return $fresh;
    }

    private function assertUnpaid(Payroll $payroll): void
    {
        abort_if($payroll->payslips()->whereNotNull('paid_on')->exists(), 422, 'Part of this payroll was paid already. Put a mistake right in the next one.');
    }

    private function backToDraft(Payroll $payroll, ?string $note): Payroll
    {
        $payroll->payslips()->update(['account' => null]);
        $payroll->update([
            'status' => Payroll::DRAFT, 'note' => $note, 'version' => $payroll->version + 1, 'released_at' => null,
            'submitted_by' => null, 'submitted_at' => null, 'approved_by' => null, 'approved_at' => null,
        ]);

        return $payroll;
    }
}
