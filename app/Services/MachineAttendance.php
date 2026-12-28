<?php

namespace App\Services;

use App\Models\AttendanceConnector;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendanceIdentity;
use App\Models\AttendanceImport;
use App\Models\AttendancePunch;
use App\Models\AttendanceTerminal;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns attendance machine punches into attendance days.
 *
 * Punches are saved as they came and never changed. A day is worked out from all of its
 * punches again whenever one arrives, so the order they arrive in does not matter.
 *
 * While a day is running, punches alternate in and out, until the office's working hours end:
 * from then on a punch is a check-out, and a later one moves the check-out to its own time.
 * After the cutoff the first punch is the check-in and the last one that counted is the
 * check-out. Time between counts as a break only when the machine recorded it as one.
 */
class MachineAttendance
{
    /** Two reads this close together are one punch. */
    private const SAME_PUNCH_SECONDS = 60;

    /** In "both", pressing the button and touching the machine on the way in is one act. */
    private const SAME_ACT_SECONDS = 600;

    /** After working hours, a second touch this soon after checking out is the same check-out. */
    private const SAME_CHECKOUT_SECONDS = 300;

    /** How far ahead a machine's clock may run before its punches are refused. */
    private const CLOCK_SLACK_MINUTES = 10;

    /** A batch touching more days than this is worked out by the scheduler instead. */
    private const DAYS_AT_ONCE = 25;

    public function __construct(
        private AttendanceCalculator $calculator,
        private ScheduleInspector $inspector,
        private AttendanceService $attendance,
        private AblyPublisher $ably,
    ) {}

    // ---- receiving ---------------------------------------------------------------------------

