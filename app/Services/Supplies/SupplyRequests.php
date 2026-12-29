<?php

namespace App\Services\Supplies;

use App\Models\SupplyRequest;
use App\Models\SupplySetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Support\Permissions;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Asking for office supplies, deciding on it, and what follows an approval. Who may do which step is here too. */
class SupplyRequests
{
    /** Items may come from the store before the cashier pays, so money can follow at any time. */
    private const PAYABLE = [SupplyRequest::APPROVED, SupplyRequest::ISSUED, SupplyRequest::RECEIVED];

    /** Read aloud or copied from paper, so without letters and digits that look alike. */
    private const CODE_LETTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    /** @var array<string, bool> who is in which company, asked once for a list */
    private array $members = [];

    public function __construct(private SupplyNotices $notices, private AuditLogger $audit) {}

    /**
     * One change to a company's requests at a time: two of them must not get one number, and
     * nobody approves what was cancelled a moment ago.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function locked(Workspace $workspace, Closure $work): mixed
    {
        return DB::transaction(function () use ($workspace, $work) {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->value('id');

            return $work();
        });
    }

    // ---- who may ---------------------------------------------------------------------------------

    /**
     * Whoever the owner chose, else the owner. Looked up each time, so a request never waits on
     * someone who left. Nobody is sent their own request but the owner.
     */
    public function approverId(Workspace $workspace, SupplySetting $settings, ?int $requesterId = null): int
    {
        $chosen = $settings->approver_id;

        return $chosen && $chosen !== $requesterId && $this->isMember($workspace, $chosen) ? $chosen : (int) $workspace->owner_id;
    }

    public function canDecide(Workspace $workspace, SupplySetting $settings, WorkspaceMember $member, SupplyRequest $request): bool
    {
        return $request->status === SupplyRequest::PENDING
            && ($member->role === WorkspaceMember::OWNER || $this->approverId($workspace, $settings, $request->user_id) === (int) $member->user_id);
    }

    /** Everyone's requests, and not only their own. */
    public function seesAll(SupplySetting $settings, WorkspaceMember $member): bool
    {
        return $member->allows(Permissions::SUPPLIES_VIEW) || $settings->approver_id === (int) $member->user_id;
    }

    /** Before anything was handed over: whoever asked, and after the approval whoever could have declined it. */
    public function canCancel(Workspace $workspace, SupplySetting $settings, WorkspaceMember $member, SupplyRequest $request): bool
    {
        $own = $request->user_id === (int) $member->user_id;

        return match ($request->status) {
            SupplyRequest::PENDING => $own,
            SupplyRequest::APPROVED => $request->amount === null
                && ($own || $member->role === WorkspaceMember::OWNER || $this->approverId($workspace, $settings, $request->user_id) === (int) $member->user_id),
            default => false,
        };
    }

    public function canRelease(SupplySetting $settings, WorkspaceMember $member, SupplyRequest $request): bool
    {
        return $settings->cashier && $request->amount === null && $member->allows(Permissions::SUPPLIES_PAY)
            && in_array($request->status, self::PAYABLE, true);
    }

    /** A wrong amount can be put right, and the audit log says that it was. */
    public function canCorrect(WorkspaceMember $member, SupplyRequest $request): bool
    {
        return $request->amount !== null && $member->allows(Permissions::SUPPLIES_PAY)
            && in_array($request->status, self::PAYABLE, true);
    }

    public function canIssue(WorkspaceMember $member, SupplyRequest $request): bool
    {
        return $request->status === SupplyRequest::APPROVED && $member->allows(Permissions::SUPPLIES_ISSUE);
    }

    /** Whoever asked says that they have it. When they left, whoever issues closes it. */
    public function canReceive(Workspace $workspace, WorkspaceMember $member, SupplyRequest $request): bool
    {
        return $request->status === SupplyRequest::ISSUED
            && ($request->user_id === (int) $member->user_id
                || ($member->allows(Permissions::SUPPLIES_ISSUE) && ! ($request->user_id && $this->isMember($workspace, $request->user_id))));
    }

    /**
     * To approve, to pay for or to hand over, oldest first. Confirming that their own items arrived is not
     * work for others, so it is not in here: `status` counts that.
     *
     * @return Collection<int, SupplyRequest>
     */
    public function waitingFor(Workspace $workspace, SupplySetting $settings, WorkspaceMember $member): Collection
    {
        return SupplyRequest::query()->where('workspace_id', $workspace->id)->whereIn('status', SupplyRequest::OPEN)->orderBy('id')->get()
            ->filter(fn (SupplyRequest $request) => match ($request->status) {
                // The owner can decide on all of them, but is only asked for those nobody else decides.
                SupplyRequest::PENDING => $this->approverId($workspace, $settings, $request->user_id) === (int) $member->user_id,
                SupplyRequest::APPROVED => $this->canIssue($member, $request) || $this->canRelease($settings, $member, $request),
                default => ($request->user_id !== (int) $member->user_id && $this->canReceive($workspace, $member, $request)) || $this->canRelease($settings, $member, $request),
            })->values();
    }

