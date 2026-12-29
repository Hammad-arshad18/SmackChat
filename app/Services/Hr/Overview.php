<?php

namespace App\Services\Hr;

use App\Models\Departure;
use App\Models\EmployeeRecord;
use App\Models\HrSetting;
use App\Models\PayrollSetting;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AttendanceTally;
use App\Services\LeaveCalendar;
use App\Services\Payroll\LeavingEstimate;
use App\Services\Payroll\PayrollWorkbook;
use App\Services\ScheduleInspector;
use App\Support\Permissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** The figures of the HR dashboard. Numbers only, no names; each part only for whoever may see what it is made of. */
class Overview
{
    private const MONTHS = 12;

    private const WEEKS = 13;

    /** What a date of the employee record is called on the dashboard. resources/js/lib/hr.js has the words. */
    private const KINDS = ['visa_expires_on' => 'visa', 'national_id_expires_on' => 'national_id', 'passport_expires_on' => 'passport', 'contract_ends_on' => 'contract', 'probation_ends_on' => 'probation'];

    public function __construct(
        private People $people,
        private Expiries $expiries,
        private Letters $letters,
        private LeaveCalendar $leave,
        private AttendanceTally $tally,
        private ScheduleInspector $schedule,
        private LeavingEstimate $estimate,
        private PayrollWorkbook $payroll,
    ) {}

    /** @return array<string, mixed> */
    public function of(Workspace $workspace, WorkspaceMember $viewer): array
    {
        $settings = HrSetting::for($workspace);
        $today = $this->expiries->today($workspace);
        $members = WorkspaceMember::query()->where('workspace_id', $workspace->id)->get(['user_id', 'created_at']);
        $records = EmployeeRecord::query()->where('workspace_id', $workspace->id)->get()->keyBy('user_id');
        $pay = PayrollSetting::for($workspace)->enabled && $viewer->allows(Permissions::PAYROLL_VIEW);

        $away = $this->leave->awayToday($workspace)->keys()->intersect($members->pluck('user_id'))->flip();
        $attendance = $viewer->allows(Permissions::ATTENDANCE_VIEW) ? $this->attendance($workspace, $members, $today) : null;

        return [
            'people' => [
                'total' => $members->count(),
                'away' => $away->count(),
                'departments' => $this->departments($members, $records, $away, $attendance['here'] ?? null),
                'types' => $this->groups($members, fn (WorkspaceMember $member) => $records->get($member->user_id)?->employment_type),
            ],
            'movement' => $this->movement($workspace, $members, $records, $today),
            'attendance' => $attendance === null ? null : [...$attendance, 'here' => $attendance['here']->count()],
            'expiries' => $viewer->allows(Permissions::EMPLOYEES_VIEW) ? $this->soon($this->expiries->all($workspace, $viewer->allows(Permissions::EMPLOYEES_DOCUMENTS))) : null,
            'ahead' => $this->ahead($workspace, $viewer, $settings, $today),
            'leaving' => $settings->has(HrSetting::OFFBOARDING) && $viewer->allows(Permissions::HR_OFFBOARDING)
                ? Departure::query()->where('workspace_id', $workspace->id)->where('status', Departure::OPEN)->where('user_id', '!=', $viewer->user_id)->count() : null,
            'letters' => $settings->has(HrSetting::LETTERS) && $viewer->allows(Permissions::HR_LETTERS) ? $this->letters->waitingFor($workspace, $viewer)->count() : null,
            'payroll' => $pay ? $this->payrollCost($workspace, (int) substr($today, 0, 4)) : null,
            'gratuity' => $pay && $settings->has(HrSetting::GRATUITY) && $this->estimate->isSetUp($workspace) ? $this->estimate->everyone($workspace, $today)['totals'] : null,
        ];
    }

