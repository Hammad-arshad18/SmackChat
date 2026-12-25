<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\User;
use App\Models\Workspace;
use App\Support\LedgerFilter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AttendanceWorkbook
{
    public function __construct(
        private ScheduleInspector $schedule,
        private AttendanceService $attendance,
        private LeaveCalendar $leave,
    ) {}

    /**
     * @param  Collection<int, AttendanceDay>  $days
     */
    public function render(Workspace $workspace, LedgerFilter $filter, Collection $days): string
    {
        $presented = $this->attendance->presentDays($workspace, $days);
        $lines = $days->values()->map(fn (AttendanceDay $day, int $index) => ['day' => $day, 'presented' => $presented[$index]]);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setTitle('Attendance '.$this->period($filter))
            ->setSubject($workspace->name);

        $this->ledger($spreadsheet->getActiveSheet(), $workspace, $lines);
        // Expected hours mean nothing next to only the days of one status.
        if (! $filter->status) {
            $this->summary($spreadsheet->createSheet(), $workspace, $filter, $lines);
        }
        $spreadsheet->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'attendance');

        try {
            (new Xlsx($spreadsheet))->save($path);

            return (string) file_get_contents($path);
        } finally {
            $spreadsheet->disconnectWorksheets();
            if (is_string($path) && is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @param  Collection<int, array{day: AttendanceDay, presented: array<string, mixed>}>  $lines
     */
    private function ledger(Worksheet $sheet, Workspace $workspace, Collection $lines): void
    {
        $sheet->setTitle('Attendance');
        $this->write($sheet, 1, [
            'Employee',
            'Email',
            'Date',
            'Weekday',
            'Check in',
            'Check out',
            'Worked',
            'Regular',
            'Overtime',
            'Breaks',
            'Status',
            'Notes',
            'Office',
            'Source',
        ]);

        $row = 2;
        foreach ($lines as $line) {
            /** @var AttendanceDay $day */
            $day = $line['day'];
            $presented = $line['presented'];

            $this->write($sheet, $row, [
                $day->user?->name,
                $day->user?->email,
                $day->work_date->toDateString(),
                $day->work_date->format('l'),
                $this->localClock($day->check_in_at, $workspace->timezone),
                $this->localClock($day->check_out_at, $workspace->timezone),
                $this->hours((int) $presented['counted_minutes']),
                $this->hours((int) $presented['regular_minutes']),
                $this->hours((int) $presented['overtime_minutes']),
                $this->hours((int) $presented['break_minutes']),
                $day->status,
                $this->notes($day, $presented['leave']),
                $day->office?->name,
                ['machine' => 'Machine', 'both' => 'Machine and SmackChat'][$day->source] ?? 'SmackChat',
            ]);
            $row++;
        }

        $last = max(1, $row - 1);
        $sheet->getStyle('A1:N1')->getFont()->setBold(true);
        $sheet->getStyle('G2:J'.$last)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
        $sheet->freezePane('A2');
        if ($last > 1) {
            $sheet->setAutoFilter('A1:N'.$last);
        }
        foreach (['A' => 24, 'B' => 28, 'C' => 14, 'D' => 12, 'E' => 18, 'F' => 18, 'L' => 32, 'M' => 18, 'N' => 22] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }

    /**
     * @param  Collection<int, array{day: AttendanceDay, presented: array<string, mixed>}>  $lines
     */
    private function summary(Worksheet $sheet, Workspace $workspace, LedgerFilter $filter, Collection $lines): void
    {
        [$start, $end] = [$filter->from, $filter->to];
        $sheet->setTitle('Summary');
        $workingDates = $this->schedule->workingDates($workspace, $start, $end);
        $workingDays = count($workingDates);
        $leave = $this->leave->between($workspace, $start->toDateString(), $end->toDateString(), $filter->people)->groupBy('user_id');
        $standardHours = $this->hours($workspace->standardDayMinutes());
        $expectedHours = $this->hours($workingDays * $workspace->standardDayMinutes());
        $people = $this->people($workspace, $filter, $lines, $leave->keys());

        $this->write($sheet, 1, [$filter->wholeMonth() ? 'Month' : 'Dates', $this->period($filter)]);
        $this->write($sheet, 2, ['Office hours', $workspace->clockLabel((string) $workspace->work_start).'–'.$workspace->clockLabel((string) $workspace->work_end)]);
        $this->write($sheet, 3, ['Standard day (hours)', $standardHours]);
        $this->write($sheet, 4, ['Working days', $workingDays]);
        $this->write($sheet, 5, ['Expected hours each', $expectedHours]);
        $this->write($sheet, 6, ['Expected hours are the office schedule for '.($filter->wholeMonth() ? 'this month' : 'these dates').'. Holidays, days off the working week, and each person\'s approved leave are left out. Difference is worked hours minus expected hours.']);

        $header = 8;
        $this->write($sheet, $header, ['Employee', 'Email', 'Expected hours', 'Worked hours', 'Difference', 'Paid leave (days)', 'Unpaid leave (days)']);

        $row = $header + 1;
        $workedTotal = 0;
        $expectedTotal = 0;
        $paidTotal = 0;
        $unpaidTotal = 0;
        foreach ($people as $person) {
            $off = $leave->get($person['id'], collect());
            $minutes = $this->leave->expectedMinutes($workspace, $workingDates, $off);
            $expected = $this->hours($minutes);
            $paid = $off->sum('paid_units') / 2;
            $unpaid = $off->sum('units') / 2 - $paid;
            $worked = $this->hours($person['worked']);
            $workedTotal += $person['worked'];
            $expectedTotal += $minutes;
            $paidTotal += $paid;
            $unpaidTotal += $unpaid;
            $this->write($sheet, $row, [
                $person['name'],
                $person['email'],
                $expected,
                $worked,
                round($worked - $expected, 2),
                $paid,
                $unpaid,
            ]);
            $row++;
        }

        $this->write($sheet, $row, [
            'Total',
            '',
            $this->hours($expectedTotal),
            $this->hours($workedTotal),
            round($this->hours($workedTotal) - $this->hours($expectedTotal), 2),
            $paidTotal,
            $unpaidTotal,
        ]);

        $sheet->getStyle('A1:A6')->getFont()->setBold(true);
        $sheet->getStyle('A'.$header.':G'.$header)->getFont()->setBold(true);
        $sheet->getStyle('A'.$row.':G'.$row)->getFont()->setBold(true);
        $sheet->getStyle('B3')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
        $sheet->getStyle('B5')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
        $sheet->getStyle('C'.$header.':E'.$row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
        $sheet->getStyle('A6')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(6)->setRowHeight(32);
        foreach (['A' => 28, 'B' => 32, 'C' => 18, 'D' => 16, 'E' => 14, 'F' => 18, 'G' => 20] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->mergeCells('A6:E6');
    }

    /**
     * @param  Collection<int, array{day: AttendanceDay, presented: array<string, mixed>}>  $lines
     * @param  Collection<int, int>  $onLeave  user ids
     * @return list<array{id: int, name: string, email: string, worked: int}>
     */
    private function people(Workspace $workspace, LedgerFilter $filter, Collection $lines, Collection $onLeave): array
    {
        $people = [];

        foreach ($workspace->members()->when($filter->people !== null, fn ($query) => $query->whereIn('users.id', $filter->people))->orderBy('users.name')->get() as $user) {
            $people[$user->id] = $this->person($user, 0);
        }

        foreach ($lines as $line) {
            $day = $line['day'];
            $id = (int) $day->user_id;
            if (! isset($people[$id])) {
                $people[$id] = [
                    'id' => $id,
                    'name' => $day->user?->name ?: 'Former teammate',
                    'email' => $day->user?->email ?: '',
                    'worked' => 0,
                ];
            }
            $people[$id]['worked'] += (int) $line['presented']['counted_minutes'];
        }

        // Someone who left and was only on leave in these dates.
        foreach (User::query()->whereKey($onLeave->diff(array_keys($people)))->get() as $user) {
            $people[$user->id] = $this->person($user, 0);
        }

        $rows = array_values($people);
        usort($rows, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    private function period(LedgerFilter $filter): string
    {
        return $filter->wholeMonth() ? $filter->from->format('F Y') : $filter->from->format('j M Y').' to '.$filter->to->format('j M Y');
    }

    /**
     * @return array{id: int, name: string, email: string, worked: int}
     */
    private function person(User $user, int $worked): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'worked' => $worked,
        ];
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
        if ($value === null) {
            return null;
        }

        return $value->copy()->timezone($timezone)->format('Y-m-d H:i');
    }

    private function hours(int $minutes): float
    {
        return round($minutes / 60, 2);
    }

    /**
     * @param  list<mixed>  $values
     */
    private function write(Worksheet $sheet, int $row, array $values): void
    {
        foreach (array_values($values) as $index => $value) {
            $coordinate = [$index + 1, $row];
            if (is_int($value) || is_float($value) || $value === null) {
                $sheet->setCellValue($coordinate, $value);

                continue;
            }

            $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
        }
    }
}
