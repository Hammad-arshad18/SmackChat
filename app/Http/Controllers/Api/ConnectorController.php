<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceConnector;
use App\Models\AttendanceIdentity;
use App\Models\AttendanceTerminal;
use App\Models\BiotimeServer;
use App\Services\MachineAttendance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the SmackChat Connector calls. Its docs/api.md is the contract; change both together.
 * The office always comes from the token, never from the request.
 */
class ConnectorController extends Controller
{
    public function hello(Request $request)
    {
        $data = $request->validate([
            'computer_name' => ['nullable', 'string', 'max:120'],
            'version' => ['nullable', 'string', 'max:20'],
            'timezone' => ['required', 'timezone:all'],
            'server_key' => ['nullable', 'string', 'max:40'],
        ]);
        $connector = $this->connector($request);
        $server = $connector->server;

        if ($server === null) {
            $server = isset($data['server_key'])
                ? BiotimeServer::query()->where('workspace_id', $connector->workspace_id)->where('key', $data['server_key'])->first()
                : BiotimeServer::query()->create(['workspace_id' => $connector->workspace_id, 'key' => (string) Str::uuid()]);
        }

        if ($server === null || (isset($data['server_key']) && $server->key !== $data['server_key'])) {
            return response()->json(['message' => 'This office is tied to another BioTime server.'], 409);
        }

        $server->update(['timezone' => $data['timezone']]);
        $connector->update([
            'biotime_server_id' => $server->id,
            'computer_name' => $data['computer_name'] ?? null,
            'version' => $data['version'] ?? null,
        ]);

        return response()->json([
            'connector_id' => $connector->id,
            'office' => ['id' => $connector->office->id, 'name' => $connector->office->name],
            'workspace' => ['id' => $connector->workspace->id, 'name' => $connector->workspace->name],
            'server_key' => $server->key,
        ]);
    }

    /** The office's complete list of machines. One left out is released for another office. */
    public function terminals(Request $request)
    {
        $data = $request->validate([
            'terminals' => ['present', 'array', 'max:200'],
            'terminals.*.serial' => ['required', 'string', 'max:64', 'distinct'],
            'terminals.*.name' => ['required', 'string', 'max:120'],
            'terminals.*.area' => ['nullable', 'string', 'max:120'],
        ]);
        $connector = $this->ready($request);
        $serials = array_column($data['terminals'], 'serial');

        $clash = DB::transaction(function () use ($connector, $data, $serials) {
            $taken = AttendanceTerminal::query()
                ->where('workspace_id', $connector->workspace_id)
                ->whereIn('serial', $serials)
                ->whereNotNull('office_id')
                ->where('office_id', '!=', $connector->office_id)
                ->lockForUpdate()
                ->pluck('serial');
            if ($taken->isNotEmpty()) {
                return $taken;
            }

            AttendanceTerminal::query()->where('office_id', $connector->office_id)->whereNotIn('serial', $serials)->update(['office_id' => null]);
            foreach ($data['terminals'] as $terminal) {
                AttendanceTerminal::query()->updateOrCreate(
                    ['workspace_id' => $connector->workspace_id, 'serial' => $terminal['serial']],
                    ['office_id' => $connector->office_id, 'name' => $terminal['name'], 'area' => $terminal['area'] ?? null],
                );
            }

            return null;
        });

        return $clash
            ? response()->json(['message' => 'Machine '.$clash->implode(', ').' belongs to another office in SmackChat.'], 423)
            : response()->json(['ok' => true]);
    }

    public function employees(Request $request)
    {
        $data = $request->validate([
            'employees' => ['present', 'array', 'max:500'],
            'employees.*.code' => ['required', 'string', 'max:64', 'distinct'],
            'employees.*.name' => ['required', 'string', 'max:160'],
            'employees.*.department' => ['nullable', 'string', 'max:120'],
        ]);
        $connector = $this->ready($request);

        AttendanceIdentity::query()->upsert(
            array_map(fn (array $employee) => [
                'workspace_id' => $connector->workspace_id,
                'biotime_server_id' => $connector->biotime_server_id,
                'code' => $employee['code'],
                'name' => $employee['name'],
                'department' => $employee['department'] ?? null,
            ], $data['employees']),
            ['biotime_server_id', 'code'],
            ['name', 'department'],
        );

        return response()->json(['ok' => true]);
    }

    public function punches(Request $request, MachineAttendance $machine)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:live,recheck,history'],
            'punches' => ['present', 'array', 'max:500'],
            'punches.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'punches.*.employee_code' => ['nullable', 'string', 'max:64'],
            'punches.*.time' => ['required', 'date_format:Y-m-d\TH:i:s'],
            'punches.*.state' => ['nullable', 'string', 'max:16'],
            'punches.*.terminal' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json(['results' => $machine->receive($this->ready($request), $data['mode'], $data['punches'])]);
    }

    public function import(Request $request, MachineAttendance $machine)
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:64'],
            'until' => ['required', 'date_format:Y-m-d'],
            'done' => ['required', 'boolean'],
            'months' => ['present', 'array', 'max:1200'],
            'months.*.year' => ['required', 'integer', 'between:1970,2100'],
            'months.*.month' => ['required', 'integer', 'between:1,12'],
            'months.*.done' => ['required', 'boolean'],
            'months.*.biotime' => ['required', 'integer', 'min:0'],
            'months.*.smackchat' => ['required', 'integer', 'min:0'],
            'months.*.rejected' => ['required', 'integer', 'min:0'],
        ]);
        $connector = $this->ready($request);
        $import = $connector->imports()->updateOrCreate(
            ['external_id' => $data['id']],
            ['office_id' => $connector->office_id, 'until' => $data['until'], 'done' => $data['done'], 'months' => $data['months']],
        );

        // Punches already here from before the import may now be built too.
        if ($import->wasRecentlyCreated) {
            $machine->enqueueOffice($connector->office, null, $data['until']);
        }

        return response()->json(['ok' => true]);
    }

    public function heartbeat(Request $request)
    {
        $data = $request->validate([
            'version' => ['nullable', 'string', 'max:20'],
            'biotime_ok' => ['required', 'boolean'],
            'paused' => ['required', 'boolean'],
            'error' => ['nullable', 'string', 'max:2000'],
        ]);

        $connector = $this->connector($request);
        $working = $data['biotime_ok'] && ! $data['paused'] && blank($data['error'] ?? null);
        $connector->update([
            'version' => $data['version'] ?? null,
            'biotime_ok' => $data['biotime_ok'],
            'paused' => $data['paused'],
            'last_error' => isset($data['error']) ? Str::limit($data['error'], 480) : null,
            'last_seen_at' => now(),
            'synced_at' => $working ? now() : $connector->synced_at,
            'warned_at' => null,
        ]);

        return response()->json(['ok' => true]);
    }

    private function connector(Request $request): AttendanceConnector
    {
        return $request->attributes->get('connector');
    }

    /** Everything but hello needs to know which BioTime the data is from. */
    private function ready(Request $request): AttendanceConnector
    {
        $connector = $this->connector($request);
        abort_if($connector->server === null, 409, 'Connect this office again in the connector.');

        return $connector;
    }
}