    /**
     * @param  Collection<int, WorkspaceMember>  $members
     * @return Collection<int, array{name: ?string, count: int}> largest first; null is not entered
     */
    private function groups(Collection $members, callable $by): Collection
    {
        return $members->countBy(fn (WorkspaceMember $member) => $by($member) ?? '')
            ->map(fn (int $count, string $name) => ['name' => $name === '' ? null : $name, 'count' => $count])
            ->sortBy([['count', 'desc'], ['name', 'asc']])->values()->toBase();
    }

    /**
     * Each department today: how many there are, how many came in, and how many are on leave.
     *
     * @param  Collection<int, WorkspaceMember>  $members
     * @param  Collection<int, EmployeeRecord>  $records
     * @param  Collection<int, int>  $away  user ids as keys
     * @param  Collection<int, int>|null  $here  user ids as keys; null for someone who may not see attendance
     * @return Collection<int, array{name: ?string, count: int, here: ?int, away: int}> largest first, the ones without a department last
     */
    private function departments(Collection $members, Collection $records, Collection $away, ?Collection $here): Collection
    {
        return $members->groupBy(fn (WorkspaceMember $member) => trim((string) $records->get($member->user_id)?->department))
            ->map(function (Collection $group, string $name) use ($away, $here) {
                $in = $here === null ? null : $group->filter(fn (WorkspaceMember $member) => $here->has($member->user_id));

                return [
                    'name' => $name === '' ? null : $name,
                    'count' => $group->count(),
                    'here' => $in?->count(),
                    // Someone who came in for half a day is in.
                    'away' => $group->filter(fn (WorkspaceMember $member) => $away->has($member->user_id) && ! $in?->contains('user_id', $member->user_id))->count(),
                ];
            })
            ->sortBy([fn (array $a, array $b) => [$a['name'] === null, -$a['count'], $a['name']] <=> [$b['name'] === null, -$b['count'], $b['name']]])->values()->toBase();
    }

    /**
     * The next thirteen weeks, one row for each kind of date: how many are overdue, and how many fall in each week.
     *
     * @return array{weeks: list<string>, rows: list<array{kind: string, overdue: int, weeks: list<int>}>}|null
     */
    private function ahead(Workspace $workspace, WorkspaceMember $viewer, HrSetting $settings, string $today): ?array
    {
        if (! $viewer->allows(Permissions::EMPLOYEES_VIEW)) {
            return null;
        }
        $dates = $this->expiries->all($workspace, $viewer->allows(Permissions::EMPLOYEES_DOCUMENTS))
            ->map(fn (array $row) => ['kind' => self::KINDS[$row['source']] ?? 'document', 'days' => $row['days']]);
        if ($settings->has(HrSetting::OFFBOARDING) && $viewer->allows(Permissions::HR_OFFBOARDING)) {
            $dates = $dates->concat(Departure::query()->where('workspace_id', $workspace->id)->where('status', Departure::OPEN)->where('user_id', '!=', $viewer->user_id)->get()
                ->map(fn (Departure $departure) => ['kind' => 'leaving', 'days' => (int) round(Carbon::parse($today)->diffInDays($departure->last_day))]));
        }

        return [
            'weeks' => array_map(fn (int $week) => Carbon::parse($today)->addWeeks($week)->toDateString(), range(0, self::WEEKS - 1)),
            'rows' => $dates->filter(fn (array $row) => $row['days'] < self::WEEKS * 7)->groupBy('kind')
                ->map(fn (Collection $group, string $kind) => [
                    'kind' => $kind,
                    'overdue' => $group->where('days', '<', 0)->count(),
                    'weeks' => array_map(fn (int $week) => $group->whereBetween('days', [$week * 7, $week * 7 + 6])->count(), range(0, self::WEEKS - 1)),
                ])
                ->sortBy(fn (array $row) => array_search($row['kind'], [...array_values(self::KINDS), 'document', 'leaving'], true))->values()->all(),
        ];
    }

