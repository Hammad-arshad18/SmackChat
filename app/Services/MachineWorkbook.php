<?php

namespace App\Services;

use App\Models\AttendanceIdentity;
use App\Models\AttendancePunch;
use App\Models\AttendanceTerminal;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Support\LedgerFilter;
use App\Support\XlsxFile;
use App\Support\XlsxSheet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The machine export: every punch the attendance machines recorded, as the connector sent it.
 * Nothing in it is worked out by SmackChat's rules. Hours, overtime and leave are in the
 * SmackChat export (AttendanceWorkbook).
 */
class MachineWorkbook
{
    /** Punches read at a time. */
    private const CHUNK = 2000;

    /** What BioTime calls the key someone pressed. Most people press none, which is a check-in. */
    private const KEYS = ['0' => 'Check in', '1' => 'Check out', '2' => 'Break out', '3' => 'Break in', '4' => 'Overtime in', '5' => 'Overtime out'];

    /**
     * The punches of a filter's dates and people. Its status is about days, so it is not used here.
     *
     * @return Builder<AttendancePunch>
     */
    public function punches(Workspace $workspace, LedgerFilter $filter): Builder
    {
        return AttendancePunch::query()
            ->where('workspace_id', $workspace->id)
            // Named so the index on office and work day is used.
            ->whereIn('office_id', $workspace->offices()->select('id'))
            ->where('work_date', '>=', $filter->from->toDateString())
            ->where('work_date', '<', $filter->to->copy()->addDay()->toDateString())
            ->when($filter->people !== null, fn (Builder $query) => $query->whereIn('attendance_identity_id', AttendanceIdentity::query()
                ->where('workspace_id', $workspace->id)
                // Someone who left is remembered, so their punches can still be asked for.
                ->where(fn (Builder $who) => $who->whereIn('user_id', $filter->people)->orWhereIn('former_user_id', $filter->people))
                ->select('id')));
    }

