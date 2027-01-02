<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Support\Collection;

/** What the person, whoever decides, the owner and admins get of a leave request. */
class LeavePresenter
{
    /** Everyone's approver, read once for a list. */
    private ?Collection $members = null;

    public function __construct(private LeaveService $leave, private LeaveBalances $balances, private LeavePlanner $planner) {}

    /** @return array<string, mixed> */
    public function present(Workspace $workspace, WorkspaceMember $viewer, LeaveRequest $item): array
    {
        $this->members ??= $this->leave->members($workspace);
        $decides = $item->status === LeaveRequest::PENDING && $this->leave->canDecide($viewer, $workspace, $item, $this->members);
        $approved = $item->status === LeaveRequest::APPROVED;
        $today = $this->balances->today($workspace)->toDateString();

        return [
            'id' => $item->id,
            'user' => ['id' => $item->user_id, 'name' => $item->user?->name, 'avatar_color' => $item->user?->avatar_color, 'avatar_url' => $item->user?->avatarUrl()],
            'type' => $item->type->name,
            'start_date' => $item->start_date->toDateString(),
            'end_date' => $item->end_date->toDateString(),
            'half' => $item->half,
            'status' => $item->status,
            'reason' => $item->reason,
            'note' => $item->note,
            'decided_by' => $item->decider?->name,
            'asked_at' => $item->created_at?->toIso8601String(),
            // Working days or calendar days, as its type counts them.
            'days' => ($approved
                ? $item->days->sum('units')
                : array_sum($this->planner->days($workspace, $item->type, $item->start_date, $item->end_date, $item->half))) / 2,
            // Of approved leave: the days that have been, today included.
            'taken_days' => $approved ? $item->days->filter(fn ($day) => $day->date->toDateString() <= $today)->sum('units') / 2 : null,
            'paid_days' => $approved ? $item->days->sum('paid_units') / 2 : null,
            'unpaid_days' => $approved ? $item->days->sum(fn ($day) => $day->units - $day->paid_units) / 2 : null,
            'can_cancel' => $this->leave->canCancel($viewer, $workspace, $item, $this->members),
            'can_decide' => $decides,
            // The numbers to decide on, as they stand now.
            ...($decides ? [
                ...$this->leave->quote($workspace, $item->user, $item->type, $item->start_date, $item->end_date, $item->half),
                'available_days' => $this->balances->available($workspace, $item->type, $item->user, $item->start_date->year),
            ] : []),
        ];
    }
}