    /**
     * @param  array<int, array{id: string, employee_code: ?string, time: string, state?: ?string, terminal: ?string}>  $punches
     * @return array<int, array{id: string, status: string, reason: ?string}>
     */
    public function receive(AttendanceConnector $connector, string $mode, array $punches): array
    {
        $workspace = $connector->workspace;
        $timezone = $connector->server->timezone;
        $terminals = AttendanceTerminal::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('serial', array_unique(array_filter(array_column($punches, 'terminal'))))
            ->get()->keyBy('serial');
        $known = AttendancePunch::query()
            ->where('biotime_server_id', $connector->biotime_server_id)
            ->whereIn('external_id', array_column($punches, 'id'))
            ->pluck('external_id')->flip();

        $results = [];
        $rows = [];
        $codes = [];

        foreach ($punches as $punch) {
            $terminal = $terminals->get($punch['terminal'] ?? '');
            $reason = match (true) {
                $terminal === null || $terminal->office_id === null => 'unknown_terminal',
                $terminal->office_id !== $connector->office_id => 'other_office',
                blank($punch['employee_code'] ?? null) => 'no_employee',
                default => null,
            };

            if ($reason !== null) {
                $results[] = ['id' => $punch['id'], 'status' => 'rejected', 'reason' => $reason];

                continue;
            }

            if ($known->has($punch['id'])) {
                $results[] = ['id' => $punch['id'], 'status' => 'duplicate', 'reason' => null];

                continue;
            }

            $at = Carbon::parse($punch['time'], $timezone)->setTimezone(config('app.timezone'));
            if ($at->gt(now()->addMinutes(self::CLOCK_SLACK_MINUTES))) {
                $results[] = ['id' => $punch['id'], 'status' => 'rejected', 'reason' => 'future_time'];

                continue;
            }

            $known->put($punch['id'], true);
            $codes[$punch['employee_code']] = true;
            $rows[] = [
                'code' => $punch['employee_code'],
                'workspace_id' => $workspace->id,
                'biotime_server_id' => $connector->biotime_server_id,
                'office_id' => $connector->office_id,
                'attendance_terminal_id' => $terminal->id,
                'external_id' => $punch['id'],
                'punched_at' => $at,
                'work_date' => $this->workDate($workspace, $at),
                'state' => $punch['state'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $results[] = ['id' => $punch['id'], 'status' => 'saved', 'reason' => null];
        }

        if ($rows === []) {
            return $results;
        }

        $identities = $this->identities($connector, array_map('strval', array_keys($codes)));
        $rows = array_map(function (array $row) use ($identities) {
            $row['attendance_identity_id'] = $identities->get($row['code'])->id;
            unset($row['code']);

            return $row;
        }, $rows);
        // Ignoring a clash covers the same batch arriving twice at once.
        AttendancePunch::query()->insertOrIgnore($rows);
        if ($mode !== 'history') {
            $this->warnAboutBlocked($workspace, $identities, $rows, $terminals);
        }

        $days = collect($rows)
            ->map(fn (array $row) => ['user_id' => $identities->first(fn ($i) => $i->id === $row['attendance_identity_id'])->user_id, 'work_date' => $row['work_date']])
            ->filter(fn (array $day) => $day['user_id'] !== null)
            ->unique(fn (array $day) => $day['user_id'].'|'.$day['work_date'])
            ->values();
        $this->enqueue($workspace, $days);

        if ($mode !== 'history' && $days->count() <= self::DAYS_AT_ONCE) {
            $this->work($workspace, $days);
        }

        return $results;
    }

    /** A machine that was offline may not have heard that someone is blocked. The owner is told once. */
    private function warnAboutBlocked(Workspace $workspace, Collection $identities, array $rows, Collection $terminals): void
    {
        foreach (BiotimeCommands::blockedUses($identities, $rows) as $use) {
            $identity = $use['identity'];
            // Marked first, so a mail server that is down does not mean one for every punch.
            $identity->update(['use_warned_at' => now()]);
            $place = $terminals->firstWhere('id', $use['attendance_terminal_id'])?->name ?? 'a machine';
            $at = $use['punched_at']->copy()->timezone($workspace->timezone)->format('j M, g:i A');
            defer(fn () => BiotimeCommands::mail(
                $workspace,
                $identity->name.' used '.$place.' after being blocked',
                $identity->name.' (BioTime ID '.$identity->code.') used '.$place.' at '.$at.', after being blocked in BioTime. '
                .'The machine may have been offline and not know yet. Delete them from the user list on the machine itself, and check any door it opens.',
            ));
        }
    }

    /** @param  array<int, string>  $codes */
    private function identities(AttendanceConnector $connector, array $codes): Collection
    {
        $find = fn () => AttendanceIdentity::query()
            ->where('biotime_server_id', $connector->biotime_server_id)
            ->whereIn('code', $codes)->get()->keyBy('code');
        $found = $find();
        $missing = array_filter($codes, fn (string $code) => ! $found->has($code));

        if ($missing === []) {
            return $found;
        }

        // Someone BioTime no longer lists, or has not told us about yet.
        AttendanceIdentity::query()->insertOrIgnore(array_map(fn (string $code) => [
            'workspace_id' => $connector->workspace_id,
            'biotime_server_id' => $connector->biotime_server_id,
            'code' => $code,
            'name' => 'Employee '.$code,
            'created_at' => now(),
            'updated_at' => now(),
        ], array_values($missing)));

        return $find();
    }

    /** The day a moment belongs to: before the cutoff it is still the evening before. */
    public function workDate(Workspace $workspace, Carbon $at): string
    {
        return $at->copy()->timezone($workspace->timezone)->subMinutes($this->cutoffMinutes())->toDateString();
    }

    private function cutoffMinutes(): int
    {
        return (int) config('smackchat.attendance_cutoff_minutes', 240);
    }

    // ---- queue -------------------------------------------------------------------------------

    /** @param  Collection<int, array{user_id: int, work_date: string}>  $days */
    private function enqueue(Workspace $workspace, Collection $days): void
    {
        foreach ($days->chunk(500) as $some) {
            DB::table('attendance_rebuilds')->insertOrIgnore($some->map(fn (array $day) => [
                'workspace_id' => $workspace->id, ...$day,
            ])->values()->all());
        }
    }

    /** Every day of these employees, for example after matching one to a person. */
    public function enqueueIdentity(AttendanceIdentity $identity, int $userId): void
    {
        $this->enqueueWhere($identity->workspace_id, $userId, fn ($query) => $query->where('attendance_identity_id', $identity->id));
    }

    /** Every matched day the office has punches for, between two dates. */
    public function enqueueOffice(Office $office, ?string $from = null, ?string $until = null): void
    {
        $this->enqueueWhere($office->workspace_id, null, fn ($query) => $query
            ->where('attendance_punches.office_id', $office->id)
            ->when($from, fn ($q) => $q->where('attendance_punches.work_date', '>=', $from))
            ->when($until, fn ($q) => $q->where('attendance_punches.work_date', '<=', $until)));
    }

    /** The office hours of these dates changed, and with them which touch was the way out. */
    public function enqueueDates(Workspace $workspace, string $from, string $until): void
    {
        $this->enqueueWhere($workspace->id, null, fn ($query) => $query
            ->where('attendance_punches.work_date', '>=', $from)
            ->where('attendance_punches.work_date', '<=', $until.' 23:59:59'));
    }

    private function enqueueWhere(int $workspaceId, ?int $userId, callable $filter): void
    {
        $query = DB::table('attendance_punches')
            ->join('attendance_identities', 'attendance_identities.id', '=', 'attendance_punches.attendance_identity_id')
            ->where('attendance_punches.workspace_id', $workspaceId)
            ->when($userId === null, fn ($q) => $q->whereNotNull('attendance_identities.user_id'))
            ->tap($filter)
            ->distinct()
            ->select('attendance_punches.workspace_id');
        $userId === null
            ? $query->addSelect('attendance_identities.user_id')
            : $query->selectRaw('? as user_id', [$userId]);
        $query->addSelect('attendance_punches.work_date');

        DB::table('attendance_rebuilds')->insertOrIgnoreUsing(['workspace_id', 'user_id', 'work_date'], $query);
    }

    /** Works out waiting days, newest first, until the time is up. Returns how many. */
    public function workQueue(float $seconds): int
    {
        $until = microtime(true) + $seconds;
        $done = 0;

        while (microtime(true) < $until) {
            $some = DB::table('attendance_rebuilds')->orderByDesc('work_date')->limit(50)->get();
            if ($some->isEmpty()) {
                break;
            }

            foreach ($some->groupBy('workspace_id') as $workspaceId => $days) {
                $workspace = Workspace::query()->with('holidays')->find($workspaceId);
                $done += $this->work($workspace, $days->map(fn ($day) => ['user_id' => $day->user_id, 'work_date' => substr($day->work_date, 0, 10)]));
            }
        }

        return $done;
    }

    /** @param  Collection<int, array{user_id: int, work_date: string}>  $days */
    private function work(Workspace $workspace, Collection $days): int
    {
        $users = User::query()->whereIn('id', $days->pluck('user_id')->unique())->get()->keyBy('id');
        $changed = [];

        foreach ($days as $day) {
            // Taken off the queue first: a punch arriving meanwhile puts it back.
            DB::table('attendance_rebuilds')
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $day['user_id'])
                ->where('work_date', $day['work_date'])
                ->delete();

            if ($user = $users->get($day['user_id'])) {
                $built = $this->rebuild($workspace, $user, $day['work_date']);
                if ($built?->isProvisional()) {
                    $changed[] = $built;
                }
            }
        }

        $this->announce($workspace, $changed);

        return $days->count();
    }

    /** @param  array<int, AttendanceDay>  $days */
    public function announce(Workspace $workspace, array $days): void
    {
        if ($days === []) {
            return;
        }

        $shifts = array_map(fn (AttendanceDay $day) => [$day->user_id, $this->attendance->presentDay($day)], $days);
        defer(function () use ($workspace, $shifts) {
            foreach ($shifts as [$userId, $shift]) {
                $this->ably->publishShift($workspace->id, $userId, $shift);
            }
            // Every member hears this channel, so it says only that something changed.
            $this->ably->publishWorkspace($workspace->id, 'attendance.changed');
        });
    }

    // ---- building a day ----------------------------------------------------------------------

    /**
     * @param  bool  $machineOnly  A manager chose the machine's punches over what SmackChat had.
     * @return AttendanceDay|null the day as it is now, or null when there is none to show
     */
    public function rebuild(Workspace $workspace, User $user, string $date, bool $machineOnly = false): ?AttendanceDay
    {
        return DB::transaction(function () use ($workspace, $user, $date, $machineOnly) {
            // One person at a time, also when the day does not exist yet.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $day = AttendanceDay::query()
                ->with('allEvents')
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $user->id)
                ->whereDate('work_date', $date)
                ->first();

            // A person's correction is the last word.
            if ($day?->corrected_at !== null) {
                return $day;
            }

            $punches = $this->punches($workspace, $user, $date);
            if ($punches->isEmpty()) {
                return $this->withoutPunches($day);
            }

            $live = $this->isLive($workspace, $user, $date);
            if (! $live && ! $machineOnly && ! $this->isImported($punches, $date)) {
                return $day?->source === 'app' ? null : $day;
            }

            $appEvents = $day ? $day->allEvents->where('source', 'app')->values() : collect();
            if ($appEvents->isEmpty() && $day?->source === 'app') {
                // An old day with only totals still counts as SmackChat's own.
                $appEvents = $live ? $appEvents : collect([true]);
            }

            if (! $live && ! $machineOnly && $appEvents->isNotEmpty()) {
                if ($day->source === 'app' && ! $day->needs_review) {
                    $day->update(['needs_review' => true]);
                }

                return null;
            }

            $acts = $this->acts($punches, $machineOnly || ! $live ? collect() : $appEvents, $this->workEnd($workspace, $date));
            $closed = $date < $this->workDate($workspace, now());

            return $this->save($workspace, $user, $date, $day, $punches, $acts, $closed, $appEvents->isNotEmpty() && ! $machineOnly, $live);
        });
    }

