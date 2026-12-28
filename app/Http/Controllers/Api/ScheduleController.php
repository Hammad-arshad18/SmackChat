<?php

namespace App\Http\Controllers\Api;

use App\Models\Holiday;
use App\Models\SpecialHours;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\AttendanceService;
use App\Services\AuditLogger;
use App\Services\LeaveCalendar;
use App\Services\LeaveService;
use App\Services\MachineAttendance;
use App\Services\OfficePresence;
use App\Services\ScheduleInspector;
use App\Support\OfficeNetwork;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ScheduleController extends ApiController
{
    public function show(Request $request, ScheduleInspector $inspector, LeaveCalendar $calendar)
    {
        $workspace = $this->workspace($request);
        $timesheet = $workspace->channels()->where('type', 'attendance')->with('members:id,name,avatar_color,avatar_path,updated_at')->first();

        $local = now()->timezone($workspace->timezone);
        $weekStart = $local->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekEnd = $weekStart->copy()->addDays(6);

        return response()->json([
            'schedule' => [
                'timezone' => $workspace->timezone,
                'work_start' => $workspace->clockLabel($workspace->work_start),
                'work_end' => $workspace->clockLabel($workspace->work_end),
                'break_allowance_minutes' => (int) ($workspace->break_allowance_minutes ?? 0),
                'window_minutes' => $workspace->windowMinutes(),
                'standard_day_minutes' => $workspace->standardDayMinutes(),
                'work_days' => array_map('intval', $workspace->work_days ?? []),
                'week_starts_on' => $weekStart->toDateString(),
                'week_ends_on' => $weekEnd->toDateString(),
                'week_expected_minutes' => $calendar->expectedMinutes(
                    $workspace,
                    $inspector->workingDates($workspace, $weekStart, $weekEnd),
                    $calendar->between($workspace, $weekStart->toDateString(), $weekEnd->toDateString(), $request->user()->id),
                ),
                'location_restricted' => (bool) $workspace->location_restricted,
                'location_mode' => app(OfficePresence::class)->mode($workspace),
                'location_guards_login' => (bool) $workspace->location_guards_login,
                'location_latitude' => $workspace->location_latitude,
                'location_longitude' => $workspace->location_longitude,
                'location_radius_m' => (int) ($workspace->location_radius_m ?? 250),
                'location_allowed_ips' => array_values($workspace->location_allowed_ips ?? []),
                'viewer_ip' => $request->ip(),
                'viewer_network' => OfficeNetwork::entryFor($request->ip()),
                'today' => $inspector->describe($workspace, now()),
                'holidays' => $workspace->holidays()->orderBy('observed_on')->get()->map(fn (Holiday $holiday) => [
                    'id' => $holiday->id,
                    'name' => $holiday->name,
                    'observed_on' => $holiday->observed_on->toDateString(),
                    'repeats_yearly' => $holiday->repeats_yearly,
                ]),
                'special_hours' => $workspace->specialHours()->get()->map(fn (SpecialHours $hours) => $hours->present()),
                'timesheet' => $timesheet ? [
                    'slug' => $timesheet->slug,
                    'members' => $timesheet->members->map(fn ($user) => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'avatar_color' => $user->avatar_color,
                        'avatar_url' => $user->avatarUrl(),
                    ])->values(),
                ] : null,
            ],
        ]);
    }

    public function update(Request $request, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::SCHEDULE_MANAGE);
        $data = $request->validate([
            'timezone' => ['required', 'timezone:all'],
            'work_start' => ['required', 'date_format:H:i'],
            'work_end' => ['required', 'date_format:H:i', 'after:work_start'],
            'break_allowance_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
            'work_days' => ['required', 'array', 'min:1'],
            'work_days.*' => ['integer', Rule::in([1, 2, 3, 4, 5, 6, 7])],
            'location_restricted' => ['sometimes', 'boolean'],
            'location_mode' => ['sometimes', Rule::in(OfficePresence::MODES)],
            'location_guards_login' => ['sometimes', 'boolean'],
            'location_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'location_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'location_radius_m' => ['nullable', 'integer', 'min:25', 'max:100000'],
            'location_allowed_ips' => ['sometimes', 'nullable', 'array', 'max:50'],
            'location_allowed_ips.*' => ['string', 'max:64'],
        ]);

        $workspace = $this->workspace($request);
        $startMinutes = $this->clockMinutes($data['work_start']);
        $endMinutes = $this->clockMinutes($data['work_end']);
        $window = max(0, $endMinutes - $startMinutes);
        $breakAllowance = (int) ($data['break_allowance_minutes'] ?? $workspace->break_allowance_minutes ?? 0);

        if ($breakAllowance > $window) {
            return response()->json([
                'message' => 'Break allowance cannot be longer than the office window.',
                'errors' => ['break_allowance_minutes' => ['Pick a break shorter than the open window.']],
            ], 422);
        }

        $updates = [
            'timezone' => $data['timezone'],
            'work_start' => $data['work_start'].':00',
            'work_end' => $data['work_end'].':00',
            'break_allowance_minutes' => $breakAllowance,
            'work_days' => array_values(array_unique(array_map('intval', $data['work_days']))),
        ];

        $updates += $this->placeUpdates($request, $workspace, $data);

        $workspace->update($updates);

        $audit->record('schedule.updated', $workspace, $request->user(), [
            'timezone' => $updates['timezone'],
            'work_start' => $updates['work_start'],
            'work_end' => $updates['work_end'],
            'work_days' => $updates['work_days'],
            'break_allowance_minutes' => $updates['break_allowance_minutes'],
            'location_restricted' => $workspace->location_restricted,
            'location_mode' => $workspace->location_mode,
            'location_guards_login' => $workspace->location_guards_login,
        ], null, $request);

        return $this->show($request, app(ScheduleInspector::class), app(LeaveCalendar::class));
    }

    public function storeHoliday(Request $request, AuditLogger $audit, LeaveService $leave)
    {
        $this->requirePermission($request, Permissions::SCHEDULE_MANAGE);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'observed_on' => ['required', 'date'],
            'repeats_yearly' => ['sometimes', 'boolean'],
        ]);

        $holiday = DB::transaction(function () use ($request, $data, $leave) {
            $holiday = $this->workspace($request)->holidays()->create([
                'name' => $data['name'],
                'observed_on' => $data['observed_on'],
                'repeats_yearly' => (bool) ($data['repeats_yearly'] ?? false),
            ]);
            $leave->holidayAdded($this->workspace($request));

            return $holiday;
        });

        $audit->record('holiday.added', $this->workspace($request), $request->user(), [
            'name' => $holiday->name,
            'observed_on' => $holiday->observed_on->toDateString(),
        ], $holiday, $request);

        return response()->json([
            'holiday' => [
                'id' => $holiday->id,
                'name' => $holiday->name,
                'observed_on' => $holiday->observed_on->toDateString(),
                'repeats_yearly' => $holiday->repeats_yearly,
            ],
        ], 201);
    }

    public function destroyHoliday(Request $request, string $workspace, Holiday $holiday, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::SCHEDULE_MANAGE);
        abort_unless($holiday->workspace_id === $this->workspace($request)->id, 404);
        $audit->record('holiday.removed', $this->workspace($request), $request->user(), [
            'name' => $holiday->name,
            'observed_on' => $holiday->observed_on->toDateString(),
        ], $holiday, $request);
        $holiday->delete();

        return response()->json(['ok' => true]);
    }

    public function storeSpecialHours(Request $request)
    {
        return $this->saveSpecialHours($request, new SpecialHours(['workspace_id' => $this->workspace($request)->id]));
    }

    /** Also while it lasts: the end of Ramadan is only known the evening before. */
    public function updateSpecialHours(Request $request, string $workspace, SpecialHours $hours)
    {
        abort_unless($hours->workspace_id === $this->workspace($request)->id, 404);

        return $this->saveSpecialHours($request, $hours);
    }

    public function destroySpecialHours(Request $request, string $workspace, SpecialHours $hours)
    {
        $this->requirePermission($request, Permissions::SCHEDULE_MANAGE);
        abort_unless($hours->workspace_id === $this->workspace($request)->id, 404);
        $hours->delete();
        $this->hoursChanged($request, 'special_hours.removed', $hours, [$hours->present()]);

        return response()->json(['ok' => true]);
    }

    private function saveSpecialHours(Request $request, SpecialHours $hours)
    {
        $this->requirePermission($request, Permissions::SCHEDULE_MANAGE);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'starts_on' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on', 'before:2100-01-01'],
            'work_start' => ['required', 'date_format:H:i'],
            'work_end' => ['required', 'date_format:H:i', 'after:work_start'],
            'break_allowance_minutes' => ['required', 'integer', 'min:0', 'max:480'],
        ], ['ends_on.after_or_equal' => 'The last day cannot be before the first.', 'work_end.after' => 'The office has to close after it opens.']);

        if ($data['break_allowance_minutes'] >= $this->clockMinutes($data['work_end']) - $this->clockMinutes($data['work_start'])) {
            throw ValidationException::withMessages(['break_allowance_minutes' => 'Pick a break shorter than the open window.']);
        }

        $before = $hours->exists ? $hours->present() : null;
        DB::transaction(function () use ($workspace, $hours, $data) {
            // Two people adding the same weeks at once would leave a day with two sets of hours.
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->first();
            $clash = $workspace->specialHours()->whereKeyNot($hours->id ?? 0)
                ->whereDate('starts_on', '<=', $data['ends_on'])->whereDate('ends_on', '>=', $data['starts_on'])->first();
            if ($clash) {
                throw ValidationException::withMessages(['starts_on' => 'These dates overlap with '.$clash->name.'.']);
            }
            $hours->fill([...$data, 'work_start' => $data['work_start'].':00', 'work_end' => $data['work_end'].':00'])->save();
        });
        $this->hoursChanged($request, $before ? 'special_hours.changed' : 'special_hours.added', $hours, array_filter([$before, $hours->present()]));

        return response()->json(['special_hours' => $hours->present()], $before ? 200 : 201);
    }

    /**
     * Days that were already worked follow the new hours too.
     *
     * @param  list<array<string, mixed>>  $versions  as they were and as they are
     */
    private function hoursChanged(Request $request, string $action, SpecialHours $hours, array $versions): void
    {
        $workspace = $this->workspace($request)->unsetRelation('specialHours');
        $from = min(array_column($versions, 'starts_on'));
        $until = min(max(array_column($versions, 'ends_on')), now()->timezone($workspace->timezone)->toDateString());
        if ($from <= $until) {
            app(AttendanceService::class)->hoursChanged($workspace, $from, $until);
            $machine = app(MachineAttendance::class);
            $machine->enqueueDates($workspace, $from, $until);
            // Recent days show at once; the scheduler does the rest.
            defer(fn () => $machine->workQueue(5));
        }

        app(AuditLogger::class)->record($action, $workspace, $request->user(), collect($hours->present())->except('id')->all(), $hours, $request);
        app(AblyPublisher::class)->announce($workspace->id, 'attendance.changed');
    }

    /**
     * The approved place and what it guards. Only the owner sets it: an admin
     * may save the rest of the schedule, but not move the office.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function placeUpdates(Request $request, Workspace $workspace, array $data): array
    {
        $current = [
            'location_restricted' => (bool) $workspace->location_restricted,
            'location_mode' => app(OfficePresence::class)->mode($workspace),
            'location_guards_login' => (bool) $workspace->location_guards_login,
            'location_latitude' => $workspace->location_latitude,
            'location_longitude' => $workspace->location_longitude,
            'location_radius_m' => (int) ($workspace->location_radius_m ?? 250),
            'location_allowed_ips' => OfficeNetwork::normalize($workspace->location_allowed_ips),
        ];
        $sent = array_intersect_key($data, $current);

        if ($sent === []) {
            return [];
        }

        $invalid = collect($sent['location_allowed_ips'] ?? [])
            ->map(fn ($entry) => trim((string) $entry))
            ->contains(fn ($entry) => $entry !== '' && ! OfficeNetwork::isValidEntry($entry));

        if ($invalid) {
            throw ValidationException::withMessages([
                'location_allowed_ips' => ['Use public IPs or CIDR ranges like 203.0.113.10 or 203.0.113.0/24.'],
            ]);
        }

        $next = [...$current, ...$sent];
        $next['location_restricted'] = (bool) $next['location_restricted'];
        $next['location_guards_login'] = (bool) $next['location_guards_login'];
        $next['location_latitude'] = $this->coordinate($next['location_latitude']);
        $next['location_longitude'] = $this->coordinate($next['location_longitude']);
        $next['location_radius_m'] = (int) ($next['location_radius_m'] ?? 250);
        $next['location_allowed_ips'] = OfficeNetwork::normalize($next['location_allowed_ips']);

        if ($this->membership($request)->role !== WorkspaceMember::OWNER) {
            // Older clients send the whole form back; only a change is refused.
            abort_unless($next === $current, 403, 'Only the workspace owner can change the office presence rule.');

            return [];
        }

        if ($next['location_restricted']) {
            $mode = $next['location_mode'];

            if ($mode !== OfficePresence::NETWORK && ($next['location_latitude'] === null || $next['location_longitude'] === null)) {
                throw ValidationException::withMessages([
                    'location_latitude' => ['Set the approved latitude and longitude before turning this on.'],
                ]);
            }

            if ($mode !== OfficePresence::LOCATION && $next['location_allowed_ips'] === []) {
                throw ValidationException::withMessages([
                    'location_allowed_ips' => ['Add at least one office network IP before turning this on.'],
                ]);
            }
        }

        return $next;
    }

    /** Seven decimals, like the column, so an unchanged pin compares equal. */
    private function coordinate(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 7);
    }

    private function clockMinutes(string $value): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $value));

        return ($hour * 60) + $minute;
    }
}