    /** Whether anything of others can ever wait for them. */
    public function decides(Workspace $workspace, SupplySetting $settings, WorkspaceMember $member): bool
    {
        return $this->approverId($workspace, $settings) === (int) $member->user_id
            || $member->allows(Permissions::SUPPLIES_ISSUE) || ($settings->cashier && $member->allows(Permissions::SUPPLIES_PAY));
    }

    /**
     * For the menu, and for what a page may offer. `waiting` is what the person has to confirm as received.
     *
     * @return array{enabled: bool, waiting: int, sees_all: bool}
     */
    public function status(Workspace $workspace, WorkspaceMember $member): array
    {
        $settings = SupplySetting::for($workspace);

        return [
            'enabled' => $settings->enabled,
            'waiting' => $settings->enabled ? SupplyRequest::query()->where('workspace_id', $workspace->id)->where('user_id', $member->user_id)->where('status', SupplyRequest::ISSUED)->count() : 0,
            'sees_all' => $settings->enabled && $this->seesAll($settings, $member),
        ];
    }

    // ---- the steps -------------------------------------------------------------------------------

    /**
     * @param  array{department: ?string, employee_number: ?string}  $details
     * @param  list<array<string, mixed>>  $items
     */
    public function submit(Workspace $workspace, User $by, array $details, array $items): SupplyRequest
    {
        $request = $this->locked($workspace, function () use ($workspace, $by, $details, $items) {
            $request = SupplyRequest::query()->create([
                ...$details,
                'workspace_id' => $workspace->id,
                'number' => $this->takeNumber($workspace),
                'status' => SupplyRequest::PENDING,
                'user_id' => $by->id,
                'requester_name' => $by->name,
                'requested_on' => now()->timezone($workspace->timezone)->toDateString(),
            ]);
            $request->items()->createMany($items);

            return $request;
        });
        $this->done($workspace, $request, 'supplies.requested', $by);
        $this->notices->tell($workspace, $request, 'asked', [$this->approverId($workspace, SupplySetting::for($workspace), $by->id)], $by);

        return $request;
    }

    /** Their name, the time and a code are the signature on the form. */
    public function approve(Workspace $workspace, SupplyRequest $request, WorkspaceMember $member, User $by, ?string $note): SupplyRequest
    {
        $request = $this->decide($workspace, $request, $member, $by, ['status' => SupplyRequest::APPROVED, 'decision_note' => $note, 'approval_code' => $this->code()]);
        $this->done($workspace, $request, 'supplies.approved', $by);
        $this->notices->settled($workspace, $request);
        $this->notices->tell($workspace, $request, 'approved', [$request->user_id], $by);
        $next = [Permissions::SUPPLIES_ISSUE, ...(SupplySetting::for($workspace)->cashier ? [Permissions::SUPPLIES_PAY] : [])];
        $this->notices->tell($workspace, $request, 'ready', array_diff($this->notices->holders($workspace, ...$next), [$request->user_id]), $by);

        return $request;
    }

    public function reject(Workspace $workspace, SupplyRequest $request, WorkspaceMember $member, User $by, ?string $note): SupplyRequest
    {
        $request = $this->decide($workspace, $request, $member, $by, ['status' => SupplyRequest::REJECTED, 'decision_note' => $note]);
        $this->done($workspace, $request, 'supplies.rejected', $by);
        $this->notices->settled($workspace, $request);
        $this->notices->tell($workspace, $request, 'rejected', [$request->user_id], $by);

        return $request;
    }

    /** @param  bool  $correct  put right what was entered before, and not a second person entering it as well */
    public function release(Workspace $workspace, SupplyRequest $request, WorkspaceMember $member, User $by, int $amount, string $currency, bool $correct): SupplyRequest
    {
        $request = $this->change($workspace, $request, function (SupplyRequest $request, SupplySetting $settings) use ($member, $by, $amount, $currency, $correct) {
            abort_if(! $correct && $request->amount !== null, 409, 'The money for this request was released already. Look at it again.');
            abort_unless($correct ? $this->canCorrect($member, $request) : $this->canRelease($settings, $member, $request), 409, 'Money cannot be released for this request now.');
            $request->update(['amount' => $amount, 'currency' => $currency, 'released_by' => $by->id, 'cashier_name' => $by->name, 'released_at' => now()]);
        });
        $this->done($workspace, $request, $correct ? 'supplies.amount_corrected' : 'supplies.money_released', $by);

        return $request;
    }