    /** @return Collection<int, AttendancePunch> */
    private function punches(Workspace $workspace, User $user, string $date): Collection
    {
        return AttendancePunch::query()
            ->whereIn('attendance_identity_id', AttendanceIdentity::query()
                ->where('workspace_id', $workspace->id)->where('user_id', $user->id)->select('id'))
            ->where('work_date', $date)
            ->orderBy('punched_at')->orderBy('id')
            ->get();
    }

    /** The person's own office decides, wherever they punched. */
    private function isLive(Workspace $workspace, User $user, string $date): bool
    {
        return (bool) $workspace->officeOf($user)?->usesMachineOn($date);
    }

    private function isImported(Collection $punches, string $date): bool
    {
        return AttendanceImport::query()
            ->whereIn('office_id', $punches->pluck('office_id')->unique())
            ->whereDate('until', '>=', $date)
            ->exists();
    }

    /** When the office's working hours end on a day, or null on a day it is closed. */
    private function workEnd(Workspace $workspace, string $date): ?Carbon
    {
        $workspace->loadMissing('holidays');
        $open = $this->inspector->describe($workspace, Carbon::parse($date.' 12:00:00', $workspace->timezone))['office_open'];

        return $open ? Carbon::parse($date.' '.$this->inspector->clock($workspace->hoursOn($date)['work_end']), $workspace->timezone) : null;
    }

