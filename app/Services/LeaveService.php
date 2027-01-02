<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\LeaveLedger;
use App\Support\PushPayloads;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Asking for leave, deciding on it, and taking it back. */
class LeaveService
{
    /** Sick leave is often written down afterwards. */
    public const DAYS_BACK = 90;

    /** @var array<int, list<int>> workspace id => people whose access was revoked */
    private array $shutOut = [];

    public function __construct(
        private LeavePlanner $planner,
        private LeaveBalances $balances,
        private ScheduleInspector $schedule,
        private AblyPublisher $ably,
        private Notices $notices,
    ) {}

    // ---- who decides -------------------------------------------------------------------------

    /**
     * The person's own approver, else the workspace's, else the owner. Looked up each time, so a
     * request never waits on someone who has left or whose access was revoked. Nobody is sent their
     * own request but the owner.
     *
     * @param  Collection<int, int|null>|null  $members  user id => their approver
     */
    public function approverId(Workspace $workspace, int $userId, ?Collection $members = null): int
    {
        $members ??= $this->members($workspace);

        foreach ([$members->get($userId), $workspace->leave_approver_id, $workspace->owner_id] as $id) {
            if ($id && (int) $id !== $userId && $members->has($id) && ! $this->isShutOut($workspace, (int) $id)) {
                return (int) $id;
            }
        }

        return (int) $workspace->owner_id;
    }

    /** @param  Collection<int, int|null>|null  $members */
    public function canDecide(WorkspaceMember $actor, Workspace $workspace, LeaveRequest $request, ?Collection $members = null): bool
    {
        return $actor->role === WorkspaceMember::OWNER
            || $this->approverId($workspace, $request->user_id, $members) === (int) $actor->user_id;
    }

    /** @return Collection<int, LeaveRequest> waiting for this person to decide */
    public function waitingFor(Workspace $workspace, User $user): Collection
    {
        $pending = LeaveRequest::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', LeaveRequest::PENDING)
            ->orderBy('start_date')
            ->get();

        if ($pending->isEmpty()) {
            return $pending;
        }

        $members = $this->members($workspace);

        return $pending->filter(fn (LeaveRequest $request) => $this->approverId($workspace, $request->user_id, $members) === $user->id)->values();
    }

    // ---- asking ------------------------------------------------------------------------------

