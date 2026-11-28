<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\Channel;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Duration;
use App\Support\OfficeNetwork;
use App\Support\RichText;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceService
{
    public function __construct(
        private AttendanceCalculator $calculator,
        private ScheduleInspector $inspector,
        private MessageWriter $messages,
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

            $late = $ageSeconds !== null && $ageSeconds > self::LIVE_PUNCH_SECONDS;
            $now = $this->punchTime($late ? $ageSeconds : null);

            if ($late && $workspace->location_restricted && in_array($action, ['check_in', 'check_out'], true)) {
                // Check-in and checkout prove presence, and the office network can only be checked live.
                throw ValidationException::withMessages([
                    'network' => 'This office checks where you are when you punch, so a punch made offline cannot be saved. Punch again while you are connected at the office.',
                ]);
            }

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
                $presence = $this->requirePresence($workspace, $location, $clientIp, 'check in');
                // Copy: Carbon::timezone() mutates. $now is persisted below and must stay in app time.
                $today = $now->copy()->timezone($workspace->timezone)->toDateString();

                // Same account on a second device: reuse today's open shift instead of creating another.
                if ($day && in_array($day->status, ['open', 'on_break'], true) && $day->work_date->toDateString() === $today) {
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
                        'check_in_ip' => $presence['ip'] ?? $this->safeIp($clientIp),
                        'status' => 'open',
                        'outside_hours' => $context['outside_hours'],
                        'non_working_day' => $context['non_working_day'],
                        'holiday_name' => $context['holiday'],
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
                $day->update(['status' => 'on_break']);
                $this->event($day, 'break_in', $now, $clientId);

                return ['day' => $day->fresh('events'), 'message' => null];
            }

            if ($action === 'break_out') {
                if ($day->status !== 'on_break') {
                    throw ValidationException::withMessages(['action' => 'Start a break before ending one.']);
                }
                $day->update(['status' => 'open']);
                $this->event($day, 'break_out', $now, $clientId);

                return ['day' => $day->fresh('events'), 'message' => null];
            }

            if ($action !== 'check_out') {
                throw ValidationException::withMessages(['action' => 'Unknown attendance action.']);
            }

            $presence = $this->requirePresence($workspace, $location, $clientIp, 'check out');
            $this->event($day, 'check_out', $now, $clientId);
            $totals = $this->calculator->summarize($day->events()->get(), $now);
            $checkoutContext = $this->inspector->describe($workspace, $now);
            $day->update([
                'check_out_at' => $now,
                'check_out_latitude' => $presence['latitude'] ?? null,
                'check_out_longitude' => $presence['longitude'] ?? null,
                'check_out_ip' => $presence['ip'] ?? $this->safeIp($clientIp),
                'status' => 'completed',
                'work_minutes' => $totals['work_minutes'],
                'break_minutes' => $totals['break_minutes'],
                'outside_hours' => $day->outside_hours || $checkoutContext['outside_hours'],
            ]);

            $posted = $this->postTimesheet($workspace, $user, $day->fresh('events')->loadMissing('workspace'));

            return ['day' => $day->fresh('events'), 'message' => $posted];
        });
    }

    public function presentDay(AttendanceDay $day): array
    {
        $day->loadMissing('workspace');
        $workspace = $day->workspace;
        $standard = $workspace?->standardDayMinutes() ?? (int) config('smackchat.standard_day_minutes', 480);
        $totals = $this->totalsFor($day);
        $counted = $totals['work_minutes'];
        $break = $totals['break_minutes'];
        $portions = $this->calculator->portions($counted, $standard, $this->offDay($day));

        return [
            'id' => $day->id,
            'user_id' => $day->user_id,
            'user_name' => $day->relationLoaded('user') ? $day->user?->name : null,
            'user_email' => $day->relationLoaded('user') ? $day->user?->email : null,
            'work_date' => $day->work_date->toDateString(),
            'check_in_at' => optional($day->check_in_at)?->toIso8601String(),
            'check_out_at' => optional($day->check_out_at)?->toIso8601String(),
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
            'work_minutes' => $counted,
            'break_minutes' => $break,
            'counted_minutes' => $counted,
            'regular_minutes' => $portions['regular_minutes'],
            'overtime_minutes' => $portions['overtime_minutes'],
            'standard_day_minutes' => $standard,
            'work_label' => Duration::label($counted),
            'counted_label' => Duration::label($counted),
            'regular_label' => Duration::label($portions['regular_minutes']),
            'overtime_label' => Duration::label($portions['overtime_minutes']),
            'break_label' => Duration::label($break),
            'status' => $day->status,
            'outside_hours' => $day->outside_hours,
            'non_working_day' => $day->non_working_day,
            'holiday_name' => $day->holiday_name,
            'events' => $day->relationLoaded('events')
                ? $day->events->sortBy('happened_at')->map(fn (AttendanceEvent $event) => [
                    'type' => $event->type,
                    'happened_at' => $event->happened_at->toIso8601String(),
                ])->values()->all()
                : [],
        ];
    }

    /**
     * When restriction is on, require office GPS radius AND office network IP.
     * Either signal alone is too easy to fake from home.
     *
     * @return array{latitude?: float, longitude?: float, ip?: string}|null
     */
    private function requirePresence(Workspace $workspace, ?array $location, ?string $clientIp, string $verb): ?array
    {
        if (! $workspace->location_restricted) {
            $ip = $this->safeIp($clientIp);

            return $ip ? ['ip' => $ip] : null;
        }

        if ($workspace->location_latitude === null || $workspace->location_longitude === null) {
            throw ValidationException::withMessages([
                'location' => 'This workspace has presence check turned on, but no approved place is set yet.',
            ]);
        }

        $allowedIps = OfficeNetwork::normalize($workspace->location_allowed_ips);
        if ($allowedIps === []) {
            throw ValidationException::withMessages([
                'network' => 'This workspace has presence check turned on, but no office network IPs are set yet.',
            ]);
        }

        $latitude = $location['latitude'] ?? null;
        $longitude = $location['longitude'] ?? null;

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            throw ValidationException::withMessages([
                'location' => 'Share your location before you '.$verb.'.',
            ]);
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw ValidationException::withMessages(['location' => 'Those coordinates are not valid.']);
        }

        $radius = max(1, (int) ($workspace->location_radius_m ?? 250));
        $distance = $this->distanceInMeters(
            $latitude,
            $longitude,
            (float) $workspace->location_latitude,
            (float) $workspace->location_longitude,
        );

        if ($distance > $radius) {
            throw ValidationException::withMessages([
                'location' => 'You are about '.round($distance).'m away from the approved location. The limit is '.$radius.'m.',
            ]);
        }

        $ip = $this->safeIp($clientIp);
        if (! OfficeNetwork::allows($ip, $allowedIps)) {
            throw ValidationException::withMessages([
                'network' => 'Join the office network before you '.$verb.'. Your connection is not on an approved IP.',
            ]);
        }

        return [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'ip' => $ip,
        ];
    }

    private function safeIp(?string $ip): ?string
    {
        if (! is_string($ip) || $ip === '') {
            return null;
        }

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private function distanceInMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earth = 6371000;
        $latFrom = deg2rad($lat1);
        $latTo = deg2rad($lat2);
        $deltaLat = deg2rad($lat2 - $lat1);
        $deltaLon = deg2rad($lon2 - $lon1);
        $a = sin($deltaLat / 2) ** 2 + cos($latFrom) * cos($latTo) * sin($deltaLon / 2) ** 2;

        return 2 * $earth * asin(min(1, sqrt($a)));
    }

    /**
     * @return array{work_minutes: int, break_minutes: int}
     */
    private function totalsFor(AttendanceDay $day): array
    {
        $events = $day->relationLoaded('events') ? $day->events : $day->events()->get();

        if ($events->isEmpty()) {
            return [
                'work_minutes' => (int) ($day->work_minutes ?? 0),
                'break_minutes' => (int) ($day->break_minutes ?? 0),
            ];
        }

        $end = $day->check_out_at ?: now();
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
        return $day->non_working_day || filled($day->holiday_name);
    }

    private function postTimesheet(Workspace $workspace, User $user, AttendanceDay $day): ?array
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
        $standard = $workspace->standardDayMinutes();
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

        if ($day->holiday_name) {
            $lines[] = 'The office clock marks this as a holiday: '.$day->holiday_name.'.';
        } elseif ($day->non_working_day) {
            $lines[] = 'This shift landed on a day outside the working week.';
        } elseif ($day->outside_hours) {
            $lines[] = 'Some of this shift sat outside '.$workspace->clockLabel($workspace->work_start).'–'.$workspace->clockLabel($workspace->work_end).'.';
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