    /**
     * What happened, in order, with double reads removed.
     *
     * The machine does not say what a touch means. The first is the way in, and after that each
     * one turns in to out and out to in. Once working hours have ended a touch is always the way
     * out: a second one soon after changes nothing, and a later one is the new check-out.
     *
     * @return array<int, array{at: Carbon, is: string, app: bool, touch: bool}> `is`: in, out, break or back
     */
    private function acts(Collection $punches, Collection $appEvents, ?Carbon $workEnd): array
    {
        $app = $appEvents->map(fn (AttendanceEvent $event) => [
            'at' => $event->happened_at,
            'is' => ['check_in' => 'in', 'check_out' => 'out', 'break_in' => 'break', 'break_out' => 'back'][$event->type],
            'app' => true,
            'touch' => false,
        ]);
        // BioTime's states 2 and 3 are "break out" (leaving) and "break in" (coming back). Its
        // check-in and check-out states are not used: people rarely press the right key.
        $machine = $punches->map(fn (AttendancePunch $punch) => [
            'at' => $punch->punched_at,
            'is' => ['2' => 'break', '3' => 'back'][$punch->state] ?? 'in',
            'app' => false,
            'touch' => ! in_array($punch->state, ['2', '3'], true),
        ]);

        $acts = [];
        foreach ($app->concat($machine)->sortBy(fn (array $act) => $act['at']->getTimestamp())->values() as $act) {
            $before = $acts === [] ? null : $acts[array_key_last($acts)];
            $gap = $before ? $act['at']->getTimestamp() - $before['at']->getTimestamp() : null;

            if ($before && $act['touch'] && $gap <= ($before['app'] ? self::SAME_ACT_SECONDS : self::SAME_PUNCH_SECONDS)) {
                continue;
            }
            if ($before && ! $act['touch'] && ! $before['touch'] && $act['is'] === $before['is'] && $gap <= self::SAME_PUNCH_SECONDS) {
                continue;
            }
            if ($before && $before['touch'] && in_array($act['is'], ['in', 'out'], true) && $act['app'] && $gap <= self::SAME_ACT_SECONDS) {
                // The button says what the touch meant. The earlier time stands.
                $acts[array_key_last($acts)] = ['at' => $before['at'], 'is' => $act['is'], 'app' => true, 'touch' => false];

                continue;
            }

            if ($before && $act['touch']) {
                // The first act of a day is the way in, whatever it was.
                $isOut = count($acts) > 1 && $before['is'] === 'out';
                $afterHours = $workEnd !== null && $act['at']->gte($workEnd);

                if ($afterHours && $isOut && $gap <= self::SAME_CHECKOUT_SECONDS) {
                    continue;
                }
                $act['is'] = $isOut && ! $afterHours ? 'in' : 'out';
            }
            $acts[] = $act;
        }

        return $acts;
    }