    /**
     * What a request would use, as the balance stands now.
     *
     * @return array{days: float|int, covered_days: float|int, over_days: float|int, worked_days: int}
     */
    public function quote(Workspace $workspace, User $user, LeaveType $type, CarbonInterface $start, CarbonInterface $end, ?string $half): array
    {
        $days = $this->planner->days($workspace, $type, $start, $end, $half);
        $over = $this->overQuota($this->balances->ledger($workspace, $type, $user), $days);
        $total = array_sum($days) / 2;

        return [
            'days' => $total,
            'covered_days' => $total - $over,
            'over_days' => $over,
            // Hours already worked on a full day off turn into overtime.
            'worked_days' => $half ? 0 : AttendanceDay::query()
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $user->id)
                ->whereDate('work_date', '>=', $start->toDateString())
                ->whereDate('work_date', '<=', $end->toDateString())
                ->get(['work_date'])
                ->filter(fn (AttendanceDay $day) => isset($days[$day->work_date->toDateString()]))
                ->count(),
        ];
    }

    /** Checked for a preview too: working out the days of a far-off year is work for nothing. */
    public function checkDates(Workspace $workspace, CarbonInterface $start, CarbonInterface $end, ?string $half): void
    {
        $today = Carbon::parse(now()->timezone($workspace->timezone)->toDateString());

        if ($start->lt($today->copy()->subDays(self::DAYS_BACK))) {
            throw ValidationException::withMessages(['start_date' => 'Leave can be recorded up to '.self::DAYS_BACK.' days back.']);
        }
        if ($end->year > $today->year + 1) {
            throw ValidationException::withMessages(['end_date' => 'Leave can be asked for up to the end of next year.']);
        }
        if ($half && ! $start->isSameDay($end)) {
            throw ValidationException::withMessages(['half' => 'Half a day has to be on a single date.']);
        }
    }

    public function submit(Workspace $workspace, User $user, LeaveType $type, CarbonInterface $start, CarbonInterface $end, ?string $half, ?string $reason): LeaveRequest
    {
        if ($this->planner->days($workspace, $type, $start, $end, $half) === []) {
            throw ValidationException::withMessages(['start_date' => 'There is no working day in those dates.']);
        }

        $request = DB::transaction(function () use ($workspace, $user, $type, $start, $end, $half, $reason) {
            $this->lock($workspace, $user->id);

            $clash = LeaveRequest::query()
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $user->id)
                ->whereIn('status', [LeaveRequest::PENDING, LeaveRequest::APPROVED])
                ->whereDate('start_date', '<=', $end->toDateString())
                ->whereDate('end_date', '>=', $start->toDateString())
                ->exists();
            if ($clash) {
                throw ValidationException::withMessages(['start_date' => 'You already have a leave request for some of those dates.']);
            }

            return LeaveRequest::query()->create([
                'workspace_id' => $workspace->id,
                'user_id' => $user->id,
                'leave_type_id' => $type->id,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'half' => $half,
                'status' => LeaveRequest::PENDING,
                'reason' => $reason,
            ]);
        });

        $this->tell($workspace, $request, 'asked', $this->approverId($workspace, $user->id), $user);

        return $request;
    }

    // ---- deciding ----------------------------------------------------------------------------

    /**
     * @param  bool  $paid  for half a day: pay for it
     * @param  bool  $payOver  for full days: also pay for what the quota does not cover
     * @param  float  $seenOver  days past the quota the approver was shown
     */
    public function approve(Workspace $workspace, LeaveRequest $request, User $by, bool $paid, bool $payOver, float $seenOver, ?string $note): LeaveRequest
    {
        $request = DB::transaction(function () use ($workspace, $request, $by, $paid, $payOver, $seenOver, $note) {
            $request = $this->pending($workspace, $request);
            $type = $request->type;
            $days = $this->planner->days($workspace, $type, $request->start_date, $request->end_date, $request->half);
            $ledger = $this->balances->ledger($workspace, $type, $request->user);

            // Another approval, a quota or a holiday changed it since. Pay is not decided on old numbers.
            abort_if((float) $this->overQuota($ledger, $days) !== $seenOver, 409, 'The balance changed since you opened this request. Check it and try again.');
            if ($days === []) {
                throw ValidationException::withMessages(['start_date' => 'There is no working day left in those dates.']);
            }

            $spent = match (true) {
                $request->half === null => $ledger->spend($days, $payOver),
                $paid => $ledger->spend($days, true),
                default => array_map(fn () => 0, $days),
            };

            $request->update(['status' => LeaveRequest::APPROVED, 'counting' => $type->counting, 'decided_by' => $by->id, 'decided_at' => now(), 'note' => $note]);
            foreach ($days as $date => $units) {
                $request->days()->create([
                    'workspace_id' => $workspace->id,
                    'user_id' => $request->user_id,
                    'leave_type_id' => $type->id,
                    'date' => $date,
                    'units' => $units,
                    'paid_units' => $spent[$date],
                ]);
            }

            return $request;
        });

        $this->tell($workspace, $request, 'approved', $request->user_id, $by);

        return $request;
    }

    public function reject(Workspace $workspace, LeaveRequest $request, User $by, ?string $note): LeaveRequest
    {
        $request = DB::transaction(function () use ($workspace, $request, $by, $note) {
            $request = $this->pending($workspace, $request);
            $request->update(['status' => LeaveRequest::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'note' => $note]);

            return $request;
        });

        $this->tell($workspace, $request, 'rejected', $request->user_id, $by);

        return $request;
    }

    /**
     * The person themself until it starts; after that whoever decides. The days go back to the quota.
     *
     * @param  Collection<int, int|null>|null  $members
     */
    public function canCancel(WorkspaceMember $actor, Workspace $workspace, LeaveRequest $request, ?Collection $members = null): bool
    {
        if ($request->status === LeaveRequest::PENDING) {
            return $request->user_id === (int) $actor->user_id;
        }
        if ($request->status !== LeaveRequest::APPROVED) {
            return false;
        }

        $started = $request->start_date->toDateString() <= now()->timezone($workspace->timezone)->toDateString();

        return (! $started && $request->user_id === (int) $actor->user_id) || $this->canDecide($actor, $workspace, $request, $members);
    }

    public function cancel(Workspace $workspace, LeaveRequest $request, WorkspaceMember $actor, User $by): LeaveRequest
    {
        $request = DB::transaction(function () use ($workspace, $request, $actor, $by) {
            $this->lock($workspace, $request->user_id);
            $request = LeaveRequest::query()->with(['type.quotas', 'user'])->findOrFail($request->id);
            abort_unless($this->canCancel($actor, $workspace, $request), 422, 'This request can no longer be cancelled.');
            $this->drop($request, $by->id);

            return $request;
        });

        $other = $by->id === $request->user_id ? $this->approverId($workspace, $request->user_id) : $request->user_id;
        $this->tell($workspace, $request, $by->id === $request->user_id ? 'withdrawn' : 'cancelled', $other, $by);

        return $request;
    }

    // ---- when something else changes ---------------------------------------------------------

    /**
     * A holiday was added: nobody needs leave for it any more, so it goes back to the quota, or to
     * a later day of the same request that was not covered. This year's leave and later only.
     */
    public function holidayAdded(Workspace $workspace): void
    {
        $workspace->unsetRelation('holidays')->load('holidays');
        $freed = fn () => LeaveDay::query()
            ->where('workspace_id', $workspace->id)
            ->whereDate('date', '>=', $this->balances->year($workspace).'-01-01')
            ->whereHas('request', fn ($query) => $query->where('counting', LeaveType::WORKING))
            ->orderBy('date');
        $onHoliday = fn (LeaveDay $day) => $this->schedule->holidayOn($workspace, $day->date) !== null;
        $people = $freed()->get()->filter($onHoliday)->pluck('user_id')->unique();

        if ($people->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($workspace, $people, $freed, $onHoliday) {
            // Not lock(): someone who has left may still have leave earlier this year.
            WorkspaceMember::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $people)->orderBy('user_id')->lockForUpdate()->get();

            // Read again now that nobody else can change them.
            foreach ($freed()->whereIn('user_id', $people)->lockForUpdate()->get()->filter($onHoliday) as $day) {
                $this->giveBack($day->refresh());
            }
        });

        $this->ably->announce($workspace->id, 'leave.changed');
    }

    private function giveBack(LeaveDay $day): void
    {
        $day->delete();
        $left = $day->paid_units;
        $unpaid = LeaveDay::query()
            ->where('leave_request_id', $day->leave_request_id)
            ->whereColumn('paid_units', '<', 'units')
            ->orderBy('date')
            ->lockForUpdate()
            ->get()
            ->filter(fn (LeaveDay $other) => $other->date->year === $day->date->year);

        foreach ($unpaid as $other) {
            $moved = min($left, $other->units - $other->paid_units);
            $other->update(['paid_units' => $other->paid_units + $moved]);
            $left -= $moved;
        }
    }

    /**
     * Takes a type away for good, with its quotas. Its requests and days would go with it, and with them
     * what attendance, balances and payroll say about the past, so one that was ever asked for stays.
     */
    public function deleteType(Workspace $workspace, LeaveType $type): void
    {
        DB::transaction(function () use ($workspace, $type) {
            // A request that is being sent holds this row until it is saved.
            LeaveType::query()->whereKey($type->id)->lockForUpdate()->firstOrFail();
            abort_if($type->requests()->exists(), 409, 'People have asked for this leave, so it cannot be deleted. Turn it off instead.');

            // Payroll settings with a type that is gone could not be saved any more.
            $payroll = PayrollSetting::query()->where('workspace_id', $workspace->id)->lockForUpdate()->first();
            if (in_array($type->id, $payroll?->rules['leave_payout_types'] ?? [], true)) {
                $payroll->update(['rules' => [
                    ...$payroll->rules,
                    'leave_payout_types' => array_values(array_diff($payroll->rules['leave_payout_types'], [$type->id])),
                ]]);
            }
            $type->delete();
        });
    }

    /** They left: what has not happened yet is off, and nobody's requests wait for them. */
    public function removePerson(Workspace $workspace, User $user, User $by): void
    {
        $today = now()->timezone($workspace->timezone)->toDateString();

        $open = LeaveRequest::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query
                ->where('status', LeaveRequest::PENDING)
                ->orWhere(fn ($approved) => $approved->where('status', LeaveRequest::APPROVED)->whereDate('start_date', '>', $today)))
            ->get();
        foreach ($open as $request) {
            $this->drop($request, $by->id);
            $this->notices->settled($workspace, PushPayloads::leaveTag($request->id));
        }

        LeaveDay::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->whereDate('date', '>', $today)->delete();
        WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('leave_approver_id', $user->id)->update(['leave_approver_id' => null]);
        if ((int) $workspace->leave_approver_id === $user->id) {
            $workspace->update(['leave_approver_id' => null]);
        }
    }

    // ---- shared ------------------------------------------------------------------------------

    /** @return Collection<int, int> the people whose leave this person decides */
    public function decidesFor(Workspace $workspace, User $user): Collection
    {
        $members = $this->members($workspace);

        return $members->keys()->filter(fn (int $id) => $this->approverId($workspace, $id, $members) === $user->id)->values();
    }

    private function isShutOut(Workspace $workspace, int $userId): bool
    {
        $this->shutOut[$workspace->id] ??= WorkspaceMember::query()->where('workspace_id', $workspace->id)->whereNotNull('access_revoked_at')->pluck('user_id')->all();

        return in_array($userId, $this->shutOut[$workspace->id], true);
    }

    /** @return Collection<int, int|null> user id => their own approver */
    public function members(Workspace $workspace): Collection
    {
        return WorkspaceMember::query()->where('workspace_id', $workspace->id)->pluck('leave_approver_id', 'user_id');
    }

    /**
     * Days the quota does not cover. The ledger passed in is left as it was.
     *
     * @param  array<string, int>  $days
     */
    private function overQuota(LeaveLedger $ledger, array $days): int|float
    {
        return (array_sum($days) - array_sum((clone $ledger)->spend($days))) / 2;
    }

    /** One change to a person's leave at a time, whatever the type: two approvals must not spend the same days. */
    private function lock(Workspace $workspace, int $userId): void
    {
        $member = WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $userId)->lockForUpdate()->first();
        abort_unless($member, 422, 'That person is no longer in this workspace.');
    }

    private function pending(Workspace $workspace, LeaveRequest $request): LeaveRequest
    {
        $this->lock($workspace, $request->user_id);
        $request = LeaveRequest::query()->with(['type.quotas', 'user'])->findOrFail($request->id);
        abort_unless($request->status === LeaveRequest::PENDING, 409, 'This request was already settled.');

        return $request;
    }

    private function drop(LeaveRequest $request, int $by): void
    {
        $request->days()->delete();
        $request->update(['status' => LeaveRequest::CANCELLED, 'cancelled_by' => $by, 'cancelled_at' => now()]);
    }

    /** Open tabs look again, and the other person is told, without anything private. */
    private function tell(Workspace $workspace, LeaveRequest $request, string $what, int $to, User $by): void
    {
        $this->ably->announce($workspace->id, 'leave.changed');

        if ($what !== 'asked') {
            $this->notices->settled($workspace, PushPayloads::leaveTag($request->id));
        }
        $this->notices->send($workspace, [$to], PushPayloads::leave($workspace, $request, $what, $by), $by->id);
    }
}
