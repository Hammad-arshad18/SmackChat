<?php

namespace App\Services\Payroll;

use App\Models\ExpenseClaim;
use App\Models\PayLoan;
use App\Models\PayTerm;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Services\FileStore;
use App\Support\Permissions;
use App\Support\UploadRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Advances, loans and expenses: asking, deciding, and taking a request back. */
class PayRequests
{
    /** So nobody can bury whoever decides. */
    private const WAITING_AT_ONCE = 20;

    public function __construct(private PayrollService $service, private PayrollNotices $notices, private AuditLogger $audit, private FileStore $files) {}

    /** What someone is paid in now, or null while no salary is set. */
    public function currencyOf(Workspace $workspace, User $user): ?string
    {
        $today = now()->timezone($workspace->timezone)->toDateString();
        $terms = PayTerm::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->orderBy('effective_from')->get(['id', 'currency', 'effective_from']);

        return ($terms->last(fn (PayTerm $term) => $term->effective_from->toDateString() <= $today) ?? $terms->first())?->currency;
    }

    /** @param  array<string, mixed>  $data */
    public function askLoan(Workspace $workspace, User $for, User $by, array $data): PayLoan
    {
        $currency = $this->currencyOf($workspace, $for);
        if (! $currency) {
            throw ValidationException::withMessages(['amount' => $for->is($by) ? 'Your salary is not set up yet, so there is nothing to take this back from.' : 'Set their salary first.']);
        }
        $this->assertRoom(PayLoan::query()->where('workspace_id', $workspace->id)->where('user_id', $for->id)->where('status', PayLoan::PENDING)->count());
        $loan = PayLoan::query()->create([...$data, 'workspace_id' => $workspace->id, 'user_id' => $for->id, 'currency' => $currency, 'status' => PayLoan::PENDING, 'created_by' => $by->id]);
        $this->asked($workspace, 'loan-'.$loan->id, $by);

        return $loan;
    }

    /** @param  array<string, mixed>  $data */
    public function claim(Workspace $workspace, User $user, array $data, ?UploadedFile $receipt): ExpenseClaim
    {
        $this->assertRoom(ExpenseClaim::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->where('status', ExpenseClaim::PENDING)->count());
        $claim = new ExpenseClaim([...$data, 'workspace_id' => $workspace->id, 'user_id' => $user->id, 'status' => ExpenseClaim::PENDING]);

        if ($receipt) {
            $extension = strtolower($receipt->getClientOriginalExtension());
            $head = (string) file_get_contents($receipt->getRealPath(), length: UploadRules::HEAD_BYTES);
            if (! isset(ExpenseClaim::TYPES[$extension]) || ! UploadRules::matches($extension, $head)) {
                throw ValidationException::withMessages(['receipt' => 'A receipt has to be a photo or a PDF.']);
            }
            $claim->fill(['disk' => $this->files->diskFor($workspace), 'extension' => $extension, 'size' => $receipt->getSize()]);
            $claim->path = FileStore::newPath($claim->folder(), $extension);
            $this->files->keep($claim->disk, $claim->path, $receipt, $claim->mime(), fn () => $claim->save());
        } else {
            $claim->save();
        }
        $this->asked($workspace, 'expense-'.$claim->id, $user);

        return $claim;
    }

    /**
     * @param  array<string, mixed>  $terms  what the decider settled on: amount, installments, starts_on, with_payroll
     */
    public function decideLoan(Workspace $workspace, PayLoan $loan, WorkspaceMember $member, User $by, bool $approve, array $terms, ?string $note): PayLoan
    {
        $loan = $this->service->locked($workspace, function () use ($workspace, $loan, $member, $by, $approve, $terms, $note) {
            $loan = PayLoan::query()->with('payments')->findOrFail($loan->id);
            $this->assertMayDecide($loan->status === PayLoan::PENDING, $member, $loan->user_id);
            $loan->update([...($approve ? $terms : []), 'status' => $approve ? PayLoan::APPROVED : PayLoan::REJECTED, 'note' => $note, 'decided_by' => $by->id, 'decided_at' => now()]);
            if ($approve && ! $loan->with_payroll) {
                $loan->payments()->create(['direction' => 'out', 'amount' => $loan->amount, 'happened_on' => now()->timezone($workspace->timezone)->toDateString(), 'created_by' => $by->id]);
            }

            return $loan;
        });
        $this->decided($workspace, $loan->user_id, 'loan', $loan->id, $approve, $by);

        return $loan;
    }

    public function decideClaim(Workspace $workspace, ExpenseClaim $claim, WorkspaceMember $member, User $by, bool $approve, ?string $note): ExpenseClaim
    {
        $claim = $this->service->locked($workspace, function () use ($claim, $member, $by, $approve, $note) {
            $claim = ExpenseClaim::query()->findOrFail($claim->id);
            $this->assertMayDecide($claim->status === ExpenseClaim::PENDING, $member, $claim->user_id);
            $claim->update(['status' => $approve ? ExpenseClaim::APPROVED : ExpenseClaim::REJECTED, 'note' => $note, 'decided_by' => $by->id, 'decided_at' => now()]);

            return $claim;
        });
        $this->decided($workspace, $claim->user_id, 'expense', $claim->id, $approve, $by);

        return $claim;
    }

