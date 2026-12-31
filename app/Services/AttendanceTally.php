<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\LeaveDay;
use App\Models\Workspace;
use App\Support\LedgerFilter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What an attendance day means for the person: late, early, absent, overtime. The attendance
 * export and payroll both ask here, so the two never disagree about the same day.
 */
class AttendanceTally
{
    private const CHUNK = 500;

    public function __construct(
        private ScheduleInspector $schedule,
        private AttendanceService $attendance,
        private AttendanceLedger $ledger,
    ) {}

    /**
     * How late someone came and how early they left, in minutes, or null where the question does not arise.
     *
     * @param  bool  $notExpected  a day off, or a day with leave
     * @param  bool  $settled  the check-out can no longer change
     * @return array{0: ?int, 1: ?int}
     */
    public function punctuality(Workspace $workspace, AttendanceDay $day, bool $notExpected, bool $settled): array
    {
        $date = $day->work_date->toDateString();
        if ($notExpected || $day->check_in_at === null || $workspace->windowMinutes($date) <= 0) {
            return [null, null];
        }
        $hours = $workspace->hoursOn($date);
        $start = Carbon::parse($date.' '.$this->schedule->clock($hours['work_start']), $workspace->timezone);
        $end = Carbon::parse($date.' '.$this->schedule->clock($hours['work_end']), $workspace->timezone);

        return [
            max(0, intdiv($day->check_in_at->getTimestamp() - $start->getTimestamp(), 60)),
            $settled && $day->check_out_at ? max(0, intdiv($end->getTimestamp() - $day->check_out_at->getTimestamp(), 60)) : null,
        ];
    }

    /** Until then the day's hours can still change, so they are not held against anyone. */
    public function settled(AttendanceDay $day): bool
    {
        return $day->status === 'completed' && ! $day->missing_checkout && ! $day->isProvisional();
    }

    /**
     * Working days someone neither came in nor was on leave: the date, and how much of it (1 or 0.5).
     * Never today or later.
     *
     * @param  array<string, mixed>  $working  office days, as keys
     * @param  string|null  $joined  the day they came to the workspace; null for someone who left, whom nobody can judge
     * @param  array<string, mixed>  $attended  the dates with an attendance day, as keys
     * @param  Collection<int, LeaveDay>  $leave  theirs
     * @return array<string, float>
     */
    public function absent(array $working, string $today, ?string $joined, array $attended, Collection $leave): array
    {
        if ($joined === null) {
            return [];
        }
        // Days brought in from the attendance machine can be older than the account.
        $since = min([$joined, ...array_keys($attended)]);
        $units = $leave->mapWithKeys(fn (LeaveDay $day) => [$day->date->toDateString() => $day->units]);
        $absent = [];

        foreach (array_keys($working) as $date) {
            if ($date < $since || $date >= $today || isset($attended[$date]) || ($units[$date] ?? 0) >= LeaveDay::FULL) {
                continue;
            }
            $absent[$date] = 1 - ($units[$date] ?? 0) / LeaveDay::FULL;
        }

        return $absent;
    }

    /**
     * Every attendance day of these people, as payroll and the time card need it.
     *
     * @param  list<int>  $people
     * @param  Collection<int, LeaveDay>  $leave  the approved leave of those people on those dates
     * @return array<int, array<string, array<string, mixed>>> by user id and date
     */
    public function days(Workspace $workspace, string $from, string $to, array $people, Collection $leave): array
    {
        $found = [];

        $this->ledger->days($workspace, new LedgerFilter(Carbon::parse($from), Carbon::parse($to), $people))
            ->chunkById(self::CHUNK, function (Collection $days) use ($workspace, $leave, &$found) {
                foreach ($this->attendance->figures($days, $leave) as $figures) {
                    /** @var AttendanceDay $day */
                    $day = $figures['day'];
                    $date = $day->work_date->toDateString();
                    $off = $day->getRelation('leave');
                    $free = $day->non_working_day || filled($day->holiday_name) || $off?->units === LeaveDay::FULL;
                    [$late, $early] = $this->punctuality($workspace, $day, $free || $off !== null, $this->settled($day));

                    $found[$day->user_id][$date] = [
                        'in' => $day->check_in_at,
                        'out' => $day->check_out_at,
                        'worked' => $figures['worked'],
                        'overtime' => $figures['overtime'],
                        'kind' => match (true) {
                            filled($day->holiday_name) => 'holiday',
                            $free => 'off',
                            default => 'work',
                        },
                        // Nobody works through half a day without noticing: a short one had no break to miss.
                        'missing_break' => $day->fromMachine() && $workspace->windowMinutes($date) < $figures['worked'] * 2
                            ? max(0, $workspace->hoursOn($date)['break_allowance_minutes'] - $figures['breaks'])
                            : 0,
                        'late' => (int) $late,
                        'early' => (int) $early,
                        'missing_checkout' => (bool) $day->missing_checkout,
                        'needs_review' => (bool) $day->needs_review,
                        'open' => ! $day->missing_checkout && ! $this->settled($day),
                    ];
                }
            });

        return $found;
    }
}
