<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\EmployeeRecord;
use App\Models\LeaveDay;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\LedgerFilter;
use App\Support\XlsxFile;
use App\Support\XlsxSheet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * SmackChat's own attendance export: the days as SmackChat worked them out, what they add up to
 * for each person, a calendar, every punch that counted, leave and absences.
 *
 * The first columns of the Attendance and Summary sheets stay where they are: companies have
 * payroll sheets that read them. New columns go after them.
 */
class AttendanceWorkbook
{
    /** Days read at a time, so a long period is never in memory at once. */
    private const CHUNK = 500;

    /** A calendar of more days than this is too wide to read. */
    private const WIDEST_CALENDAR = 62;

    private const EVENTS = ['check_in' => 'Check in', 'break_in' => 'Break started', 'break_out' => 'Break ended', 'check_out' => 'Check out'];

    private const SOURCES = ['machine' => 'Attendance machine', 'correction' => 'Corrected by a manager'];

    private const WEEKDAYS = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public function __construct(
        private ScheduleInspector $schedule,
        private AttendanceService $attendance,
        private LeaveCalendar $leave,
    ) {}

    /**
     * @param  Builder<AttendanceDay>  $days  the days of the filter, from AttendanceLedger
     * @param  bool  $withRecords  whether whoever asks may see employee numbers and departments
     * @return string the file's bytes
     */
    public function render(Workspace $workspace, LedgerFilter $filter, Builder $days, User $by, bool $withRecords): string
    {
        $workspace->loadMissing('holidays');
        // Expected hours, leave and absences mean nothing next to only the days of one status.
        $whole = ! $filter->status;
        $dates = $this->dates($filter);
        $working = array_flip($this->schedule->workingDates($workspace, $filter->from, $filter->to));
        $holidays = $this->holidays($workspace, $dates);
        $leave = $whole
            ? $this->leave->between($workspace, $filter->from->toDateString(), $filter->to->toDateString(), $filter->people)
            : collect();
        $records = $withRecords
            ? EmployeeRecord::query()->where('workspace_id', $workspace->id)->get(['user_id', 'employee_number', 'department'])->keyBy('user_id')
            : null;

        $file = new XlsxFile('Attendance '.$this->period($filter));

        try {
            // Made in the order they are shown. The first ones are filled last, once the days are read.
            $summary = $whole ? $file->sheet('Summary', [28, 32, 16, 14, 13, 16, 18, 13, 12, 13, 12, 12, 12, 14, 14, 14, 13, 14, 24, 20, 16, 20], 0, 1) : null;
            $ledger = $file->sheet('Attendance', [24, 28, 12, 12, 17, 17, 10, 10, 10, 10, 13, 34, 18, 22, 11, 11, 10, 11, 9, 14, 22, 26, 20, 17, 22, 14, 20], 1, 1);
            $calendar = $whole && count($dates) <= self::WIDEST_CALENDAR
                ? $file->sheet('Calendar', [26, ...array_fill(0, count($dates), 6), 11, 9, 9, 9], 1, 1)
                : null;
            $timeline = $file->sheet('Timeline', [24, 28, 12, 20, 16, 24, 18], 1, 1);
            $leaveSheet = $whole ? $file->sheet('Leave', [24, 28, 12, 12, 24, 20, 12], 1, 1) : null;
            $absences = $whole ? $file->sheet('Absences', [24, 28, 12, 12, 14], 1, 1) : null;
            $guide = $file->sheet('Guide', [26, 110]);

            $read = $this->days($workspace, $days, $ledger, $timeline, $records);

            if ($whole) {
                $people = $this->people($workspace, $filter, $read['people'], $leave, $records);
                $today = now()->timezone($workspace->timezone)->toDateString();
                foreach ($people as $id => $person) {
                    $people[$id]['absent'] = $this->absent($working, $today, $person, $read['cells'][$id] ?? [], $person['leave']);
                }

                $this->summary($summary, $workspace, $filter, array_keys($working), $people, $records !== null);
                if ($calendar) {
                    $this->calendar($calendar, $dates, $working, $holidays, $people, $read['cells']);
                }
                $this->leaveTaken($leaveSheet, $people, $leave);
                $this->absences($absences, $people);
            }
            $this->guide($guide, $workspace, $filter, $by, $holidays, $whole, $calendar !== null);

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
     * The Attendance and Timeline sheets, and what each person's days add up to.
     *
     * @param  Collection<int, EmployeeRecord>|null  $records
     * @return array{people: array<int, array<string, mixed>>, cells: array<int, array<string, array{0: string, 1: int}>>}
     */
    private function days(Workspace $workspace, Builder $days, XlsxSheet $ledger, XlsxSheet $timeline, ?Collection $records): array
    {
        $ledger->row([
            'Employee', 'Email', 'Date', 'Weekday', 'Check in', 'Check out', 'Worked', 'Regular', 'Overtime', 'Breaks', 'Status', 'Notes', 'Office', 'Source',
            'Expected (hours)', 'Difference (hours)', 'Late by (minutes)', 'Left early by (minutes)', 'Breaks taken', 'Day', 'Leave', 'Needs attention',
            'Corrected by', 'Corrected on', 'Job title', ...($records ? ['Employee no.', 'Department'] : []),
        ], 'head', 32);
        $ledgerStyles = [6 => 'hours', 'hours', 'hours', 'hours', 14 => 'hours', 'signed', 'whole', 'whole', 'whole', 21 => 'alert'];
        $timeline->row(['Employee', 'Email', 'Work day', 'Happened at', 'What', 'Recorded by', 'Office'], 'head', 24);

        $zone = $workspace->timezone;
        $people = [];
        $cells = [];
        $names = [];

        $days->orderBy('work_date')->orderBy('user_id')->chunk(self::CHUNK, function (Collection $chunk) use ($workspace, $zone, $ledger, $ledgerStyles, $timeline, $records, &$people, &$cells, &$names) {
            $presented = $this->attendance->presentDays($workspace, $chunk);
            $unknown = $chunk->pluck('corrected_by')->filter()->unique()->diff(array_keys($names));
            $names += User::query()->whereKey($unknown)->pluck('name', 'id')->all();

            foreach ($chunk->values() as $index => $day) {
                /** @var AttendanceDay $day */
                $shown = $presented[$index];
                $date = $day->work_date->toDateString();
                $id = (int) $day->user_id;
                $worked = (int) $shown['counted_minutes'];
                $off = $day->relationLoaded('leave') ? $day->getRelation('leave') : null;
                $dayOff = $day->non_working_day || filled($day->holiday_name) || $off?->units === LeaveDay::FULL;
                $expected = $dayOff ? 0 : (int) $shown['standard_day_minutes'];
                // Until then the day's hours can still change, so they are not held against anyone.
                $settled = $day->status === 'completed' && ! $day->missing_checkout && ! $shown['provisional'];
                [$late, $early] = $this->punctuality($workspace, $day, $dayOff || $off !== null, $settled);
                $record = $records?->get($id);

                $ledger->row([
                    $day->user?->name,
                    $day->user?->email,
                    $date,
                    $day->work_date->format('l'),
                    $this->localClock($day->check_in_at, $zone),
                    $this->localClock($day->check_out_at, $zone),
                    $this->hours($worked),
                    $this->hours((int) $shown['regular_minutes']),
                    $this->hours((int) $shown['overtime_minutes']),
                    $this->hours((int) $shown['break_minutes']),
                    $day->status,
                    $this->notes($day, $shown['leave']),
                    $day->office?->name,
                    ['machine' => 'Machine', 'both' => 'Machine and SmackChat'][$day->source] ?? 'SmackChat',
                    $this->hours($expected),
                    $settled ? round($this->hours($worked) - $this->hours($expected), 2) : null,
                    $late ?: null,
                    $early ?: null,
                    $day->events->where('type', 'break_in')->count() ?: null,
                    match (true) {
                        filled($day->holiday_name) => 'Holiday',
                        (bool) $day->non_working_day => 'Day off',
                        default => 'Working day',
                    },
                    $shown['leave'] ? $shown['leave']['type'].($shown['leave']['half'] ? ' (half day, '.$shown['leave']['half'].')' : '') : null,
                    $this->attention($day, $shown),
                    $day->corrected_at ? ($names[$day->corrected_by] ?? 'A manager') : null,
                    $this->localClock($day->corrected_at, $zone),
                    $day->user?->title,
                    ...($records ? [$record?->employee_number, $record?->department] : []),
                ], $ledgerStyles);

                foreach ($day->events->sortBy('happened_at') as $event) {
                    /** @var AttendanceEvent $event */
                    $timeline->row([
                        $day->user?->name,
                        $day->user?->email,
                        $date,
                        $event->happened_at->copy()->timezone($zone)->format('Y-m-d H:i:s'),
                        self::EVENTS[$event->type] ?? $event->type,
                        self::SOURCES[$event->source] ?? 'SmackChat',
                        $day->office?->name,
                    ]);
                }

                $people[$id] ??= ['user' => $day->user, 'worked' => 0, 'regular' => 0, 'overtime' => 0, 'breaks' => 0, 'present' => 0, 'late' => 0, 'late_minutes' => 0, 'early' => 0, 'early_minutes' => 0, 'missing' => 0, 'full_days' => 0, 'full_minutes' => 0];
                $people[$id]['worked'] += $worked;
                $people[$id]['regular'] += (int) $shown['regular_minutes'];
                $people[$id]['overtime'] += (int) $shown['overtime_minutes'];
                $people[$id]['breaks'] += (int) $shown['break_minutes'];
                $people[$id]['present']++;
                $people[$id]['late'] += $late ? 1 : 0;
                $people[$id]['late_minutes'] += (int) $late;
                $people[$id]['early'] += $early ? 1 : 0;
                $people[$id]['early_minutes'] += (int) $early;
                $people[$id]['missing'] += $day->missing_checkout ? 1 : 0;
                // What an average day is made of: finished, and on a day they had to work in full.
                if ($settled && $worked > 0 && ! $dayOff && $off === null) {
                    $people[$id]['full_days']++;
                    $people[$id]['full_minutes'] += $worked;
                }
                $cells[$id][$date] = match (true) {
                    (bool) $day->missing_checkout => ['missing', 0],
                    in_array($day->status, ['open', 'on_break'], true) => ['open', 0],
                    default => ['worked', $worked],
                };
            }
        });

        $ledger->filter(1, $records ? 27 : 25);
        $timeline->filter(1, 7);

        return ['people' => $people, 'cells' => $cells];
    }

    /**
     * Everyone the file is about: who is in the workspace, who has days, and who was only on leave.
     *
     * @param  array<int, array<string, mixed>>  $read  what the days added up to, by user id
     * @param  Collection<int, LeaveDay>  $leave
     * @param  Collection<int, EmployeeRecord>|null  $records
     * @return array<int, array<string, mixed>> by user id, in the order of their names
     */
    private function people(Workspace $workspace, LedgerFilter $filter, array $read, Collection $leave, ?Collection $records): array
    {
        $memberships = WorkspaceMember::query()->where('workspace_id', $workspace->id)->get(['user_id', 'office_id', 'created_at'])->keyBy('user_id');
        $offices = $workspace->offices()->orderBy('id')->pluck('name', 'id');
        $leaveOf = $leave->groupBy('user_id');

        $users = $workspace->members()->when($filter->people !== null, fn ($query) => $query->whereIn('users.id', $filter->people))->get()->keyBy('id');
        foreach ($read as $id => $figures) {
            if (! $users->has($id) && $figures['user']) {
                $users->put($id, $figures['user']);
            }
        }
        // Someone who left and was only on leave in these dates.
        foreach (User::query()->whereKey($leaveOf->keys()->diff($users->keys()))->get() as $user) {
            $users->put($user->id, $user);
        }

        $people = [];
        foreach (array_unique([...$users->keys()->all(), ...array_keys($read)]) as $id) {
            $user = $users->get($id);
            $membership = $memberships->get($id);
            $people[$id] = [
                'id' => $id,
                'name' => $user?->name ?: 'Former teammate',
                'email' => $user?->email ?: '',
                'title' => $user?->title,
                // A person nobody has placed is in the first office.
                'office' => $membership ? ($offices[$membership->office_id] ?? $offices->first()) : null,
                'joined' => $membership?->created_at?->copy()->timezone($workspace->timezone)->toDateString(),
                'number' => $records?->get($id)?->employee_number,
                'department' => $records?->get($id)?->department,
                'leave' => $leaveOf->get($id, collect()),
                'worked' => 0, 'regular' => 0, 'overtime' => 0, 'breaks' => 0, 'present' => 0, 'late' => 0, 'late_minutes' => 0,
                'early' => 0, 'early_minutes' => 0, 'missing' => 0, 'full_days' => 0, 'full_minutes' => 0,
                ...array_diff_key($read[$id] ?? [], ['user' => true]),
            ];
        }
        uasort($people, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $people;
    }

    /**
     * Working days someone neither came in nor was on leave: the date, and how much of it (1 or 0.5).
     * Only for people who are in the workspace, from the day they joined, and never today or later.
     *
     * @param  array<string, int>  $working  office days, as keys
     * @param  array<string, mixed>  $person
     * @param  array<string, mixed>  $attended  the dates with an attendance day, as keys
     * @param  Collection<int, LeaveDay>  $leave  theirs
     * @return array<string, float>
     */
    private function absent(array $working, string $today, array $person, array $attended, Collection $leave): array
    {
        if ($person['joined'] === null) {
            return [];
        }
        // Days brought in from the attendance machine can be older than the account.
        $since = min([$person['joined'], ...array_keys($attended)]);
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
     * @param  list<string>  $workingDates
     * @param  array<int, array<string, mixed>>  $people
     */
    private function summary(XlsxSheet $sheet, Workspace $workspace, LedgerFilter $filter, array $workingDates, array $people, bool $withRecords): void
    {
        $workingDays = count($workingDates);

        $sheet->row([$filter->wholeMonth() ? 'Month' : 'Dates', $this->period($filter)], ['bold']);
        $sheet->row(['Office hours', $workspace->clockLabel((string) $workspace->work_start).'–'.$workspace->clockLabel((string) $workspace->work_end)], ['bold']);
        $sheet->row(['Standard day (hours)', $this->hours($workspace->standardDayMinutes())], ['bold', 'hours']);
        $sheet->row(['Working days', $workingDays], ['bold']);
        $sheet->row(['Expected hours each', $this->hours($workingDays * $workspace->standardDayMinutes())], ['bold', 'hours']);
        $note = $sheet->row(['Expected hours are the office schedule for '.($filter->wholeMonth() ? 'this month' : 'these dates').'. Holidays, days off the working week, and each person\'s approved leave are left out. Difference is worked hours minus expected hours. The Guide sheet says how every other figure is worked out.'], 'note', 34);
        $sheet->merge($note, 1, 11);
        $sheet->gap();

        $columns = $withRecords ? 22 : 20;
        $sheet->row([
            'Employee', 'Email', 'Expected hours', 'Worked hours', 'Difference', 'Paid leave (days)', 'Unpaid leave (days)',
            'Days present', 'Days absent', 'Late arrivals', 'Late (hours)', 'Left early', 'Left early (hours)', 'Missing check-outs',
            'Regular hours', 'Overtime hours', 'Break hours', 'Average day (hours)', 'Job title', 'Office',
            ...($withRecords ? ['Employee no.', 'Department'] : []),
        ], 'head', 32);
        $heading = $sheet->last();

        $styles = [2 => 'hours', 'hours', 'signed', 10 => 'hours', 12 => 'hours', 14 => 'hours', 'hours', 'hours', 'hours'];
        $total = array_fill_keys(['expected', 'worked', 'paid', 'unpaid', 'present', 'absent', 'late', 'late_minutes', 'early', 'early_minutes', 'missing', 'regular', 'overtime', 'breaks', 'full_days', 'full_minutes'], 0);

        foreach ($people as $person) {
            $expected = $this->leave->expectedMinutes($workspace, $workingDates, $person['leave']);
            $paid = $person['leave']->sum('paid_units') / 2;
            $unpaid = $person['leave']->sum('units') / 2 - $paid;
            $absent = array_sum($person['absent']);
            foreach (['worked', 'present', 'late', 'late_minutes', 'early', 'early_minutes', 'missing', 'regular', 'overtime', 'breaks', 'full_days', 'full_minutes'] as $figure) {
                $total[$figure] += $person[$figure];
            }
            $total['expected'] += $expected;
            $total['paid'] += $paid;
            $total['unpaid'] += $unpaid;
            $total['absent'] += $absent;

            $sheet->row([
                $person['name'],
                $person['email'],
                $this->hours($expected),
                $this->hours($person['worked']),
                round($this->hours($person['worked']) - $this->hours($expected), 2),
                $paid,
                $unpaid,
                $person['present'],
                // Nobody knows whether someone who left was expected.
                $person['joined'] === null ? null : $absent,
                $person['late'],
                $this->hours($person['late_minutes']),
                $person['early'],
                $this->hours($person['early_minutes']),
                $person['missing'],
                $this->hours($person['regular']),
                $this->hours($person['overtime']),
                $this->hours($person['breaks']),
                $person['full_days'] ? $this->hours((int) round($person['full_minutes'] / $person['full_days'])) : null,
                $person['title'],
                $person['office'],
                ...($withRecords ? [$person['number'], $person['department']] : []),
            ], $styles);
        }
        $sheet->filter($heading, $columns);

        $sheet->row([
            'Total',
            '',
            $this->hours($total['expected']),
            $this->hours($total['worked']),
            round($this->hours($total['worked']) - $this->hours($total['expected']), 2),
            $total['paid'],
            $total['unpaid'],
            $total['present'],
            $total['absent'],
            $total['late'],
            $this->hours($total['late_minutes']),
            $total['early'],
            $this->hours($total['early_minutes']),
            $total['missing'],
            $this->hours($total['regular']),
            $this->hours($total['overtime']),
            $this->hours($total['breaks']),
            $total['full_days'] ? $this->hours((int) round($total['full_minutes'] / $total['full_days'])) : null,
            ...array_fill(0, $columns - 18, ''),
        ], array_replace(array_fill(0, $columns, 'total'), array_map(fn (string $style) => 'total_'.$style, $styles)));
    }

    /**
     * One row for each person and one column for each date.
     *
     * @param  list<string>  $dates
     * @param  array<string, int>  $working
     * @param  array<string, string>  $holidays
     * @param  array<int, array<string, mixed>>  $people
     * @param  array<int, array<string, array{0: string, 1: int}>>  $cells
     */
    private function calendar(XlsxSheet $sheet, array $dates, array $working, array $holidays, array $people, array $cells): void
    {
        $oneMonth = substr($dates[0], 0, 7) === substr($dates[count($dates) - 1], 0, 7);
        $sheet->row([
            'Employee',
            ...array_map(fn (string $date) => Carbon::parse($date)->format($oneMonth ? "D\nj" : "D\nj/n"), $dates),
            'Worked (hours)', 'Present', 'Absent', 'Leave',
        ], 'grid_head', 32);

        foreach ($people as $id => $person) {
            $units = $person['leave']->mapWithKeys(fn (LeaveDay $day) => [$day->date->toDateString() => $day->units]);
            $values = [$person['name']];
            $styles = [null];

            foreach ($dates as $date) {
                [$kind, $minutes] = $cells[$id][$date] ?? [null, 0];
                [$values[], $styles[]] = match (true) {
                    $kind === 'worked' => [round($minutes / 60, 1), 'grid_worked'],
                    $kind === 'open' => ['In', 'grid_open'],
                    $kind === 'missing' => ['?', 'grid_open'],
                    isset($units[$date]) => [$units[$date] >= LeaveDay::FULL ? 'L' : '½', 'grid_leave'],
                    isset($holidays[$date]) => ['H', 'grid_holiday'],
                    ! isset($working[$date]) => [null, 'grid_off'],
                    isset($person['absent'][$date]) => ['A', 'grid_absent'],
                    default => [null, 'grid_empty'],
                };
            }

            $sheet->row([
                ...$values,
                $this->hours($person['worked']),
                $person['present'],
                $person['joined'] === null ? null : array_sum($person['absent']),
                $person['leave']->sum('units') / LeaveDay::FULL,
            ], [...$styles, 'hours']);
        }

        $sheet->gap();
        foreach ([
            ['8.0', 'grid_worked', 'Hours worked that day'],
            ['In', 'grid_open', 'Still at work, or the day is not closed yet'],
            ['?', 'grid_open', 'Came in, and nobody knows when they left: no hours until a manager corrects the day'],
            ['L', 'grid_leave', 'On approved leave. ½ is half a day of leave without any attendance'],
            ['H', 'grid_holiday', 'Holiday'],
            [null, 'grid_off', 'Outside the working week'],
            ['A', 'grid_absent', 'Absent: a working day with no check-in and no approved leave'],
        ] as [$mark, $style, $meaning]) {
            $sheet->row([$meaning, $mark], ['muted', $style]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $people
     * @param  Collection<int, LeaveDay>  $leave  in the order of their dates
     */
    private function leaveTaken(XlsxSheet $sheet, array $people, Collection $leave): void
    {
        $sheet->row(['Employee', 'Email', 'Date', 'Weekday', 'Leave type', 'Length', 'Pay'], 'head', 24);

        foreach ($leave as $day) {
            $shown = $day->forAttendance();
            $sheet->row([
                $people[$day->user_id]['name'] ?? 'Former teammate',
                $people[$day->user_id]['email'] ?? '',
                $day->date->toDateString(),
                $day->date->format('l'),
                $shown['type'],
                $day->units >= LeaveDay::FULL ? 'Full day' : 'Half day'.($shown['half'] ? ' ('.$shown['half'].')' : ''),
                ucfirst($shown['pay']),
            ]);
        }
        $sheet->filter(1, 7);
    }

    /** @param  array<int, array<string, mixed>>  $people */
    private function absences(XlsxSheet $sheet, array $people): void
    {
        $sheet->row(['Employee', 'Email', 'Date', 'Weekday', 'Absent for'], 'head', 24);

        foreach ($people as $person) {
            foreach ($person['absent'] as $date => $part) {
                $sheet->row([$person['name'], $person['email'], $date, Carbon::parse($date)->format('l'), $part < 1 ? 'Half the day' : 'The whole day']);
            }
        }
        $sheet->filter(1, 5);
    }

    /** @param  array<string, string>  $holidays */
    private function guide(XlsxSheet $sheet, Workspace $workspace, LedgerFilter $filter, User $by, array $holidays, bool $whole, bool $calendar): void
    {
        $zone = $workspace->timezone;
        $week = collect($workspace->work_days ?? [])->map(fn ($day) => self::WEEKDAYS[(int) $day] ?? null)->filter()->implode(', ');
        $line = fn (string $label, ?string $text) => $sheet->row([$label, $text], ['bold', 'wrap']);

        $sheet->row([$workspace->name.' attendance'], 'title', 26);
        $sheet->row(['Made by SmackChat from its own records: the days as SmackChat worked them out.'], 'muted');
        $sheet->gap();

        $line($filter->wholeMonth() ? 'Month' : 'Dates', $this->period($filter));
        $line('People', $filter->people === null ? 'Everyone' : count($filter->people).' chosen');
        if ($filter->status) {
            $line('Only days that are', str_replace('_', ' ', $filter->status));
        }
        $line('Made on', now()->timezone($zone)->format('j M Y, H:i'));
        $line('Made by', $by->name);
        $line('Time zone', $zone.'. Every time in this file is office time.');
        $line('Office hours', $workspace->clockLabel((string) $workspace->work_start).'–'.$workspace->clockLabel((string) $workspace->work_end));
        $line('Working week', $week ?: 'Not set');
        $line('Standard day', $this->hours($workspace->standardDayMinutes()).' hours'.($workspace->break_allowance_minutes ? ', after '.$workspace->break_allowance_minutes.' minutes of break' : ''));
        $line('Holidays in these dates', $holidays === [] ? 'None' : collect($holidays)->map(fn (string $name, string $date) => Carbon::parse($date)->format('j M').' '.$name)->implode('; '));

        $sheet->gap();
        $sheet->row(['The sheets'], 'label');
        if ($whole) {
            $line('Summary', 'One row for each person: what the period adds up to.');
        }
        $line('Attendance', 'One row for each day someone came in.');
        if ($calendar) {
            $line('Calendar', 'Everyone against every date, to see the period at a glance.');
        }
        $line('Timeline', 'Every check-in, break and check-out the hours are worked out from, and where it was recorded.');
        if ($whole) {
            $line('Leave', 'Every approved day of leave in these dates.');
            $line('Absences', 'Every working day someone was expected and has no attendance.');
        } else {
            $line('Not in this file', 'Summary, Calendar, Leave and Absences are left out when only days of one status are chosen. Export without a status for them.');
        }
        if ($whole && ! $calendar) {
            $line('Not in this file', 'The Calendar is made for periods of up to '.self::WIDEST_CALENDAR.' days.');
        }

        $sheet->gap();
        $sheet->row(['How the figures are worked out'], 'label');
        $line('Worked', 'The time between check-in and check-out, without breaks. In hours, so 7.50 is seven and a half hours.');
        $line('Regular and overtime', 'Regular is worked time up to the standard day. Overtime is the rest. On a holiday, a day outside the working week or a full day of leave, all of it is overtime.');
        $line('Expected', 'The standard day on a working day, half of it with half a day of leave, and nothing on a day off.');
        $line('Difference', 'Worked minus expected. On the Attendance sheet it is empty until the day is finished.');
        $line('Late by', 'Minutes between the start of office hours and the check-in, on a working day without leave.');
        $line('Left early by', 'Minutes between the check-out and the end of office hours, on a finished working day without leave.');
        $line('Days present', 'Days with a check-in, whatever their hours.');
        $line('Days absent', 'Working days before today with no check-in and no approved leave, from the day the person joined. Half a day of leave leaves half a day absent. Empty for people who have left.');
        $line('Missing check-outs', 'Days someone came in and never checked out. Their hours stay at zero until a manager corrects the day.');
        $line('Average day', 'Hours of a finished day worked on a full working day, on average.');
        $line('Needs attention', 'What may still change a day: it is still open, has no check-out, waits for a manager to review it, or its machine has not settled it yet.');
        $line('Source', 'Where the day comes from: SmackChat\'s buttons, the attendance machine, or both. The machine\'s own punches are in the Machine export.');
    }

    /**
     * How late someone came and how early they left, in minutes, or null where the question does not arise.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function punctuality(Workspace $workspace, AttendanceDay $day, bool $notExpected, bool $settled): array
    {
        if ($notExpected || $day->check_in_at === null || $workspace->windowMinutes() <= 0) {
            return [null, null];
        }
        $date = $day->work_date->toDateString();
        $start = Carbon::parse($date.' '.$this->schedule->clock((string) $workspace->work_start), $workspace->timezone);
        $end = Carbon::parse($date.' '.$this->schedule->clock((string) $workspace->work_end), $workspace->timezone);

        return [
            max(0, intdiv($day->check_in_at->getTimestamp() - $start->getTimestamp(), 60)),
            $settled && $day->check_out_at ? max(0, intdiv($end->getTimestamp() - $day->check_out_at->getTimestamp(), 60)) : null,
        ];
    }

    /** @param  array<string, mixed>  $shown */
    private function attention(AttendanceDay $day, array $shown): ?string
    {
        return collect([
            $day->missing_checkout ? 'Missing check-out' : null,
            $day->needs_review ? 'Needs review' : null,
            $day->status === 'open' ? 'Still open' : null,
            $day->status === 'on_break' ? 'On a break' : null,
            $shown['hours_pending'] ? 'Hours as of the machine\'s last report' : null,
            $shown['provisional'] && $day->status === 'completed' && ! $day->missing_checkout ? 'Not settled yet' : null,
        ])->filter()->implode('; ') ?: null;
    }

    /** @return list<string> every date of the filter */
    private function dates(LedgerFilter $filter): array
    {
        $dates = [];
        for ($cursor = $filter->from->copy()->startOfDay(); $cursor->lte($filter->to); $cursor->addDay()) {
            $dates[] = $cursor->toDateString();
        }

        return $dates;
    }

    /**
     * @param  list<string>  $dates
     * @return array<string, string> the name of each holiday, by date
     */
    private function holidays(Workspace $workspace, array $dates): array
    {
        $holidays = [];
        foreach ($dates as $date) {
            if ($holiday = $this->schedule->holidayOn($workspace, Carbon::parse($date))) {
                $holidays[$date] = $holiday->name;
            }
        }

        return $holidays;
    }

    private function period(LedgerFilter $filter): string
    {
        return $filter->wholeMonth() ? $filter->from->format('F Y') : $filter->from->format('j M Y').' to '.$filter->to->format('j M Y');
    }

    /** @param  array{type: string, half: ?string, pay: string}|null  $leave */
    private function notes(AttendanceDay $day, ?array $leave): string
    {
        return collect([
            $leave ? 'Leave: '.$leave['type'].' ('.($leave['half'] ? $leave['half'].', ' : '').$leave['pay'].')' : null,
            $day->holiday_name ? 'Holiday: '.$day->holiday_name : null,
            $day->non_working_day ? 'Outside the working week' : null,
            $day->outside_hours ? 'Outside scheduled hours' : null,
        ])->filter()->implode('; ');
    }

    private function localClock(?Carbon $value, string $timezone): ?string
    {
        return $value?->copy()->timezone($timezone)->format('Y-m-d H:i');
    }

    private function hours(int $minutes): float
    {
        return round($minutes / 60, 2);
    }
}
