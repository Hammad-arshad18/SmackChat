<?php

namespace App\Http\Controllers\Api;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AuditLogger;
use App\Services\LeaveBalances;
use App\Services\LeaveCalendar;
use App\Services\LeaveService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The Leave page. Requests, with their reason and note, are for the person, whoever
 * decides, the owner and admins. Coworkers get `away` and nothing else.
 */
class LeaveController extends ApiController
{
    /** Everyone's approver, read once for a list. */
    private ?Collection $members = null;

    public function __construct(
        private LeaveService $leave,
        private LeaveBalances $balances,
        private AuditLogger $audit,
    ) {}

    public function index(Request $request, LeaveCalendar $calendar)
    {
        $workspace = $this->workspace($request);
        $user = $request->user();
        $thisYear = $this->balances->year($workspace);
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'min:2000', 'max:'.($thisYear + 1)]])['year'] ?? $thisYear);
        $approver = User::query()->find($this->leave->approverId($workspace, $user->id));

        return response()->json([
            'types' => $workspace->leaveTypes()->where('active', true)->orderBy('name')->get()->map(fn (LeaveType $type) => [
                'id' => $type->id,
                'name' => $type->name,
            ]),
            'balances' => $this->balances->summary($workspace, $user, $year),
            'approver' => $approver ? ['id' => $approver->id, 'name' => $approver->name] : null,
            'mine' => $this->list($request, $year, fn ($query) => $query->where('user_id', $user->id)),
            'to_decide' => $this->leave->waitingFor($workspace, $user)->load(['user', 'type.quotas'])->map(fn (LeaveRequest $item) => $this->present($request, $item)),
            // Everyone's for the owner and admins. An approver gets the people they decide for.
            'all' => $this->list($request, $year, $this->membership($request)->managesOffice()
                ? null
                : fn ($query) => $query->whereIn('user_id', $this->leave->decidesFor($workspace, $user))),
            'away' => $this->upcoming($workspace, $calendar),
        ]);
    }

    /** What this person has left this year, for pages that show no more of leave than that. */
    public function balances(Request $request)
    {
        $workspace = $this->workspace($request);
        $year = $this->balances->year($workspace);

        return response()->json(['year' => $year, 'balances' => $this->balances->summary($workspace, $request->user(), $year)]);
    }

    /** What a request would use, before it is sent. */
    public function preview(Request $request)
    {
        [$type, $start, $end, $half] = $this->input($request);

        return response()->json([
            'quote' => $this->leave->quote($this->workspace($request), $request->user(), $type, $start, $end, $half),
            // Before this request; null for no limit.
            'available_days' => $this->balances->available($this->workspace($request), $type, $request->user(), $start->year),
        ]);
    }

    public function store(Request $request)
    {
        [$type, $start, $end, $half] = $this->input($request);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:1000']])['reason'] ?? null;
        $item = $this->leave->submit($this->workspace($request), $request->user(), $type, $start, $end, $half, $reason);
        $this->log($request, 'leave.requested', $item);

        return response()->json(['request' => $this->present($request, $item)], 201);
    }

    public function decide(Request $request, string $workspace, LeaveRequest $leaveRequest)
    {
        $workspaceModel = $this->own($request, $leaveRequest);
        abort_unless($this->leave->canDecide($this->membership($request), $workspaceModel, $leaveRequest), 403, 'This request is for someone else to decide.');
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            // Half a day: the approver says whether it is paid. Full days: whether those past the quota are.
            'paid' => [Rule::requiredIf($request->boolean('approve') && $leaveRequest->half !== null), 'boolean'],
            'pay_over_quota' => ['sometimes', 'boolean'],
            'over_days' => ['required_if:approve,true', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $item = $data['approve']
            ? $this->leave->approve($workspaceModel, $leaveRequest, $request->user(), (bool) ($data['paid'] ?? false), (bool) ($data['pay_over_quota'] ?? false), (float) $data['over_days'], $data['note'] ?? null)
            : $this->leave->reject($workspaceModel, $leaveRequest, $request->user(), $data['note'] ?? null);
        $this->log($request, $data['approve'] ? 'leave.approved' : 'leave.rejected', $item);

        return response()->json(['request' => $this->present($request, $item->load('days'))]);
    }

    public function cancel(Request $request, string $workspace, LeaveRequest $leaveRequest)
    {
        $workspaceModel = $this->own($request, $leaveRequest);
        $actor = $this->membership($request);
        abort_unless($leaveRequest->user_id === $request->user()->id || $this->leave->canDecide($actor, $workspaceModel, $leaveRequest), 403, 'You cannot cancel this request.');
        $item = $this->leave->cancel($workspaceModel, $leaveRequest, $actor, $request->user());
        $this->log($request, 'leave.cancelled', $item);

        return response()->json(['request' => $this->present($request, $item)]);
    }

    private function own(Request $request, LeaveRequest $item): Workspace
    {
        abort_unless($item->workspace_id === $this->workspace($request)->id, 404);

        return $this->workspace($request);
    }

    /** @return array{LeaveType, Carbon, Carbon, ?string} */
    private function input(Request $request): array
    {
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->where('workspace_id', $workspace->id)->where('active', true)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'half' => ['nullable', Rule::in(LeaveRequest::HALVES)],
        ]);
        $start = Carbon::parse($data['start_date']);
        $end = Carbon::parse($data['end_date']);
        $this->leave->checkDates($workspace, $start, $end, $data['half'] ?? null);

        return [LeaveType::query()->with('quotas')->findOrFail($data['leave_type_id']), $start, $end, $data['half'] ?? null];
    }

    /** Requests that touch the year, newest first. */
    private function list(Request $request, int $year, ?\Closure $scope = null)
    {
        return LeaveRequest::query()
            ->with(['type.quotas', 'user', 'decider:id,name', 'days'])
            ->where('workspace_id', $this->workspace($request)->id)
            ->whereDate('start_date', '<=', $year.'-12-31')
            ->whereDate('end_date', '>=', $year.'-01-01')
            ->when($scope, $scope)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (LeaveRequest $item) => $this->present($request, $item));
    }

    private function present(Request $request, LeaveRequest $item): array
    {
        $workspace = $this->workspace($request);
        $this->members ??= $this->leave->members($workspace);
        $decides = $item->status === LeaveRequest::PENDING && $this->leave->canDecide($this->membership($request), $workspace, $item, $this->members);
        $approved = $item->status === LeaveRequest::APPROVED;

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
            'paid_days' => $approved ? $item->days->sum('paid_units') / 2 : null,
            'unpaid_days' => $approved ? $item->days->sum(fn ($day) => $day->units - $day->paid_units) / 2 : null,
            'can_cancel' => $this->leave->canCancel($this->membership($request), $workspace, $item, $this->members),
            'can_decide' => $decides,
            // The numbers to decide on, as they stand now.
            ...($decides ? [
                ...$this->leave->quote($workspace, $item->user, $item->type, $item->start_date, $item->end_date, $item->half),
                'available_days' => $this->balances->available($workspace, $item->type, $item->user, $item->start_date->year),
            ] : []),
        ];
    }

    /** Who is off in the next 30 days, for everyone. */
    private function upcoming(Workspace $workspace, LeaveCalendar $calendar)
    {
        $today = now()->timezone($workspace->timezone);

        return $calendar->between($workspace, $today->toDateString(), $today->copy()->addDays(30)->toDateString())
            ->groupBy('leave_request_id')
            ->map(fn ($days) => [
                'user_id' => $days->first()->user_id,
                'type' => $days->first()->type->name,
                'half' => $days->first()->request->half,
                'from' => $days->first()->date->toDateString(),
                'until' => $days->first()->request->end_date->toDateString(),
            ])
            ->values();
    }

    private function log(Request $request, string $action, LeaveRequest $item): void
    {
        $this->audit->record($action, $this->workspace($request), $request->user(), [
            'member_id' => $item->user_id,
            'leave_type' => $item->type->name,
            'start_date' => $item->start_date->toDateString(),
            'end_date' => $item->end_date->toDateString(),
        ], $item, $request);
    }
}
