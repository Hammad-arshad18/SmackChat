<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\Channel;
use App\Models\LeaveDay;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Duration;
use App\Support\RichText;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceService
{
    /** A day counts as short from this many missing minutes on. */
    private const SHORT_FROM = 15;

    public function __construct(
        private AttendanceCalculator $calculator,
        private ScheduleInspector $inspector,
        private MessageWriter $messages,
        private OfficePresence $presence,
        private LeaveCalendar $leave,
    ) {}

    public function today(Workspace $workspace, User $user): ?AttendanceDay
    {
        $open = $this->openDays($workspace, $user)->first();

        if ($open) {
            return $open->load('events');
        }

        $date = now()->timezone($workspace->timezone)->toDateString();

        return AttendanceDay::query()
            ->with('events')
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->whereDate('work_date', $date)
            ->first();
    }

    /** How far back a punch made offline may be dated. */
    public const LATE_PUNCH_HOURS = 12;

    /** A punch this many seconds old or less is live: it keeps server time and the usual checks. */
    public const LIVE_PUNCH_SECONDS = 120;

    /**
     * @param  int|null  $ageSeconds  How long ago the phone recorded the punch, by the phone's
     *                                own clock (so a phone clock that is off cancels out). A
     *                                punch older than LIVE_PUNCH_SECONDS is "late" and dated by it.
     * @param  string|null  $clientId  The phone's outbox id; a resend returns the day as it is.
     */
    public function punch(
        Workspace $workspace,
        User $user,
        string $action,
        ?array $location = null,
        ?string $clientIp = null,
        ?int $ageSeconds = null,
        ?string $clientId = null,
    ): array {
        return DB::transaction(function () use ($workspace, $user, $action, $location, $clientIp, $ageSeconds, $clientId) {
            // A resend of a punch that was saved (its reply was lost) is answered before
            // anything else is checked: by now it may be too old to be accepted again.
            if ($clientId !== null && ($replayed = $this->punchedBefore($workspace, $user, $clientId))) {
                return ['day' => $replayed, 'message' => null, 'replayed' => true];
            }

            $type = $workspace->officeOf($user)?->attendance_type ?? Office::APP;
            if ($type === Office::MACHINE) {
                throw ValidationException::withMessages([
                    'action' => 'Your office uses the attendance machine. Punch there instead.',
                ]);
            }

            $late = $ageSeconds !== null && $ageSeconds > self::LIVE_PUNCH_SECONDS;

            if ($late && $workspace->location_restricted) {
                // Every punch proves presence, breaks included, and that can only be checked live.
                // Refused here as well as in the app: older versions still queue breaks.
                throw ValidationException::withMessages([
                    'network' => 'This office checks where you are when you punch, so a punch made offline cannot be saved. Punch again while you are connected at the office.',
                ]);
            }

            $now = $this->punchTime($late ? $ageSeconds : null);
            $day = $this->claimDay($workspace, $user, $now);

            if ($late && $day && $action !== 'check_in') {
                $last = $day->events->max('happened_at');
                if ($last && $now->lt($last)) {
                    throw ValidationException::withMessages([
                        'age_seconds' => 'That punch is older than your last one, so it was not recorded.',
                    ]);
                }
            }

            if ($action === 'check_in') {
                $presence = $this->presence->check($workspace, $location, $clientIp, 'check in');
                // Copy: Carbon::timezone() mutates. $now is persisted below and must stay in app time.
                $today = $now->copy()->timezone($workspace->timezone)->toDateString();

                // Same account on a second device: reuse today's open shift instead of creating another.
                if ($day && in_array($day->status, ['open', 'on_break'], true) && $day->work_date->toDateString() === $today) {
                    return ['day' => $day->load('events'), 'message' => null];
                }

                // With a machine in use, a check-out in the middle of the day is only a way out.
                if ($day && $day->status === 'completed' && $day->work_date->toDateString() === $today && $type === Office::BOTH && $day->isProvisional()) {
                    $day->update(['status' => 'open', 'check_out_at' => null]);
                    $this->event($day, 'check_in', $now, $clientId);

                    return ['day' => $day->load('events'), 'message' => null];
                }

                if ($day && $day->status === 'completed' && $day->work_date->toDateString() === $today) {
                    throw ValidationException::withMessages([
                        'action' => 'You already finished today\'s shift.',
                    ]);
                }

                if ($day && in_array($day->status, ['open', 'on_break'], true)) {
                    throw ValidationException::withMessages([
                        'action' => 'Check out of the open shift before starting another.',
                    ]);
                }

                $context = $this->inspector->describe($workspace, $now);

                try {
                    $day = AttendanceDay::query()->create([
                        'workspace_id' => $workspace->id,
                        'user_id' => $user->id,
                        'work_date' => $context['date'],
                        'check_in_at' => $now,
                        'check_in_latitude' => $presence['latitude'] ?? null,
                        'check_in_longitude' => $presence['longitude'] ?? null,
                        'check_in_ip' => $presence['ip'] ?? null,
                        'status' => 'open',
                        'outside_hours' => $context['outside_hours'],
                        'non_working_day' => $context['non_working_day'],
                        'holiday_name' => $context['holiday'],
                        // Settled after the cutoff, together with the machine's punches.
                        'source' => $type === Office::BOTH ? 'both' : 'app',
                    ]);
                } catch (QueryException $exception) {
                    if (! $this->isUniqueConstraint($exception)) {
                        throw $exception;
                    }

                    // Lost a create race with another device; attach to the row that won.
                    $day = $this->claimDay($workspace, $user, $now);
                    if ($day && in_array($day->status, ['open', 'on_break'], true)) {
                        return ['day' => $day->load('events'), 'message' => null];
                    }

                    throw ValidationException::withMessages([
                        'action' => 'You are already checked in.',
                    ]);
                }

                $this->event($day, 'check_in', $now, $clientId);

                return ['day' => $day->load('events'), 'message' => null];
            }

            if (! $day || $day->status === 'completed') {
                throw ValidationException::withMessages([
                    'action' => 'Check in before you record a break or checkout.',
                ]);
            }

            if ($action === 'break_in') {
                if ($day->status !== 'open') {
                    throw ValidationException::withMessages(['action' => 'You are already on a break.']);
                }
                $this->presence->check($workspace, $location, $clientIp, 'start a break');
                $day->update(['status' => 'on_break']);
                $this->event($day, 'break_in', $now, $clientId);

                return ['day' => $day->fresh('events'), 'message' => null];
            }

            if ($action === 'break_out') {
                if ($day->status !== 'on_break') {
                    throw ValidationException::withMessages(['action' => 'Start a break before ending one.']);
                }
                $this->presence->check($workspace, $location, $clientIp, 'end your break');
                $day->update(['status' => 'open']);
                $this->event($day, 'break_out', $now, $clientId);

                return ['day' => $day->fresh('events'), 'message' => null];
            }

            if ($action !== 'check_out') {
                throw ValidationException::withMessages(['action' => 'Unknown attendance action.']);
            }

            $presence = $this->presence->check($workspace, $location, $clientIp, 'check out');
            $this->event($day, 'check_out', $now, $clientId);
            $totals = $this->calculator->summarize($day->events()->get(), $now);
            $checkoutContext = $this->inspector->describe($workspace, $now);
            $day->update([
                'check_out_at' => $now,
                'check_out_latitude' => $presence['latitude'] ?? null,
                'check_out_longitude' => $presence['longitude'] ?? null,
                'check_out_ip' => $presence['ip'] ?? null,
                'status' => 'completed',
                'work_minutes' => $totals['work_minutes'],
                'break_minutes' => $totals['break_minutes'],
                'outside_hours' => $day->outside_hours || $checkoutContext['outside_hours'],
            ]);

            $posted = $day->isProvisional()
                ? null
                : $this->postTimesheet($workspace, $user, $day->fresh('events')->loadMissing('workspace'));

            return ['day' => $day->fresh('events'), 'message' => $posted];
        });
    }

    /**
     * A manager's times for a day. The events they replace are kept, marked as superseded.
     * Recorded breaks inside the new times still count.
     */
    public function correct(AttendanceDay $day, User $by, Carbon $in, Carbon $out): AttendanceDay
    {
        $workspace = $day->workspace;
        $date = $day->work_date->toDateString();
        $in = $in->setTimezone(config('app.timezone'));
        $out = $out->setTimezone(config('app.timezone'));

        // A shift may start just after midnight and still belong to the evening before.
        $local = $in->copy()->timezone($workspace->timezone);
        $evening = $local->copy()->subMinutes((int) config('smackchat.attendance_cutoff_minutes'));
        if ($local->toDateString() !== $date && $evening->toDateString() !== $date) {
            throw ValidationException::withMessages(['check_in_at' => 'The check-in has to be on '.$day->work_date->format('j F Y').'.']);
        }
        if ($out->gt(now())) {
            throw ValidationException::withMessages(['check_out_at' => 'The check-out is in the future.']);
        }
        if ($in->diffInHours($out, true) > 24) {
            throw ValidationException::withMessages(['check_out_at' => 'A shift cannot be longer than 24 hours.']);
        }

        return DB::transaction(function () use ($day, $by, $in, $out, $workspace) {
            $wasMissing = $day->missing_checkout;
            $breaks = [];
            $started = null;
            foreach ($day->events()->orderBy('happened_at')->get() as $event) {
                if ($event->type === 'break_in') {
                    $started = $event->happened_at;
                } elseif ($event->type === 'break_out' && $started) {
                    if ($started->gte($in) && $event->happened_at->lte($out)) {
                        $breaks[] = [$started, $event->happened_at];
                    }
                    $started = null;
                }
            }

            $day->allEvents()->update(['superseded' => true]);
            $add = fn (string $type, Carbon $at) => $day->allEvents()->create(['type' => $type, 'happened_at' => $at, 'source' => 'correction']);
            $add('check_in', $in);
            foreach ($breaks as [$from, $to]) {
                $add('break_in', $from);
                $add('break_out', $to);
            }
            $add('check_out', $out);

            $first = $this->inspector->describe($workspace, $in);
            $day->update([
                'check_in_at' => $in,
                'check_out_at' => $out,
                'status' => 'completed',
                ...$this->calculator->summarize($day->events()->get(), $out),
                'outside_hours' => $first['outside_hours'] || $this->inspector->describe($workspace, $out)['outside_hours'],
                'missing_checkout' => false,
                'needs_review' => false,
                'corrected_at' => now(),
                'corrected_by' => $by->id,
                'filed_at' => $day->filed_at ?? now(),
            ]);
            $day = $day->fresh(['events', 'workspace', 'user']);

            // A day without a check-out was never posted, because it had no hours to report.
            if ($wasMissing) {
                $this->postTimesheet($workspace, $day->user, $day);
            }

            return $day;
        });
    }

    /**
     * The office hours of these dates changed. Hours, overtime and lateness are worked out when they are
     * asked for, but whether a shift was outside the hours is kept on the day.
     */
    public function hoursChanged(Workspace $workspace, string $from, string $until): void
    {
        $outside = fn (?Carbon $at) => $at !== null && $this->inspector->describe($workspace, $at)['outside_hours'];

        AttendanceDay::query()->where('workspace_id', $workspace->id)
            ->where('work_date', '>=', $from)->where('work_date', '<=', $until.' 23:59:59')
            ->where('non_working_day', false)->whereNull('holiday_name')
            ->chunkById(500, fn (Collection $days) => $days->each(function (AttendanceDay $day) use ($workspace, $outside) {
                $day->setRelation('workspace', $workspace);
                $day->update(['outside_hours' => $outside($day->check_in_at) || $outside($day->check_out_at)]);
            }));
    }

    /**
     * Many days of one workspace, with the leave looked up once.
     *
     * @param  Collection<int, AttendanceDay>  $days
     * @return Collection<int, array<string, mixed>>
     */
    public function presentDays(Workspace $workspace, Collection $days): Collection
    {
        if ($days->isNotEmpty()) {
            $dates = $days->map(fn (AttendanceDay $day) => $day->work_date->toDateString());
            $this->fillLeave($days, $this->leave->between($workspace, $dates->min(), $dates->max()));
        }

        return $days->map(fn (AttendanceDay $day) => $this->presentDay($day))->values();
    }

    /**
     * A month of days as a list shows them. Where each punch came from and its timeline are in
     * presentDay(): over a whole team they were most of the answer, and no list reads them.
     *
     * @param  Collection<int, AttendanceDay>  $days
     * @param  Collection<int, LeaveDay>  $leave  the approved leave of those people in that month
     * @return Collection<int, array<string, mixed>>
     */
    public function listDays(Collection $days, Collection $leave): Collection
    {
        $this->fillLeave($days, $leave);

        return $days->map(fn (AttendanceDay $day) => $this->summary($day))->values();
    }

    /**
     * Only the minutes of each day, for adding many of them up.
     *
     * @param  Collection<int, AttendanceDay>  $days
     * @param  Collection<int, LeaveDay>  $leave  the approved leave of those people on those dates
     * @return Collection<int, array{day: AttendanceDay, worked: int, breaks: int, overtime: int, short: int, full_workday: bool}>
     */
    public function figures(Collection $days, Collection $leave): Collection
    {
        $this->fillLeave($days, $leave);

        return $days->map(function (AttendanceDay $day) {
            $totals = $this->totalsFor($day);
            $off = $this->offDay($day);

            return [
                'day' => $day,
                'worked' => $totals['work_minutes'],
                'breaks' => $totals['break_minutes'],
                'overtime' => $this->calculator->portions($totals['work_minutes'], $this->standardMinutes($day, $totals['break_minutes']), $off)['overtime_minutes'],
                'short' => $this->shortMinutes($day, $totals['work_minutes'], $totals['break_minutes']),
                // What an average day is made of: finished, and on a day they had to work in full.
                'full_workday' => $day->status === 'completed' && $totals['work_minutes'] > 0 && ! $off && ! $this->leaveOn($day),
            ];
        })->values();
    }

    public function presentDay(AttendanceDay $day): array
    {
        $summary = $this->summary($day);

        return [
            ...$summary,
            'check_in_latitude' => $day->check_in_latitude,
            'check_in_longitude' => $day->check_in_longitude,
            'check_out_latitude' => $day->check_out_latitude,
            'check_out_longitude' => $day->check_out_longitude,
            'check_in_ip' => $day->check_in_ip,
            'check_out_ip' => $day->check_out_ip,
            'location_verified' => $day->check_in_latitude !== null && $day->check_in_longitude !== null,
            'network_verified' => $day->check_in_ip !== null,
            'presence_verified' => $day->check_in_latitude !== null
                && $day->check_in_longitude !== null
                && $day->check_in_ip !== null,
            'standard_day_minutes' => $this->standardMinutes($day, $summary['break_minutes']),
            'office_id' => $day->office_id,
            'version' => $day->updated_at?->getTimestampMs(),
            'events' => $day->relationLoaded('events')
                ? $day->events->sortBy('happened_at')->map(fn (AttendanceEvent $event) => [
                    'type' => $event->type,
                    'happened_at' => $event->happened_at->toIso8601String(),
                ])->values()->all()
                : [],
        ];
    }

    /** @return array<string, mixed> */
    private function summary(AttendanceDay $day): array
    {
        $day->loadMissing('workspace');
        $totals = $this->totalsFor($day);
        $counted = $totals['work_minutes'];
        $break = $totals['break_minutes'];
        $portions = $this->calculator->portions($counted, $this->standardMinutes($day, $break), $this->offDay($day));

        return [
            'id' => $day->id,
            'user_id' => $day->user_id,
            'user_name' => $day->relationLoaded('user') ? $day->user?->name : null,
            'user_email' => $day->relationLoaded('user') ? $day->user?->email : null,
            'work_date' => $day->work_date->toDateString(),
            'check_in_at' => optional($day->check_in_at)?->toIso8601String(),
            'check_out_at' => optional($day->check_out_at)?->toIso8601String(),
            'work_minutes' => $counted,
            'break_minutes' => $break,
            'counted_minutes' => $counted,
            'regular_minutes' => $portions['regular_minutes'],
            'overtime_minutes' => $portions['overtime_minutes'],
            'short_minutes' => $this->shortMinutes($day, $counted, $break),
            'work_label' => Duration::label($counted),
            'counted_label' => Duration::label($counted),
            'regular_label' => Duration::label($portions['regular_minutes']),
            'overtime_label' => Duration::label($portions['overtime_minutes']),
            'break_label' => Duration::label($break),
            'status' => $day->status,
            'outside_hours' => $day->outside_hours,
            'non_working_day' => $day->non_working_day,
            'holiday_name' => $day->holiday_name,
            'leave' => $this->leaveOn($day)?->forAttendance(),
            'source' => $day->source ?? 'app',
            // A machine day before its cutoff: "completed" only means they are out right now.
            'provisional' => $day->isProvisional(),
            // The hours are as of the machine's last report: show them still, with no running clock.
            'hours_pending' => $day->hoursPending(),
            'missing_checkout' => (bool) $day->missing_checkout,
            'needs_review' => (bool) $day->needs_review,
            'corrected' => $day->corrected_at !== null,
        ];
    }

    /**
     * @param  Collection<int, AttendanceDay>  $days
     * @param  Collection<int, LeaveDay>  $leave
     */
    private function fillLeave(Collection $days, Collection $leave): void
    {
        $byDay = $leave->keyBy(fn (LeaveDay $off) => LeaveCalendar::key($off->user_id, $off->date));
        $days->each(fn (AttendanceDay $day) => $day->setRelation('leave', $byDay->get(LeaveCalendar::key($day->user_id, $day->work_date))));
    }

    /**
     * @return array{work_minutes: int, break_minutes: int}
     */
    private function totalsFor(AttendanceDay $day): array
    {
        // Nobody knows when they left, so the hours stay at zero instead of running on.
        if ($day->missing_checkout) {
            return ['work_minutes' => 0, 'break_minutes' => 0];
        }

        $events = $day->relationLoaded('events') ? $day->events : $day->events()->get();

        if ($events->isEmpty()) {
            return [
                'work_minutes' => (int) ($day->work_minutes ?? 0),
                'break_minutes' => (int) ($day->break_minutes ?? 0),
            ];
        }

        $end = $day->check_out_at ?: $day->countedUntil();
        $totals = $this->calculator->summarize($events, $end);

        if (
            $day->status === 'completed'
            && (
                (int) ($day->work_minutes ?? 0) !== $totals['work_minutes']
                || (int) ($day->break_minutes ?? 0) !== $totals['break_minutes']
            )
        ) {
            $day->forceFill([
                'work_minutes' => $totals['work_minutes'],
                'break_minutes' => $totals['break_minutes'],
            ])->saveQuietly();
        }

        return $totals;
    }

    private function event(AttendanceDay $day, string $type, Carbon $at, ?string $clientId = null): void
    {
        $day->events()->create([
            'type' => $type,
            'happened_at' => $at,
            'client_id' => $clientId,
        ]);
    }

    /** Server time for a live punch; for a late one, that many seconds ago (at most LATE_PUNCH_HOURS). */
    private function punchTime(?int $ageSeconds): Carbon
    {
        if ($ageSeconds === null) {
            return now();
        }

        if ($ageSeconds > self::LATE_PUNCH_HOURS * 3600) {
            throw ValidationException::withMessages([
                'age_seconds' => 'That punch is more than '.self::LATE_PUNCH_HOURS.' hours old, so it was not recorded. Ask an admin to correct the day.',
            ]);
        }

        return now()->subSeconds($ageSeconds);
    }

    /** The day as it is now, when this person already sent a punch with that outbox id. */
    private function punchedBefore(Workspace $workspace, User $user, string $clientId): ?AttendanceDay
    {
        $event = AttendanceEvent::query()
            ->where('client_id', $clientId)
            ->whereHas('day', fn ($query) => $query->where('workspace_id', $workspace->id)->where('user_id', $user->id))
            ->first();

        return $event ? AttendanceDay::query()->with('events')->find($event->attendance_day_id) : null;
    }

    /**
     * Lock open shifts for this person, keep the newest, and close any duplicates.
     * Stops a race (or bad data) from leaving the same user "live" twice.
     */
    private function claimDay(Workspace $workspace, User $user, ?Carbon $at = null): ?AttendanceDay
    {
        $opens = $this->openDays($workspace, $user)->lockForUpdate()->get();
        $keep = $opens->shift();

        foreach ($opens as $stale) {
            $this->abandonStaleOpen($stale);
        }

        if ($keep) {
            return $keep->load('events');
        }

        $date = ($at ?? now())->copy()->timezone($workspace->timezone)->toDateString();

        return AttendanceDay::query()
            ->with('events')
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->whereDate('work_date', $date)
            ->lockForUpdate()
            ->first();
    }

    private function openDays(Workspace $workspace, User $user)
    {
        return AttendanceDay::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->whereIn('status', ['open', 'on_break'])
            ->orderByDesc('work_date')
            ->orderByDesc('id');
    }

    private function abandonStaleOpen(AttendanceDay $day): void
    {
        $day->loadMissing('workspace');
        $timezone = $day->workspace?->timezone ?? (string) config('app.timezone');
        // End of that work day in the office clock, then back to app time for storage.
        $end = Carbon::parse($day->work_date->toDateString().' 23:59:59', $timezone)
            ->setTimezone(config('app.timezone'));

        if ($end->greaterThan(now())) {
            $end = now();
        }

        $events = $day->events()->get();
        if (! $events->contains(fn (AttendanceEvent $event) => $event->type === 'check_out')) {
            $this->event($day, 'check_out', $end);
            $events = $day->events()->get();
        }

        $totals = $this->calculator->summarize($events, $end);
        $day->update([
            'check_out_at' => $end,
            'status' => 'completed',
            'work_minutes' => $totals['work_minutes'],
            'break_minutes' => $totals['break_minutes'],
        ]);
    }

    private function isUniqueConstraint(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? '';
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        // SQLSTATE 23000 + MySQL 1062, or SQLite "UNIQUE constraint failed".
        return $sqlState === '23000' || $driverCode === 1062 || str_contains($exception->getMessage(), 'UNIQUE constraint failed');
    }

    private function offDay(AttendanceDay $day): bool
    {
        return $day->non_working_day || filled($day->holiday_name) || $this->leaveOn($day)?->units === LeaveDay::FULL;
    }

    /**
     * How far a day that is over stayed under a full one. Zero on a day off or a holiday, while the hours can
     * still change, without a check-out, and when only minutes are missing: nobody leaves on the second.
     */
    private function shortMinutes(AttendanceDay $day, int $worked, int $breakMinutes): int
    {
        if ($day->status !== 'completed' || $day->missing_checkout || $day->isProvisional() || $this->offDay($day)) {
            return 0;
        }
        $short = $this->standardMinutes($day, $breakMinutes) - $worked;

        return $short >= self::SHORT_FROM ? $short : 0;
    }

    /** Looked up, not kept on the day: leave can be approved or cancelled long after it. */
    private function leaveOn(AttendanceDay $day): ?LeaveDay
    {
        if (! $day->relationLoaded('leave')) {
            $date = $day->work_date->toDateString();
            $day->setRelation('leave', $day->workspace ? $this->leave->between($day->workspace, $date, $date, $day->user_id)->first() : null);
        }

        return $day->getRelation('leave');
    }

    /**
     * A standard day for this person: half of it when they are off for the other half.
     *
     * @param  int  $breakMinutes  the break recorded on that day
     */
    private function standardMinutes(AttendanceDay $day, int $breakMinutes): int
    {
        $standard = match (true) {
            $day->workspace === null => (int) config('smackchat.standard_day_minutes', 480),
            $day->fromMachine() => $day->workspace->machineDayMinutes($breakMinutes, $day->work_date->toDateString()),
            default => $day->workspace->standardDayMinutes($day->work_date->toDateString()),
        };

        return $this->leaveOn($day)?->units === LeaveDay::HALF ? LeaveDay::minutesLeft($standard, LeaveDay::HALF) : $standard;
    }

    public function postTimesheet(Workspace $workspace, User $user, AttendanceDay $day): ?array
    {
        $channel = Channel::query()
            ->where('workspace_id', $workspace->id)
            ->where('type', Channel::ATTENDANCE)
            ->first();

        if (! $channel) {
            return null;
        }

        $localIn = $day->check_in_at->copy()->timezone($workspace->timezone);
        $localOut = $day->check_out_at->copy()->timezone($workspace->timezone);
        $day->setRelation('workspace', $workspace);
        $standard = $this->standardMinutes($day, (int) $day->break_minutes);
        $leave = $this->leaveOn($day);
        $lines = [
            $user->name.' checked out on '.$day->work_date->format('D j M').'.',
            'In '.$localIn->format('g:i A').' · out '.$localOut->format('g:i A').'.',
            'Worked '.Duration::label($day->work_minutes).' with '.Duration::label($day->break_minutes).' of breaks.',
        ];

        $offDay = $this->offDay($day);
        $overtime = $this->calculator->portions((int) $day->work_minutes, $standard, $offDay)['overtime_minutes'];
        if ($overtime > 0) {
            if ($offDay) {
                $lines[] = Duration::label($overtime).' of that is overtime on an off day. Breaks are not counted.';
            } else {
                $lines[] = Duration::label($overtime).' of that is overtime, past a '.Duration::label($standard).' day. Breaks are not counted.';
            }
        }

        if ($leave) {
            $lines[] = $leave->units === LeaveDay::FULL ? 'They were on approved leave that day.' : 'They were on approved leave for the other half of the day.';
        } elseif ($day->holiday_name) {
            $lines[] = 'The office clock marks this as a holiday: '.$day->holiday_name.'.';
        } elseif ($day->non_working_day) {
            $lines[] = 'This shift landed on a day outside the working week.';
        } elseif ($day->outside_hours) {
            $lines[] = 'Some of this shift sat outside '.$workspace->hoursLabel($day->work_date->toDateString()).'.';
        }

        $result = $this->messages->post(
            $channel,
            $user,
            RichText::paragraph(implode(' ', $lines)),
            null,
            'attendance',
            true
        );

        return $result['message'];
    }
}
