<?php

namespace App\Http\Controllers\Api;

use App\Models\AttendanceIdentity;
use App\Models\BiotimeCommand;
use App\Models\Office;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\BiotimeCommands;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Who can use the attendance machines. Every change goes through BiotimeCommands and the office's connector. */
class MachineAccessController extends ApiController
{
    public function show(Request $request, string $workspace, User $user, BiotimeCommands $commands)
    {
        $membership = $this->membership($request);
        $setup = $membership->allows(Permissions::ATTENDANCE_SETUP);
        abort_unless($setup || $membership->allows(Permissions::PEOPLE_REMOVE), 403, 'You do not have permission to do that.');
        $model = $this->workspace($request);
        $this->member($model->id, $user);

        $identities = AttendanceIdentity::query()->where('workspace_id', $model->id)->where('user_id', $user->id)->orderBy('id')->get();
        // Enough to say what removing them will do.
        $removal = [
            'on_machine' => $identities->isNotEmpty(),
            // Then someone who is not matched may still be on one.
            'uses_machines' => $model->offices()->whereHas('connector')->exists(),
            'takes_changes' => $identities->isNotEmpty() && $identities->every(fn ($identity) => $commands->takesChanges($identity->biotime_server_id)),
        ];
        if (! $setup) {
            return response()->json($removal);
        }

        $offices = $this->offices($model->offices()->with(['connector.server', 'terminals'])->orderBy('id')->get(), $commands);
        $latest = BiotimeCommand::query()->where('workspace_id', $model->id)
            ->where(fn ($query) => $query->where('user_id', $user->id)->orWhereIn('attendance_identity_id', $identities->modelKeys()))
            ->where('status', '!=', BiotimeCommand::CANCELLED)
            ->latest('id')->first();

        return response()->json([
            ...$removal,
            'employees' => $identities->map(fn (AttendanceIdentity $identity) => [
                'code' => $identity->code,
                'name' => $identity->name,
                'blocked' => $identity->blocked_at !== null,
                // Null until the connector has said which areas they are in.
                'office_ids' => $identity->areas === null ? null : $offices
                    ->filter(fn ($office) => $office['server_id'] === $identity->biotime_server_id && array_intersect($office['areas'], $identity->areas) !== [])
                    ->pluck('id')->values(),
            ]),
            'change' => $latest?->summary(),
            'offices' => $offices->map(fn ($office) => [
                'id' => $office['id'],
                'name' => $office['name'],
                'takes_changes' => $office['takes_changes'],
                // BioTime cannot tell offices in one area apart.
                'same_as' => $offices->filter(fn ($other) => $other['id'] !== $office['id']
                    && $other['server_id'] === $office['server_id'] && array_intersect($other['areas'], $office['areas']) !== [])->pluck('id')->values(),
                'departments' => $office['departments'],
                'next_code' => $office['next_code'],
            ])->values(),
        ]);
    }

    public function store(Request $request, string $workspace, User $user, BiotimeCommands $commands)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        $model = $this->workspace($request);
        $this->member($model->id, $user);
        $data = $request->validate([
            'office_id' => ['required', 'integer', Rule::exists('offices', 'id')->where('workspace_id', $model->id)],
            // BioTime takes up to 20 digits.
            'code' => ['required', 'string', 'regex:/^[0-9]{1,20}$/'],
            'department_id' => ['required', 'integer'],
        ], ['code.regex' => 'A BioTime ID is up to 20 digits.']);

        $commands->add($model, $user, $model->offices()->findOrFail($data['office_id']), $data['code'], $data['department_id'], $request->user());

        return $this->show($request, $workspace, $user, $commands)->setStatusCode(201);
    }

    public function updateOffices(Request $request, string $workspace, User $user, BiotimeCommands $commands)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        $model = $this->workspace($request);
        $this->member($model->id, $user);
        $data = $request->validate([
            'office_ids' => ['required', 'array', 'min:1', 'max:200'],
            'office_ids.*' => ['integer', 'distinct', Rule::exists('offices', 'id')->where('workspace_id', $model->id)],
        ]);
        $commands->setOffices($model, $user, $data['office_ids'], $request->user());

        return $this->show($request, $workspace, $user, $commands);
    }

    /** Off the machine, for anyone in BioTime. Nobody leaves the workspace by it. */
    public function takeOff(Request $request, string $workspace, AttendanceIdentity $identity, BiotimeCommands $commands)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        abort_unless($identity->workspace_id === $this->workspace($request)->id, 404);
        $commands->takeOff($identity, $request->user());

        return response()->json(['ok' => true]);
    }

    public function putBack(Request $request, string $workspace, AttendanceIdentity $identity, BiotimeCommands $commands)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        abort_unless($identity->workspace_id === $this->workspace($request)->id, 404);
        $commands->putBack($identity, $request->user());

        return response()->json(['ok' => true]);
    }

    public function retry(Request $request, string $workspace, BiotimeCommand $command, BiotimeCommands $commands)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_SETUP);
        abort_unless($command->workspace_id === $this->workspace($request)->id, 404);
        $commands->retry($command, $request->user());

        return response()->json(['ok' => true]);
    }

    /**
     * The offices with a machine in BioTime.
     *
     * @param  Collection<int, Office>  $offices
     */
    private function offices(Collection $offices, BiotimeCommands $commands): Collection
    {
        $next = [];

        return $offices
            ->filter(fn (Office $office) => $office->connector?->server !== null)
            ->map(function (Office $office) use ($commands, &$next) {
                $server = $office->connector->server;

                return [
                    'id' => $office->id,
                    'name' => $office->name,
                    'server_id' => $server->id,
                    'areas' => $commands->areasOf(collect([$office->id])),
                    'takes_changes' => $commands->takesChanges($server->id),
                    'departments' => $server->departments ?? [],
                    'next_code' => $next[$server->id] ??= $this->nextCode($server->id),
                ];
            })
            ->filter(fn (array $office) => $office['areas'] !== [])
            ->values();
    }

    /** One past the highest. An ID much longer than the others, such as a phone number, does not count. */
    private function nextCode(int $serverId): string
    {
        $codes = AttendanceIdentity::query()->where('biotime_server_id', $serverId)->pluck('code')
            ->concat(BiotimeCommand::query()->open()->where('biotime_server_id', $serverId)->pluck('code'))
            ->filter(fn (string $code) => ctype_digit($code) && strlen($code) <= 15)->values();
        $usual = $codes->map(fn (string $code) => strlen($code))->sort()->values()->get(intdiv($codes->count(), 2)) ?? 1;

        return (string) ($codes->filter(fn (string $code) => strlen($code) <= $usual + 1)->map(fn (string $code) => (int) $code)->max() + 1);
    }

    private function member(int $workspaceId, User $user): void
    {
        abort_unless(WorkspaceMember::query()->where('workspace_id', $workspaceId)->where('user_id', $user->id)->exists(), 404);
    }
}