    /** @param  array<int, array{at: Carbon, is: string}>  $acts */
    private function save(
        Workspace $workspace,
        User $user,
        string $date,
        ?AttendanceDay $day,
        Collection $punches,
        array $acts,
        bool $closed,
        bool $withApp,
        bool $live,
    ): AttendanceDay {
        $first = $acts[0]['at'];
        $last = $acts[array_key_last($acts)]['at'];
        $status = 'out';
        $events = [['check_in', $first]];
        $onBreak = false;

        foreach ($acts as $index => $act) {
            $status = ['in' => 'open', 'back' => 'open', 'break' => 'on_break', 'out' => 'out'][$act['is']];

            if ($index === 0) {
                $status = 'open';
            } elseif ($act['is'] === 'break' && ! $onBreak) {
                $events[] = ['break_in', $act['at']];
                $onBreak = true;
            } elseif ($onBreak && $act['is'] !== 'break') {
                $events[] = ['break_out', $act['at']];
                $onBreak = false;
            }
        }

        $missing = $closed && count($acts) === 1;
        $out = ! $missing && ($closed || $status === 'out') ? $last : null;
        if ($out) {
            $events[] = ['check_out', $out];
        }

        $totals = $missing
            ? ['work_minutes' => 0, 'break_minutes' => 0]
            : $this->calculator->summarize(
                collect($events)->map(fn (array $event) => (object) ['type' => $event[0], 'happened_at' => $event[1]]),
                // Still in: a day with only machine punches counts up to the last of its events.
                $out ?? ($withApp ? now() : $events[array_key_last($events)][1]),
            );
        $midday = Carbon::parse($date.' 12:00:00', $workspace->timezone);
        $context = $this->inspector->describe($workspace, $midday);
        $outside = $context['office_open'] && (
            $this->inspector->describe($workspace, $first)['outside_hours']
            || ($out && $this->inspector->describe($workspace, $out)['outside_hours'])
        );

        $day ??= new AttendanceDay(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'work_date' => $date]);
        $day->fill([
            'check_in_at' => $first,
            'check_out_at' => $out,
            'status' => $missing || $out ? 'completed' : $status,
            'work_minutes' => $totals['work_minutes'],
            'break_minutes' => $totals['break_minutes'],
            'outside_hours' => $outside,
            'non_working_day' => $context['non_working_day'],
            'holiday_name' => $context['holiday'],
            'source' => $withApp ? 'both' : 'machine',
            'office_id' => $punches->first()->office_id,
            'missing_checkout' => $missing,
            'needs_review' => false,
            // History goes straight to filed, so nothing old is ever posted to Timesheets.
            'filed_at' => $live ? $day->filed_at : ($day->filed_at ?? now()),
        ])->save();

        $day->allEvents()->where('source', 'machine')->delete();
        $day->allEvents()->where('source', '!=', 'machine')->update(['superseded' => true]);
        foreach ($events as [$type, $at]) {
            $day->allEvents()->create(['type' => $type, 'happened_at' => $at, 'source' => 'machine']);
        }