    /** @return string the file's bytes */
    public function render(Workspace $workspace, LedgerFilter $filter, User $by): string
    {
        $zone = $workspace->timezone;
        $identities = AttendanceIdentity::query()->where('workspace_id', $workspace->id)->get()->keyBy('id');
        $users = User::query()
            ->whereKey($identities->pluck('user_id')->merge($identities->pluck('former_user_id'))->filter()->unique())
            ->get(['id', 'name', 'email'])->keyBy('id');
        $terminals = AttendanceTerminal::query()->where('workspace_id', $workspace->id)->get()->keyBy('id');
        $offices = $workspace->offices()->with('connector')->orderBy('id')->get()->keyBy('id');

        /** Who a BioTime employee is: their code and name there, and the person here. */
        $who = function (int $identityId) use ($identities, $users): array {
            $identity = $identities->get($identityId);
            $user = $users->get($identity?->user_id ?? $identity?->former_user_id);

            return [
                $identity?->code,
                $identity?->name,
                $identity?->department,
                $user ? $user->name.($identity->user_id ? '' : ' (left)') : 'Not matched',
                $user?->email,
            ];
        };

        $file = new XlsxFile('Machine punches '.$this->period($filter));

        try {
            $log = $file->sheet('Punches', [13, 26, 20, 24, 28, 12, 12, 10, 14, 22, 18, 18, 18, 12, 16], 1, 2);
            $daily = $file->sheet('First and last', [13, 26, 20, 24, 28, 12, 12, 16, 16, 10, 16, 30], 1, 2);
            $employees = $file->sheet('Employees', [13, 26, 20, 24, 28, 12, 10, 18, 18], 1, 2);
            $guide = $file->sheet('Guide', [26, 110]);

            $log->row(['Employee ID', 'Name on the machine', 'Department', 'In SmackChat', 'Email', 'Date', 'Weekday', 'Time', 'Key pressed', 'Machine', 'Serial number', 'Area', 'Office', 'Work day', 'Punch ID'], 'head', 24);

            $days = [];
            $count = 0;
            $this->punches($workspace, $filter)->orderBy('punched_at')->orderBy('id')->chunk(self::CHUNK, function (Collection $chunk) use ($zone, $who, $terminals, $offices, $log, &$days, &$count) {
                foreach ($chunk as $punch) {
                    /** @var AttendancePunch $punch */
                    $at = $punch->punched_at->copy()->timezone($zone);
                    $terminal = $terminals->get($punch->attendance_terminal_id);
                    $workDay = $punch->work_date->toDateString();

                    $log->row([
                        ...$who($punch->attendance_identity_id),
                        $at->toDateString(),
                        $at->format('l'),
                        $at->format('H:i:s'),
                        $punch->state === null ? null : (self::KEYS[$punch->state] ?? 'Key '.$punch->state),
                        $terminal?->name,
                        $terminal?->serial,
                        $terminal?->area,
                        $offices->get($punch->office_id)?->name,
                        $workDay,
                        $punch->external_id,
                    ]);

                    $key = $punch->attendance_identity_id.'|'.$workDay;
                    $days[$key] ??= ['first' => $at, 'last' => $at, 'punches' => 0, 'machines' => []];
                    $days[$key]['last'] = $at;
                    $days[$key]['punches']++;
                    if ($terminal) {
                        $days[$key]['machines'][$terminal->name] = true;
                    }
                    $count++;
                }
            });
            $log->filter(1, 15);

            $this->firstAndLast($daily, $days, $who);
            $this->employees($employees, $days, $who);
            $this->guide($guide, $workspace, $filter, $by, $offices, $count);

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
     * One row for each person and work day: when the machine saw them first and last.
     *
     * @param  array<string, array{first: Carbon, last: Carbon, punches: int, machines: array<string, bool>}>  $days
     */
    private function firstAndLast(XlsxSheet $sheet, array $days, callable $who): void
    {
        $sheet->row(['Employee ID', 'Name on the machine', 'Department', 'In SmackChat', 'Email', 'Work day', 'Weekday', 'First punch', 'Last punch', 'Punches', 'Between them (hours)', 'Machines'], 'head', 24);

        foreach ($days as $key => $day) {
            [$identityId, $date] = explode('|', $key);
            $twice = $day['punches'] > 1;

            $sheet->row([
                ...$who((int) $identityId),
                $date,
                Carbon::parse($date)->format('l'),
                $this->clock($day['first'], $date),
                $twice ? $this->clock($day['last'], $date) : null,
                $day['punches'],
                $twice ? round(($day['last']->getTimestamp() - $day['first']->getTimestamp()) / 3600, 2) : null,
                implode(', ', array_keys($day['machines'])),
            ], [10 => 'hours']);
        }
        $sheet->filter(1, 12);
    }

    /**
     * One row for each employee the machines saw in these dates.
     *
     * @param  array<string, array{first: Carbon, last: Carbon, punches: int, machines: array<string, bool>}>  $days
     */
    private function employees(XlsxSheet $sheet, array $days, callable $who): void
    {
        $sheet->row(['Employee ID', 'Name on the machine', 'Department', 'In SmackChat', 'Email', 'Days', 'Punches', 'First punch', 'Last punch'], 'head', 24);

        $people = [];
        foreach ($days as $key => $day) {
            $identityId = (int) explode('|', $key)[0];
            $people[$identityId] ??= ['days' => 0, 'punches' => 0, 'first' => $day['first'], 'last' => $day['last']];
            $people[$identityId]['days']++;
            $people[$identityId]['punches'] += $day['punches'];
            $people[$identityId]['first'] = $day['first']->lt($people[$identityId]['first']) ? $day['first'] : $people[$identityId]['first'];
            $people[$identityId]['last'] = $day['last']->gt($people[$identityId]['last']) ? $day['last'] : $people[$identityId]['last'];
        }

        $rows = [];
        foreach ($people as $identityId => $person) {
            $rows[] = [...$who($identityId), $person['days'], $person['punches'], $person['first']->format('Y-m-d H:i'), $person['last']->format('Y-m-d H:i')];
        }
        usort($rows, fn (array $a, array $b) => strnatcasecmp((string) $a[0], (string) $b[0]));

        $days = 0;
        $punches = 0;
        foreach ($rows as $row) {
            $sheet->row($row);
            $days += $row[5];
            $punches += $row[6];
        }
        $sheet->filter(1, 9);
        $sheet->row(['Total', '', '', '', '', $days, $punches, '', ''], 'total');
    }

    /** @param  Collection<int, Office>  $offices */
    private function guide(XlsxSheet $sheet, Workspace $workspace, LedgerFilter $filter, User $by, Collection $offices, int $count): void
    {
        $zone = $workspace->timezone;
        $cutoff = Carbon::today()->addMinutes((int) config('smackchat.attendance_cutoff_minutes', 240))->format('H:i');
        $line = fn (string $label, ?string $text) => $sheet->row([$label, $text], ['bold', 'wrap']);

        $sheet->row([$workspace->name.' attendance machines'], 'title', 26);
        $sheet->row(['Every punch as the attendance machines recorded it. Nothing here is worked out by SmackChat: hours, overtime and leave are in the SmackChat export.'], 'muted');
        $sheet->gap();

        $line($filter->wholeMonth() ? 'Month' : 'Dates', $this->period($filter));
        $line('People', $filter->people === null ? 'Everyone the machines know, also those not matched to anyone in SmackChat' : count($filter->people).' chosen');
        $line('Punches in this file', number_format($count));
        $line('Made on', now()->timezone($zone)->format('j M Y, H:i'));
        $line('Made by', $by->name);
        $line('Time zone', $zone.'. Every time in this file is office time.');

        $sheet->gap();
        $sheet->row(['Where the punches come from'], 'label');
        $line('How they get here', 'The SmackChat Connector at the office reads BioTime and sends each punch. This file has what it has sent so far.');
        foreach ($offices as $office) {
            $connector = $office->connector;
            if ($office->attendance_type === Office::APP && $connector === null) {
                continue;
            }
            $line($office->name, match (true) {
                $connector === null => 'No connector.',
                $connector->synced_at === null => 'The connector has not finished a report yet.',
                default => 'Complete up to '.$connector->synced_at->copy()->timezone($zone)->format('j M Y, H:i').', the connector\'s last report with nothing wrong.',
            });
        }

        $sheet->gap();
        $sheet->row(['The sheets'], 'label');
        $line('Punches', 'One row for each punch, in the order they happened.');
        $line('First and last', 'One row for each person and work day: the first and the last time a machine saw them.');
        $line('Employees', 'One row for each employee the machines saw in these dates.');

        $sheet->gap();
        $sheet->row(['How to read it'], 'label');
        $line('Employee ID', 'The person\'s ID in BioTime, with their name and department as BioTime has them.');
        $line('In SmackChat', 'Who that is in SmackChat. "Not matched" is an employee nobody has matched to a person yet (Settings, Attendance).');
        $line('Work day', 'The day a punch belongs to. A punch before '.$cutoff.' belongs to the day before, so a late evening stays in one day.');
        $line('Key pressed', 'What the machine recorded with the punch. People rarely press the right key, so SmackChat does not go by it, breaks aside.');
        $line('Between them', 'The time from the first punch to the last. It is not the hours worked: breaks and time away are still in it.');
        $line('Punch ID', 'The punch\'s number in BioTime, to find it there.');
    }

    /** The time of day, with the date when it is not the work day's own. */
    private function clock(Carbon $at, string $workDay): string
    {
        return $at->format('H:i:s').($at->toDateString() === $workDay ? '' : ' (next day)');
    }

    private function period(LedgerFilter $filter): string
    {
        return $filter->wholeMonth() ? $filter->from->format('F Y') : $filter->from->format('j M Y').' to '.$filter->to->format('j M Y');
    }
}
