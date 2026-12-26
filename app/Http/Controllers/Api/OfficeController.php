<?php

namespace App\Http\Controllers\Api;

use App\Models\AttendanceConnector;
use App\Models\AttendanceDay;
use App\Models\AttendanceIdentity;
use App\Models\AttendancePunch;
use App\Models\AttendanceTerminal;
use App\Models\BiotimeCommand;
use App\Models\Office;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\AuditLogger;
use App\Services\BiotimeCommands;
use App\Services\ConnectorTokens;
use App\Services\MachineAttendance;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Offices, how people punch in each, their connector tokens, and who is who in BioTime. */
class OfficeController extends ApiController
{
    public function index(Request $request)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        $workspace = $this->workspace($request);
        $offices = $workspace->offices()->with(['connector.import', 'connector.server', 'terminals'])->orderBy('id')->get();
        $people = WorkspaceMember::query()->where('workspace_id', $workspace->id)->get(['user_id', 'office_id']);
        $firstId = $offices->first()?->id;

        return response()->json([
            'offices' => $offices->map(fn (Office $office) => [
                'id' => $office->id,
                'name' => $office->name,
                'attendance_type' => $office->attendance_type,
                'machine_since' => $office->machine_since?->toDateString(),
                'people' => $people->filter(fn ($member) => ($member->office_id ?? $firstId) === $office->id)->count(),
                'connector' => $office->connector ? $this->presentConnector($office->connector) : null,
                'had_connector' => $office->connectors()->exists(),
                'terminals' => $office->terminals->map(fn (AttendanceTerminal $terminal) => [
                    ...$terminal->only(['serial', 'name', 'area']),
                    'last_activity_at' => $terminal->last_activity_at?->toIso8601String(),
                    // Only the connector knows, so nobody does while it is quiet.
                    'online' => $terminal->last_activity_at === null || ! in_array($office->connector?->status(), ['working', 'paused'], true)
                        ? null
                        : $terminal->last_activity_at->gt(now()->subMinutes(AttendanceTerminal::QUIET_MINUTES)),
                ])->values(),
            ]),
            // Nobody has to say who someone blocked is.
            'unmatched' => AttendanceIdentity::query()->where('workspace_id', $workspace->id)->whereNull('user_id')->whereNull('blocked_at')->count(),
            'employees' => AttendanceIdentity::query()->where('workspace_id', $workspace->id)->count(),
            'waiting_days' => DB::table('attendance_rebuilds')->where('workspace_id', $workspace->id)->count(),
            // People who left have no card any more, so their block is shown here.
            'changes' => BiotimeCommand::query()->where('workspace_id', $workspace->id)
                ->where('status', '!=', BiotimeCommand::CANCELLED)
                ->where('created_at', '>', now()->subDays(30))
                ->latest('id')->limit(20)->get()->map(fn (BiotimeCommand $command) => $command->summary()),
            'review_days' => AttendanceDay::query()->where('workspace_id', $workspace->id)->where('needs_review', true)->count(),
        ]);
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $this->requireOwner($request);
        $workspace = $this->workspace($request);
        $office = $workspace->offices()->create(['name' => $this->officeName($request), 'attendance_type' => Office::APP]);
        $audit->record('office.added', $workspace, $request->user(), ['name' => $office->name], $office, $request);

