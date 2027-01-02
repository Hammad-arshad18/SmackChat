<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceIdentity;
use App\Models\EmployeeRecord;
use App\Models\LeaveDay;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\LedgerFilter;
use App\Support\XlsxFile;
use App\Support\XlsxSheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The time card: one row for each person and date, laid out like the "Total Time Card" of BioTime,
 * which companies already know. The figures are SmackChat's own, the same as in its other export.
 */
class TimeCardWorkbook
{
    private const COLUMNS = ['Employee ID', 'First Name', 'Last Name', 'Department', 'Date', 'Weekday', 'Clock In', 'Clock Out', 'Total Time', 'Late', 'Absent', 'Remarks'];

    /** Where Clock In is. A day off is one cell from there to the end. */
    private const CLOCK_IN = 7;

    public function __construct(
        private ScheduleInspector $schedule,
        private LeaveCalendar $leave,
        private AttendanceTally $tally,
    ) {}

    /** @return list<string> the dates of the filter that have come: nobody has a time card for tomorrow */
    public function dates(Workspace $workspace, LedgerFilter $filter): array
    {
        $last = min($filter->to->toDateString(), now()->timezone($workspace->timezone)->toDateString());
        $dates = [];
        for ($cursor = $filter->from->copy()->startOfDay(); $cursor->toDateString() <= $last; $cursor->addDay()) {
            $dates[] = $cursor->toDateString();
        }

        return $dates;
    }