    public function issue(Workspace $workspace, SupplyRequest $request, WorkspaceMember $member, User $by): SupplyRequest
    {
        $request = $this->change($workspace, $request, function (SupplyRequest $request) use ($member, $by) {
            abort_unless($this->canIssue($member, $request), 409, 'This request is not waiting to be issued. Look at it again.');
            $request->update(['status' => SupplyRequest::ISSUED, 'issued_by' => $by->id, 'issuer_name' => $by->name, 'issued_at' => now()]);
        });
        $this->done($workspace, $request, 'supplies.issued', $by);
        $this->notices->tell($workspace, $request, 'issued', [$request->user_id], $by);

        return $request;
    }

    public function receive(Workspace $workspace, SupplyRequest $request, WorkspaceMember $member, User $by): SupplyRequest
    {
        $request = $this->change($workspace, $request, function (SupplyRequest $request) use ($workspace, $member, $by) {
            abort_unless($this->canReceive($workspace, $member, $request), 409, 'This request is not waiting to be received. Look at it again.');
            $request->update(['status' => SupplyRequest::RECEIVED, 'receiver_name' => $by->name, 'received_at' => now()]);
        });
        $this->done($workspace, $request, 'supplies.received', $by);
        $this->notices->settled($workspace, $request);

        return $request;
    }

    public function cancel(Workspace $workspace, SupplyRequest $request, WorkspaceMember $member, User $by): SupplyRequest
    {
        $request = $this->change($workspace, $request, function (SupplyRequest $request, SupplySetting $settings) use ($workspace, $member) {
            abort_unless($this->canCancel($workspace, $settings, $member, $request), 409, 'This request can no longer be cancelled.');
            $request->update(['status' => SupplyRequest::CANCELLED, 'cancelled_at' => now()]);
        });
        $this->done($workspace, $request, 'supplies.cancelled', $by);
        $this->notices->settled($workspace, $request);
        $own = $request->user_id === $by->id;
        $this->notices->tell($workspace, $request, $own ? 'withdrawn' : 'cancelled', [$own ? $this->approverId($workspace, SupplySetting::for($workspace), $by->id) : $request->user_id], $by);

        return $request;
    }

    /** They left: nobody has to decide on what they asked for. What was approved goes on. Coming back does not make them the approver again. */
    public function personLeft(Workspace $workspace, User $user): void
    {
        SupplySetting::query()->where('workspace_id', $workspace->id)->where('approver_id', $user->id)->update(['approver_id' => null]);
        $pending = SupplyRequest::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->where('status', SupplyRequest::PENDING)->get();
        foreach ($pending as $request) {
            $request->update(['status' => SupplyRequest::CANCELLED, 'cancelled_at' => now()]);
            $this->notices->settled($workspace, $request);
        }
        if ($pending->isNotEmpty()) {
            $this->notices->changed($workspace);
        }
    }

    // ---- shared ----------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $decision */
    private function decide(Workspace $workspace, SupplyRequest $request, WorkspaceMember $member, User $by, array $decision): SupplyRequest
    {
        return $this->change($workspace, $request, function (SupplyRequest $request, SupplySetting $settings) use ($workspace, $member, $by, $decision) {
            abort_unless($request->status === SupplyRequest::PENDING, 409, 'This request was decided or cancelled already. Look at it again.');
            abort_unless($this->canDecide($workspace, $settings, $member, $request), 403, 'This request is for someone else to decide.');
            $request->update([...$decision, 'decided_by' => $by->id, 'decider_name' => $by->name, 'decider_title' => $by->title, 'decided_at' => now()]);
        });
    }

    /** @param  Closure(SupplyRequest, SupplySetting): void  $step  checks it as it is now, and changes it */
    private function change(Workspace $workspace, SupplyRequest $request, Closure $step): SupplyRequest
    {
        return $this->locked($workspace, function () use ($workspace, $request, $step) {
            $request = $request->fresh() ?? abort(404);
            $step($request, SupplySetting::for($workspace));

            return $request;
        });
    }

    private function done(Workspace $workspace, SupplyRequest $request, string $action, User $by): void
    {
        $this->audit->record($action, $workspace, $by, ['request' => $request->number], $request);
        $this->notices->changed($workspace);
    }

    /** The next number, past any that is taken: an older prefix may have used it. */
    private function takeNumber(Workspace $workspace): string
    {
        $settings = SupplySetting::for($workspace);
        $next = $settings->next_number;
        while ($this->isTaken($workspace, $settings->prefix.$next)) {
            $next++;
        }
        $settings->update(['next_number' => $next + 1]);

        return $settings->prefix.$next;
    }

    public function isTaken(Workspace $workspace, string $number): bool
    {
        return SupplyRequest::query()->where('workspace_id', $workspace->id)->where('number', $number)->exists();
    }

    private function code(): string
    {
        return collect(range(1, 3))
            ->map(fn () => implode('', array_map(fn () => self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)], range(1, 4))))
            ->implode('-');
    }

    /** In the workspace, and able to open it: nothing waits on someone whose access was revoked. */
    private function isMember(Workspace $workspace, int $userId): bool
    {
        return $this->members[$workspace->id.':'.$userId] ??= WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $userId)->withAccess()->exists();
    }
}