        return $day->fresh(['events', 'workspace', 'user']);
    }

    /** The punches moved to someone else, for example after a wrong match was put right. */
    private function withoutPunches(?AttendanceDay $day): ?AttendanceDay
    {
        if ($day === null || $day->source === 'app') {
            return null;
        }

        $day->allEvents()->where('source', 'machine')->delete();
        $own = $day->allEvents()->orderBy('happened_at')->get();
        if ($own->isEmpty()) {
            $day->delete();

            return null;
        }

        $day->allEvents()->update(['superseded' => false]);
        $out = $own->last()->type === 'check_out' ? $own->last()->happened_at : null;
        $totals = $this->calculator->summarize($own, $out ?? now());
        $day->update([
            'source' => 'app',
            'office_id' => null,
            'check_in_at' => $own->first()->happened_at,
            'check_out_at' => $out,
            'status' => $out ? 'completed' : ($own->last()->type === 'break_in' ? 'on_break' : 'open'),
            'missing_checkout' => false,
            ...$totals,
        ]);

        return $day->fresh(['events', 'workspace', 'user']);
    }

    /**
     * Every punch the machine has for a day, with the part it has in the day's hours. Null is a
     * punch that changed nothing: out and back in during the day, or a second touch on the way out.
     *
     * @return array<int, array{at: string, counted: ?string}>
     */
    public function touches(AttendanceDay $day): array
    {
        // A corrected day's machine events are superseded, so none of its punches count.
        $counted = $day->events()->where('source', 'machine')->orderBy('id')->get()
            ->mapWithKeys(fn (AttendanceEvent $event) => [$event->happened_at->getTimestamp() => $event->type]);

        return $this->punches($day->workspace, $day->user, $day->work_date->toDateString())
            ->map(fn (AttendancePunch $punch) => [
                'at' => $punch->punched_at->toIso8601String(),
                // Taken once: of two machines reading the same second, one made the event.
                'counted' => $counted->pull($punch->punched_at->getTimestamp()),
            ])->all();
    }

    /** After an app punch in an office that uses both. Without machine punches the day stays as it is. */
    public function combine(Workspace $workspace, User $user, AttendanceDay $day): AttendanceDay
    {
        $date = $day->work_date->toDateString();

        return $this->punches($workspace, $user, $date)->isEmpty()
            ? $day
            : $this->rebuild($workspace, $user, $date) ?? $day;
    }

    // ---- after the cutoff --------------------------------------------------------------------

    /** Settles machine days whose cutoff has passed, and posts each to Timesheets once. */
    public function closeDays(): int
    {
        $closed = 0;
        $waiting = AttendanceDay::query()
            ->with(['workspace', 'user'])
            ->where('source', '!=', 'app')
            ->whereNull('filed_at')
            ->where('work_date', '<', now()->addDay()->toDateString())
            ->orderBy('id')
            ->limit(500)
            ->get();

        foreach ($waiting as $day) {
            $date = $day->work_date->toDateString();
            if ($date >= $this->workDate($day->workspace, now())) {
                continue;
            }

            $built = $this->rebuild($day->workspace, $day->user, $date) ?? $day->fresh();
            if ($built === null) {
                continue;
            }

            // Marked first: a failed post is better than the same hours posted every five minutes.
            $built->update(['filed_at' => now()]);
            if (! $built->missing_checkout && $built->check_out_at) {
                $this->attendance->postTimesheet($built->workspace, $built->user, $built);
            }
            $closed++;
        }

        return $closed + $this->closeStrandedShifts();
    }

    /**
     * A shift started with the button before the office went over to the machine. The button
     * is gone, so its person cannot end it; a manager sets the time instead.
     */
    private function closeStrandedShifts(): int
    {
        $closed = 0;
        $open = AttendanceDay::query()
            ->with(['workspace', 'user'])
            ->where('source', 'app')
            ->whereIn('status', ['open', 'on_break'])
            ->whereIn('workspace_id', Office::query()->where('attendance_type', Office::MACHINE)->select('workspace_id'))
            ->get();

        foreach ($open as $day) {
            if ($day->work_date->toDateString() < $this->workDate($day->workspace, now())
                && $day->workspace->officeOf($day->user)?->attendance_type === Office::MACHINE) {
                $day->update(['status' => 'completed', 'missing_checkout' => true, 'work_minutes' => 0, 'break_minutes' => 0, 'filed_at' => now()]);
                $closed++;
            }
        }

        return $closed;
    }
}