        return $this->index($request)->setStatusCode(201);
    }

    public function update(Request $request, string $workspace, Office $office, MachineAttendance $machine, AuditLogger $audit)
    {
        $this->requireOwner($request);
        $this->ownOffice($request, $office);
        $data = ['name' => $request->has('name') ? $this->officeName($request, $office) : $office->name]
            + $request->validate(['attendance_type' => ['sometimes', Rule::in(Office::TYPES)]]);
        $before = $office->only(['name', 'attendance_type']);
        $type = $data['attendance_type'] ?? $office->attendance_type;

        if ($office->attendance_type === Office::APP && $type !== Office::APP) {
            $data['machine_since'] = $machine->workDate($this->workspace($request), now());
        } elseif ($type === Office::APP) {
            $data['machine_since'] = null;
        }

        $office->update($data);
        if (isset($data['machine_since'])) {
            // Punches from earlier today are already here.
            $machine->enqueueOffice($office, $data['machine_since']);
        }

        $audit->record('office.updated', $this->workspace($request), $request->user(), [
            'before' => $before,
            'after' => $office->only(['name', 'attendance_type']),
        ], $office, $request);

        return $this->index($request);
    }

    public function destroy(Request $request, string $workspace, Office $office, AuditLogger $audit)
    {
        $this->requireOwner($request);
        $this->ownOffice($request, $office);
        abort_if($this->workspace($request)->offices()->count() === 1, 422, 'A workspace needs at least one office.');
        abort_if(AttendancePunch::query()->where('office_id', $office->id)->exists(), 422, 'This office has attendance records, so it cannot be deleted.');
        abort_if(WorkspaceMember::query()->where('office_id', $office->id)->exists(), 422, 'Move the people in this office to another one first.');

        $audit->record('office.removed', $this->workspace($request), $request->user(), ['name' => $office->name], $office, $request);
        $office->delete();

        return $this->index($request);
    }

    /** The only time the token is shown. */
    public function issueToken(Request $request, string $workspace, Office $office, ConnectorTokens $tokens, AuditLogger $audit)
    {
        $this->requireOwner($request);
        $this->ownOffice($request, $office);
        $newServer = (bool) ($request->validate(['new_server' => ['sometimes', 'boolean']])['new_server'] ?? false);
        $issued = $tokens->issue($office, $request->user(), $newServer);
        $audit->record('connector.token_created', $this->workspace($request), $request->user(), ['office' => $office->name], $issued['connector'], $request);

        return response()->json(['token' => $issued['token']], 201);
    }

    public function cancelToken(Request $request, string $workspace, Office $office, ConnectorTokens $tokens, AuditLogger $audit)
    {
        $this->requireOwner($request);
        $this->ownOffice($request, $office);
        $tokens->cancel($office);
        $audit->record('connector.token_cancelled', $this->workspace($request), $request->user(), ['office' => $office->name], $office, $request);

        return $this->index($request);
    }

    public function allowNewComputer(Request $request, string $workspace, Office $office, AuditLogger $audit)
    {
        $this->requireOwner($request);
        $this->ownOffice($request, $office);
        $office->connectors()->whereNull('revoked_at')->update(['installation_id' => null, 'computer_name' => null]);
        $audit->record('connector.computer_released', $this->workspace($request), $request->user(), ['office' => $office->name], $office, $request);

        return $this->index($request);
    }

    public function placeMember(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        $model = $this->workspace($request);
        $data = $request->validate(['office_id' => ['required', 'integer', Rule::exists('offices', 'id')->where('workspace_id', $model->id)]]);
        $member = WorkspaceMember::query()->where('workspace_id', $model->id)->where('user_id', $user->id)->firstOrFail();
        if ($model->location_restricted && $model->location_guards_login && $model->offices()->find($data['office_id'])->machineOnly()) {
            // People there can sign in from anywhere, and who has to be at the office is the owner's to say.
            abort_unless($this->membership($request)->role === WorkspaceMember::OWNER, 403, 'Only the workspace owner can move someone to a machine-only office while signing in needs the office.');
        }
        $member->update($data);
        $audit->record('member.office_changed', $model, $request->user(), ['member_id' => $user->id, 'office_id' => $data['office_id']], $user, $request);
        $ably->announce($model->id, 'member.changed');

        return response()->json(['ok' => true]);
    }

    public function employees(Request $request, BiotimeCommands $commands)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        $workspace = $this->workspace($request);
        $names = $workspace->members()->get(['users.id', 'users.name'])->groupBy(fn (User $user) => $this->nameKey($user->name));
        $employees = AttendanceIdentity::query()->where('workspace_id', $workspace->id)->withCount('punches')->orderBy('name')->get();
        $takesChanges = $employees->pluck('biotime_server_id')->unique()->mapWithKeys(fn ($id) => [$id => $commands->takesChanges($id)]);
        // The newest one of each, while it is under way or after it failed.
        $changes = BiotimeCommand::query()
            ->whereIn('id', BiotimeCommand::query()->selectRaw('max(id)')->where('workspace_id', $workspace->id)
                ->whereNotNull('attendance_identity_id')->where('status', '!=', BiotimeCommand::CANCELLED)->groupBy('attendance_identity_id'))
            ->where('status', '!=', BiotimeCommand::DONE)->get()->keyBy('attendance_identity_id');

        return response()->json([
            'employees' => $employees->map(function (AttendanceIdentity $identity) use ($names, $takesChanges, $changes) {
                $same = $names->get($this->nameKey($identity->name));

                return [
                    'id' => $identity->id,
                    'code' => $identity->code,
                    'name' => $identity->name,
                    'department' => $identity->department,
                    'punches' => $identity->punches_count,
                    'user_id' => $identity->user_id,
                    'blocked' => $identity->blocked_at !== null,
                    'takes_changes' => $takesChanges[$identity->biotime_server_id],
                    'change' => $changes->get($identity->id)?->summary(),
                    // Only a suggestion: two people can share a name.
                    'suggested_user_id' => $identity->user_id === null && $same?->count() === 1 ? $same->first()->id : null,
                ];
            }),
        ]);
    }

    public function matchEmployee(Request $request, string $workspace, AttendanceIdentity $identity, MachineAttendance $machine, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        $model = $this->workspace($request);
        abort_unless($identity->workspace_id === $model->id, 404);
        $data = $request->validate([
            'user_id' => ['present', 'nullable', 'integer', Rule::exists('workspace_members', 'user_id')->where('workspace_id', $model->id)],
        ]);
        $before = $identity->user_id;

        if ($before !== $data['user_id']) {
            // Matched by hand now, so nobody else gets it back by rejoining.
            $identity->update([...$data, 'former_user_id' => null]);
            foreach (array_filter([$before, $data['user_id']]) as $userId) {
                $machine->enqueueIdentity($identity, $userId);
            }
            $audit->record('attendance.employee_matched', $model, $request->user(), [
                'employee' => $identity->name,
                'code' => $identity->code,
                'from' => $before,
                'to' => $data['user_id'],
            ], $identity, $request);
            // Recent days show at once; the scheduler does the rest.
            defer(fn () => $machine->workQueue(5));
        }

        return response()->json(['ok' => true]);
    }

    private function presentConnector(AttendanceConnector $connector): array
    {
        $import = $connector->import;
        $months = collect($import?->months ?? []);

        return [
            'status' => $connector->status(),
            'hint' => $connector->hint,
            'computer' => $connector->computer_name,
            'version' => $connector->version,
            'changes_allowed' => $connector->changes_allowed,
            'last_seen_at' => $connector->last_seen_at?->toIso8601String(),
            'error' => $connector->last_error,
            'created_at' => $connector->created_at?->toIso8601String(),
            'import' => $import ? [
                'done' => $import->done,
                'until' => $import->until->toDateString(),
                'months' => $months->count(),
                'months_done' => $months->where('done', true)->count(),
                'biotime' => $months->where('done', true)->sum('biotime'),
                'smackchat' => $months->where('done', true)->sum('smackchat'),
            ] : null,
        ];
    }

    private function officeName(Request $request, ?Office $office = null): string
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('offices', 'name')->where('workspace_id', $this->workspace($request)->id)->ignore($office?->id)],
        ], ['name.unique' => 'There is already an office with that name.'])['name'];
    }

    private function ownOffice(Request $request, Office $office): void
    {
        abort_unless($office->workspace_id === $this->workspace($request)->id, 404);
    }

    private function nameKey(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
}