    /**
     * Whose time cards these are: who is in the workspace, and who left and has days or leave in these dates.
     * The ID and department are those of the attendance machine, else of the employee record.
     *
     * @param  bool  $withRecords  whether whoever asks may see employee numbers and departments
     * @return list<array{id: int, number: ?string, first: string, last: string, department: ?string, joined: ?string}> in the order of their IDs
     */
    public function people(Workspace $workspace, LedgerFilter $filter, bool $withRecords): array
    {
        $chosen = fn ($query) => $query->whereIn('user_id', $filter->people);
        $memberships = WorkspaceMember::query()->where('workspace_id', $workspace->id)->when($filter->people !== null, $chosen)->get(['user_id', 'created_at'])->keyBy('user_id');
        $ids = $memberships->keys()
            ->merge(AttendanceDay::query()
                ->where('workspace_id', $workspace->id)
                ->where('work_date', '>=', $filter->from->toDateString())
                ->where('work_date', '<', $filter->to->copy()->addDay()->toDateString())
                ->when($filter->people !== null, $chosen)
                ->distinct()->pluck('user_id'))
            ->merge($this->leave->between($workspace, $filter->from->toDateString(), $filter->to->toDateString(), $filter->people)->pluck('user_id'))
            ->unique();

        $records = $withRecords
            ? EmployeeRecord::query()->where('workspace_id', $workspace->id)->get(['user_id', 'employee_number', 'department'])->keyBy('user_id')
            : collect();
        // Someone who left is remembered on the machine. One who is matched now counts before that.
        $machine = AttendanceIdentity::query()->where('workspace_id', $workspace->id)->orderByDesc('id')->get(['id', 'user_id', 'former_user_id', 'code', 'department']);
        $machine = $machine->whereNotNull('former_user_id')->keyBy('former_user_id')->replace($machine->whereNotNull('user_id')->keyBy('user_id'));

        return User::query()->whereKey($ids)->get(['id', 'name'])
            ->map(function (User $user) use ($workspace, $memberships, $records, $machine) {
                $words = preg_split('/\s+/u', trim($user->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $last = count($words) > 1 ? array_pop($words) : '';

                return [
                    'id' => $user->id,
                    'number' => $machine->get($user->id)?->code ?: $records->get($user->id)?->employee_number,
                    'first' => implode(' ', $words),
                    'last' => $last,
                    'department' => $machine->get($user->id)?->department ?: $records->get($user->id)?->department,
                    'joined' => $memberships->get($user->id)?->created_at?->copy()->timezone($workspace->timezone)->toDateString(),
                ];
            })
            // People without an ID come last.
            ->sort(fn (array $a, array $b) => blank($a['number']) <=> blank($b['number'])
                ?: strnatcasecmp((string) $a['number'], (string) $b['number'])
                ?: strcasecmp($a['first'].' '.$a['last'], $b['first'].' '.$b['last']))
            ->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $people  from people()
     * @param  non-empty-list<string>  $dates  from dates()
     * @return string the file's bytes
     */
    public function render(Workspace $workspace, LedgerFilter $filter, array $people, array $dates): string
    {
        $ids = array_column($people, 'id');
        $to = $dates[count($dates) - 1];
        $leave = $this->leave->between($workspace, $dates[0], $to, $ids);
        $days = $this->tally->days($workspace, $dates[0], $to, $ids, $leave);
        $leave = $leave->groupBy('user_id');
        $calendar = $this->calendar($workspace, $dates);
        $working = array_filter($calendar, fn (array $date) => ! $date['off'] && $date['holiday'] === null);
        $today = now()->timezone($workspace->timezone)->toDateString();

        $period = $filter->wholeMonth() ? $filter->from->format('F Y') : $filter->from->format('j M Y').' to '.$filter->to->format('j M Y');
        $file = new XlsxFile('Total Time Card - '.$period);

        try {
            $sheet = $file->sheet('Total Time Card', [13, 26, 18, 28, 12, 12, 10, 10, 11, 9, 9, 28], 2);
            $sheet->merge($sheet->row(['Total Time Card - '.$period, ...array_fill(0, count(self::COLUMNS) - 1, null)], 'card_title', 24), 1, count(self::COLUMNS));
            $sheet->row(self::COLUMNS, 'card_head', 18);

            foreach ($people as $person) {
                $off = $leave->get($person['id'], collect());
                $theirs = $days[$person['id']] ?? [];
                $this->card($sheet, $workspace->timezone, $person, $calendar, $theirs, $off->keyBy(fn (LeaveDay $day) => $day->date->toDateString()),
                    $this->tally->absent($working, $today, $person['joined'], $theirs, $off));
            }

            $path = $file->save();
        } catch (\Throwable $error) {
            $file->discard();

            throw $error;
        }

        try {
            return (string) file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    /**
     * Every date of one person.
     *
     * @param  array<string, mixed>  $person
     * @param  array<string, array{weekday: string, off: bool, holiday: ?string}>  $calendar
     * @param  array<string, array<string, mixed>>  $days  theirs, from the tally
     * @param  Collection<string, LeaveDay>  $leave  theirs, by date
     * @param  array<string, float>  $absent
     */
    private function card(XlsxSheet $sheet, string $zone, array $person, array $calendar, array $days, Collection $leave, array $absent): void
    {
        foreach ($calendar as $date => $about) {
            $day = $days[$date] ?? null;
            $off = $leave->get($date)?->forAttendance();
            $who = [$person['number'], $person['first'], $person['last'], $person['department'], $date, $about['weekday']];
            $styles = ['card_center', 'card', 'card', 'card', 'card', $about['off'] ? 'card_red' : 'card'];

            if ($day === null && $off === null && $about['off'] && $about['holiday'] === null) {
                $row = $sheet->row([...$who, 'OFF', null, null, null, null, null], [...$styles, ...array_fill(0, 6, 'card_off')]);
                $sheet->merge($row, self::CLOCK_IN, count(self::COLUMNS));

                continue;
            }

            $sheet->row([
                ...$who,
                $this->clock($day['in'] ?? null, $zone),
                $this->clock($day['out'] ?? null, $zone),
                // Nobody knows how long a day is before its check-out.
                isset($day['out']) ? $day['worked'] / 1440 : null,
                ($day['late'] ?? 0) ?: null,
                $absent[$date] ?? null,
                collect([
                    $off ? $off['type'].($off['half'] ? ' (half day, '.$off['half'].')' : '') : null,
                    $about['holiday'],
                    $about['off'] && $day !== null ? 'Day off' : null,
                    ($day['missing_checkout'] ?? false) ? 'Missing check-out' : null,
                    ($day['needs_review'] ?? false) ? 'Needs review' : null,
                ])->filter()->implode('; '),
            ], [...$styles, 'card_clock', 'card_clock', 'card_clock', 'card_number', 'card_absent', 'card_red']);
        }
    }

    /**
     * @param  list<string>  $dates
     * @return array<string, array{weekday: string, off: bool, holiday: ?string}> what the company does on each date
     */
    private function calendar(Workspace $workspace, array $dates): array
    {
        $workspace->loadMissing('holidays');
        $week = array_map(intval(...), $workspace->work_days ?? []);
        $calendar = [];
        foreach ($dates as $date) {
            $day = Carbon::parse($date);
            $calendar[$date] = [
                'weekday' => $day->format('l'),
                'off' => ! in_array($day->dayOfWeekIso, $week, true),
                'holiday' => $this->schedule->holidayOn($workspace, $day)?->name,
            ];
        }

        return $calendar;
    }

    /** The time of day at the office, as the part of a day Excel counts in. */
    private function clock(?Carbon $at, string $zone): ?float
    {
        $local = $at?->copy()->timezone($zone);

        return $local ? ($local->hour * 60 + $local->minute) / 1440 : null;
    }
}
