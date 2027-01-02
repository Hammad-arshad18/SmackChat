<?php

namespace App\Http\Controllers\Api;

use App\Models\LeaveQuota;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\AuditLogger;
use App\Services\LeaveBalances;
use App\Services\LeaveService;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Leave types, quotas and who approves. Each change answers with the whole page, like the offices. */
class LeaveSettingsController extends ApiController
{
    public function __construct(
        private LeaveBalances $balances,
        private LeaveService $leave,
        private AuditLogger $audit,
        private AblyPublisher $ably,
    ) {}

    public function index(Request $request)
    {
        $this->requirePermission($request, Permissions::LEAVE_MANAGE);
        $workspace = $this->workspace($request)->fresh();
        $year = $this->balances->year($workspace);
        $types = $workspace->leaveTypes()->with('quotas')->withCount('requests')->orderBy('name')->get();
        $members = $this->leave->members($workspace);

        return response()->json([
            'year' => $year,
            'default_approver_id' => $workspace->leave_approver_id,
            'types' => $types->map(function (LeaveType $type) use ($year) {
                $quota = $this->balances->quota($type, 0, $year);

                return [
                    'id' => $type->id,
                    'name' => $type->name,
                    'active' => $type->active,
                    // With any, it can only be turned off.
                    'requests' => $type->requests_count,
                    'counting' => $type->counting,
                    'first_year' => $type->first_year,
                    'quota_days' => $quota?->units === null ? null : $quota->units / 2,
                    'carry_days' => ($quota?->carry_units ?? 0) / 2,
                ];
            }),
            'people' => $members->map(fn (?int $approverId, int $userId) => [
                'user_id' => $userId,
                'approver_id' => $approverId,
                'effective_approver_id' => $this->leave->approverId($workspace, $userId, $members),
                // Only what differs from everyone else's.
                'quotas' => $types
                    ->map(fn (LeaveType $type) => ['type_id' => $type->id, 'quota' => $this->balances->quota($type, $userId, $year)])
                    ->filter(fn (array $row) => $row['quota']?->scope_key === $userId)
                    ->map(fn (array $row) => ['type_id' => $row['type_id'], 'quota_days' => $row['quota']->units === null ? null : $row['quota']->units / 2])
                    ->values(),
            ])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $this->requirePermission($request, Permissions::LEAVE_MANAGE);
        $workspace = $this->workspace($request);
        $data = $this->typeInput($request, $workspace);
        $type = $workspace->leaveTypes()->create([
            'name' => $data['name'],
            'counting' => $data['counting'],
            'active' => true,
            'first_year' => $data['first_year'],
        ]);
        $this->setQuota($type, 0, LeaveQuota::DAYS, $data['quota_days'], $data['carry_days']);
        $this->changed($request, 'leave.type_added', $data, $type);

        return $this->index($request)->setStatusCode(201);
    }

    public function update(Request $request, string $workspace, LeaveType $type)
    {
        $this->requirePermission($request, Permissions::LEAVE_MANAGE);
        $workspaceModel = $this->ownType($request, $type);
        $data = $this->typeInput($request, $workspaceModel, $type);
        $type->update([
            'name' => $data['name'],
            'counting' => $data['counting'],
            'active' => $data['active'] ?? $type->active,
            'first_year' => $data['first_year'],
        ]);
        $this->setQuota($type, 0, LeaveQuota::DAYS, $data['quota_days'], $data['carry_days']);
        $this->changed($request, 'leave.type_changed', $data, $type);

        return $this->index($request);
    }

    /** Only a type nobody ever asked for: the others are turned off. */
    public function destroy(Request $request, string $workspace, LeaveType $type)
    {
        $this->requirePermission($request, Permissions::LEAVE_MANAGE);
        $this->leave->deleteType($this->ownType($request, $type), $type);
        $this->changed($request, 'leave.type_deleted', ['name' => $type->name], $type);

        return $this->index($request);
    }

    /** One person's own days a year, or back to what everyone gets. */
    public function updateQuota(Request $request, string $workspace, User $user, LeaveType $type)
    {
        $this->requirePermission($request, Permissions::LEAVE_MANAGE);
        $workspaceModel = $this->ownType($request, $type);
        $this->member($workspaceModel, $user);
        $data = $request->validate([
            'inherit' => ['sometimes', 'boolean'],
            // Null means no limit, so it has to be said and never assumed.
            'quota_days' => [...($request->boolean('inherit') ? [] : ['present']), ...$this->days()],
        ]);
        $inherit = (bool) ($data['inherit'] ?? false);
        $this->setQuota($type, $user->id, $inherit ? LeaveQuota::DEFAULT : LeaveQuota::DAYS, $data['quota_days'] ?? null, 0);
        $this->changed($request, 'leave.quota_changed', [
            'member_id' => $user->id,
            'leave_type' => $type->name,
            'quota_days' => $inherit ? 'default' : ($data['quota_days'] ?? 'unlimited'),
        ], $user);

        return $this->index($request);
    }

    /** Whoever approves leave is chosen by the owner and admins, not by someone given leave settings. */
    public function updateApprover(Request $request)
    {
        $this->requireManager($request);
        $workspace = $this->workspace($request);
        $id = $this->approver($request, $workspace);
        $workspace->update(['leave_approver_id' => $id]);
        $this->changed($request, 'leave.approver_changed', ['approver_id' => $id], $workspace);

        return $this->index($request);
    }

    public function updateMemberApprover(Request $request, string $workspace, User $user)
    {
        $this->requireManager($request);
        $workspaceModel = $this->workspace($request);
        $member = $this->member($workspaceModel, $user);
        $id = $this->approver($request, $workspaceModel, $user);
        $member->update(['leave_approver_id' => $id]);
        $this->changed($request, 'leave.approver_changed', ['member_id' => $user->id, 'approver_id' => $id], $user);

        return $this->index($request);
    }

    // ---- shared ------------------------------------------------------------------------------

    private function typeInput(Request $request, Workspace $workspace, ?LeaveType $type = null): array
    {
        $year = $this->balances->year($workspace);

        return $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('leave_types', 'name')->where('workspace_id', $workspace->id)->ignore($type)],
            'counting' => ['required', Rule::in([LeaveType::WORKING, LeaveType::CALENDAR])],
            // Null is no limit; 0 makes a type that is always unpaid.
            'quota_days' => ['present', ...$this->days()],
            'carry_days' => ['required', ...$this->days()],
            'first_year' => ['required', 'integer', 'min:'.min($year - 5, $type?->first_year ?? $year), 'max:'.($year + 1)],
            'active' => ['sometimes', 'boolean'],
        ], ['name.unique' => 'There is already a leave type with that name.', 'multiple_of' => 'Use whole or half days.']);
    }

    /** @return array<int, string> */
    private function days(): array
    {
        return ['nullable', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'];
    }

    /** From this year on; the years before keep what they had. */
    private function setQuota(LeaveType $type, int $userId, string $mode, int|float|string|null $days, int|float|string $carry): void
    {
        LeaveQuota::query()->updateOrCreate(
            ['leave_type_id' => $type->id, 'scope_key' => $userId, 'from_year' => $this->balances->year($type->workspace)],
            [
                'user_id' => $userId ?: null,
                'mode' => $mode === LeaveQuota::DAYS && $days === null ? LeaveQuota::UNLIMITED : $mode,
                'units' => $days === null ? null : (int) round($days * 2),
                'carry_units' => (int) round($carry * 2),
            ],
        );
    }

    private function approver(Request $request, Workspace $workspace, ?User $for = null): ?int
    {
        return $request->validate([
            'user_id' => [
                'present', 'nullable', 'integer',
                Rule::exists('workspace_members', 'user_id')->where('workspace_id', $workspace->id),
                ...($for ? [Rule::notIn([$for->id])] : []),
            ],
        ], ['user_id.not_in' => 'Someone cannot approve their own leave.'])['user_id'];
    }

    private function ownType(Request $request, LeaveType $type): Workspace
    {
        abort_unless($type->workspace_id === $this->workspace($request)->id, 404);

        return $this->workspace($request);
    }

    private function member(Workspace $workspace, User $user): WorkspaceMember
    {
        return WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->firstOrFail();
    }

    private function changed(Request $request, string $action, array $details, $subject): void
    {
        $this->audit->record($action, $this->workspace($request), $request->user(), $details, $subject, $request);
        $this->ably->announce($this->workspace($request)->id, 'leave.changed');
    }
}