    /**
     * Who came and who went in each of the last twelve months.
     *
     * @param  Collection<int, WorkspaceMember>  $members
     * @param  Collection<int, EmployeeRecord>  $records
     * @return array<string, mixed>
     */
    private function movement(Workspace $workspace, Collection $members, Collection $records, string $today): array
    {
        $former = $this->people->former($workspace)->pluck('id');
        $last = $this->people->departures($workspace, $former);
        $joined = $members->map(fn (WorkspaceMember $member) => $records->get($member->user_id)?->hired_on?->toDateString() ?? $member->created_at?->copy()->timezone($workspace->timezone)->toDateString())
            ->concat($former->map(fn (int $id) => $records->get($id)?->hired_on?->toDateString()))->filter();
        $left = $former->map(fn (int $id) => People::leftOn($last->get($id), $records->get($id), $today))->filter();
        $first = Carbon::parse($today)->startOfMonth()->subMonths(self::MONTHS - 1);
        $in = fn (Collection $dates, string $month) => $dates->filter(fn (string $date) => str_starts_with($date, $month) && $date <= $today)->count();

        $months = collect(range(0, self::MONTHS - 1))->map(function (int $index) use ($first, $in, $joined, $left) {
            $month = $first->copy()->addMonths($index)->format('Y-m');

            return ['month' => $month, 'joined' => $in($joined, $month), 'left' => $in($left, $month)];
        });
        $now = $members->count();
        $before = max(0, $now - $months->sum('joined') + $months->sum('left'));
        $total = $before;
        $months = $months->map(function (array $row) use (&$total) {
            $total = max(0, $total + $row['joined'] - $row['left']);

            return [...$row, 'total' => $total];
        });
        $average = ($now + $before) / 2;

        return [
            'months' => $months,
            'joined' => $months->sum('joined'),
            'left' => $months->sum('left'),
            // Of the average number of people in that time.
            'turnover' => $average > 0 ? round($months->sum('left') / $average * 100, 1) : 0,
        ];
    }

    /**
     * This month until yesterday, or today where a day of today already counts.
     *
     * @param  Collection<int, WorkspaceMember>  $members
     * @return array{here: Collection<int, int>, absent_days: int|float, late: int, overtime_minutes: int} `here` has user ids as keys
     */
    private function attendance(Workspace $workspace, Collection $members, string $today): array
    {
        $workspace->loadMissing('holidays');
        $from = substr($today, 0, 8).'01';
        $ids = $members->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $leave = $this->leave->between($workspace, $from, $today, $ids);
        $facts = $this->tally->days($workspace, $from, $today, $ids, $leave);
        $working = array_flip($this->schedule->workingDates($workspace, Carbon::parse($from), Carbon::parse($today)));
        $byPerson = $leave->groupBy('user_id');
        $absent = $members->sum(fn (WorkspaceMember $member) => array_sum($this->tally->absent(
            $working, $today, $member->created_at?->copy()->timezone($workspace->timezone)->toDateString(), $facts[$member->user_id] ?? [], $byPerson->get($member->user_id, collect()),
        )));
        $days = collect($facts)->flatten(1);

        return [
            'here' => collect($facts)->filter(fn (array $dates) => isset($dates[$today]))->map(fn () => 1),
            'absent_days' => $absent,
            'late' => $days->where('late', '>', 0)->count(),
            'overtime_minutes' => (int) $days->sum('overtime'),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function soon(Collection $rows): array
    {
        $within = fn (int $from, int $to) => $rows->whereBetween('days', [$from, $to])->count();

        return ['expired' => $rows->where('days', '<', 0)->count(), 'd30' => $within(0, 30), 'd60' => $within(31, 60), 'd90' => $within(61, 90)];
    }

    /** @return array<string, mixed>|null null before anything was approved this year */
    private function payrollCost(Workspace $workspace, int $year): ?array
    {
        $data = $this->payroll->year($workspace, $year);

        return $data['currency'] === null ? null : [
            'year' => $year,
            'currency' => $data['currency'],
            'cost' => $data['totals']['cost'],
            'months' => collect($data['months'])->map(fn (array $row) => ['month' => $row['month'], 'cost' => $row['cost']]),
        ];
    }
}