    /** By the person while it waits, or by whoever decides while no money was handed over. */
    public function cancelLoan(Workspace $workspace, PayLoan $loan, WorkspaceMember $member): void
    {
        $this->service->locked($workspace, function () use ($loan, $member) {
            $loan = PayLoan::query()->with('payments')->findOrFail($loan->id);
            $own = $loan->user_id === (int) $member->user_id && $loan->status === PayLoan::PENDING;
            $theirs = $this->mayDecide($member, $loan->user_id) && $loan->status === PayLoan::APPROVED && $loan->payments->isEmpty();
            abort_unless($own || $theirs, 422, 'This can no longer be cancelled.');
            $loan->update(['status' => PayLoan::CANCELLED]);
        });
        $this->notices->settled($workspace, 'loan-'.$loan->id);
        $this->notices->changed($workspace);
    }

    /** Taken back before anyone decided: the receipt goes with it. */
    public function withdrawClaim(Workspace $workspace, ExpenseClaim $claim, User $user): void
    {
        $this->service->locked($workspace, function () use ($claim, $user) {
            $claim = ExpenseClaim::query()->findOrFail($claim->id);
            abort_unless($claim->user_id === $user->id && $claim->status === ExpenseClaim::PENDING, 422, 'This can no longer be taken back.');
            abort_if($claim->path && ! $this->files->erase($claim->disk, $claim->path), 503, 'The receipt could not be deleted. Try again in a moment.');
            $claim->delete();
        });
        $this->notices->settled($workspace, 'expense-'.$claim->id);
        $this->notices->changed($workspace);
    }

    /** Returned outside of payroll, for example in cash. */
    public function repay(Workspace $workspace, PayLoan $loan, User $by, int $amount, string $on): void
    {
        $this->service->locked($workspace, function () use ($loan, $by, $amount, $on) {
            $loan = PayLoan::query()->with('payments')->findOrFail($loan->id);
            if ($amount > $loan->balance()) {
                throw ValidationException::withMessages(['amount' => 'That is more than what is left of the loan. An open payroll may already take part of it.']);
            }
            $loan->payments()->create(['direction' => 'back', 'amount' => $amount, 'happened_on' => $on, 'created_by' => $by->id]);
        });
        $this->audit->record('payroll.loan_repaid', $workspace, $by, ['member_id' => $loan->user_id], $loan);
        $this->notices->changed($workspace);
    }

    /** Nobody decides on their own money, apart from the owner. */
    public function mayDecide(WorkspaceMember $member, int $userId): bool
    {
        return $member->allows(Permissions::PAYROLL_REQUESTS) && ((int) $member->user_id !== $userId || $member->role === WorkspaceMember::OWNER);
    }

    /** How many requests wait for this person. */
    public function waitingFor(WorkspaceMember $member): int
    {
        if (! $member->allows(Permissions::PAYROLL_REQUESTS)) {
            return 0;
        }

        return collect([PayLoan::class, ExpenseClaim::class])->sum(fn (string $model) => $model::query()
            ->where('workspace_id', $member->workspace_id)->where('status', 'pending')
            ->when($member->role !== WorkspaceMember::OWNER, fn ($query) => $query->where('user_id', '!=', $member->user_id))->count());
    }

    private function assertMayDecide(bool $waiting, WorkspaceMember $member, int $userId): void
    {
        abort_unless($this->mayDecide($member, $userId), 403, 'Someone else has to decide on your own request.');
        abort_unless($waiting, 409, 'This request was already settled.');
    }

    private function assertRoom(int $waiting): void
    {
        if ($waiting >= self::WAITING_AT_ONCE) {
            throw ValidationException::withMessages(['amount' => 'There are '.$waiting.' requests waiting already. Wait for an answer first.']);
        }
    }

    private function asked(Workspace $workspace, string $tag, User $by): void
    {
        $this->notices->changed($workspace);
        $this->notices->tell($workspace, $this->notices->holders($workspace, Permissions::PAYROLL_REQUESTS), 'asked', $tag, $by);
    }

    private function decided(Workspace $workspace, int $userId, string $kind, int $id, bool $approved, User $by): void
    {
        $this->audit->record('payroll.request_decided', $workspace, $by, ['member_id' => $userId, 'request' => $kind, 'approved' => $approved]);
        $this->notices->changed($workspace);
        $this->notices->settled($workspace, $kind.'-'.$id);
        $this->notices->tell($workspace, [$userId], $approved ? 'request-approved' : 'request-declined', $kind.'-'.$id, $by);
    }
}
