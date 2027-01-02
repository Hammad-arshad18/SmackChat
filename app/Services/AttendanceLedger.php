<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\LeaveDay;
use App\Models\User;
use App\Models\Workspace;
use App\Support\LedgerFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Attendance days of many people: one page of them, or what they add up to. */
class AttendanceLedger
{
    /** Days read at a time when all of them have to be added up. */
    private const CHUNK = 500;

    public function __construct(private AttendanceService $attendance, private LeaveCalendar $leave) {}

    public function days(Workspace $workspace, LedgerFilter $filter): Builder
    {
        return AttendanceDay::query()
            ->with(['user', 'events', 'workspace', 'office.connector'])
            ->where('workspace_id', $workspace->id)
            ->where('work_date', '>=', $filter->from->toDateString())
            ->where('work_date', '<', $filter->to->copy()->addDay()->toDateString())
            ->when($filter->people !== null, fn (Builder $query) => $query->whereIn('user_id', $filter->people))
            ->when($filter->status, fn (Builder $query, string $status) => match ($status) {
                'missing_checkout', 'needs_review' => $query->where($status, true),
                // A day with one of those marks is stored as completed, and no list calls it that.
                'completed' => $query->where('status', $status)->where('missing_checkout', false)->where('needs_review', false),
                default => $query->where('status', $status),
            });
    }

    /**
     * One page, newest day first unless asked otherwise.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function page(Workspace $workspace, LedgerFilter $filter, string $sort, string $direction, int $page, int $perPage): array
    {
        $query = $this->days($workspace, $filter);
        $total = (clone $query)->count();
        // Someone deleted or filtered away the last page: show the one that is there now.
        $page = max(1, min($page, (int) ceil($total / $perPage)));

        if (in_array($sort, ['worked', 'overtime'], true)) {
            $ids = $this->idsBy($workspace, $filter, $sort, $direction)->forPage($page, $perPage)->values();
            $order = $ids->flip();
            $rows = $query->whereIn('id', $ids)->get()->sortBy(fn (AttendanceDay $day) => $order[$day->id])->values();
        } else {
            $rows = $query
                ->when($sort === 'person', fn (Builder $named) => $named->orderBy(User::query()->select('name')->whereColumn('users.id', 'attendance_days.user_id'), $direction))
                ->orderBy('work_date', $sort === 'date' ? $direction : 'desc')
                ->orderBy('user_id')
                ->forPage($page, $perPage)
                ->get();
        }

        return [
            'rows' => $this->attendance->listDays($rows, $rows->isEmpty() ? collect() : $this->leave->between(
                $workspace,
                $rows->min('work_date')->toDateString(),
                $rows->max('work_date')->toDateString(),
                $rows->pluck('user_id')->unique()->values()->all(),
            )),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * What the days add up to: for each person, for each date, and altogether.
     *
     * @return array<string, mixed>
     */
    public function summary(Workspace $workspace, LedgerFilter $filter): array
    {
        $leave = $this->leaveFor($workspace, $filter);
        $people = [];
        $dates = [];
        $full = ['days' => 0, 'minutes' => 0];

        $this->each($workspace, $filter, $leave, function (array $figures) use (&$people, &$dates, &$full) {
            $day = $figures['day'];
            $date = $day->work_date->toDateString();
            $present = $figures['worked'] > 0 || in_array($day->status, ['open', 'on_break'], true);

            $people[$day->user_id] ??= $this->person($day->user_id, $day->user);
            $people[$day->user_id]['days'] += $present ? 1 : 0;
            $people[$day->user_id]['worked'] += $figures['worked'];
            $people[$day->user_id]['overtime'] += $figures['overtime'];
            $people[$day->user_id]['breaks'] += $figures['breaks'];

            $dates[$date] ??= ['date' => $date, 'people' => 0, 'worked' => 0, 'short' => 0];
            $dates[$date]['people'] += $present ? 1 : 0;
            $dates[$date]['worked'] += $figures['worked'];
            $dates[$date]['short'] += $figures['short'] > 0 ? 1 : 0;

            if ($figures['full_workday']) {
                $full['days']++;
                $full['minutes'] += $figures['worked'];
            }
        });

        // With a status chosen the list is about those days. Otherwise someone who was only on leave belongs in it.
        $names = User::query()->whereKey($leave->pluck('user_id')->unique()->diff(array_keys($people)))->get()->keyBy('id');
        foreach ($leave as $off) {
            if (! isset($people[$off->user_id]) && $filter->status) {
                continue;
            }
            $people[$off->user_id] ??= $this->person($off->user_id, $names->get($off->user_id));
            $people[$off->user_id]['leave'] += $off->units / LeaveDay::FULL;
        }

        $people = collect($people)->sortBy(fn (array $person) => mb_strtolower($person['user_name']))->values();
        ksort($dates);

        return [
            'people' => $people,
            'dates' => array_values($dates),
            'leave' => $leave,
            'totals' => [
                'worked' => $people->sum('worked'),
                'overtime' => $people->sum('overtime'),
                'breaks' => $people->sum('breaks'),
                'leave' => $people->sum('leave'),
                'dates' => count(array_filter($dates, fn (array $date) => $date['people'] > 0)),
                'average' => $full['days'] ? (int) round($full['minutes'] / $full['days']) : 0,
            ],
        ];
    }

    /** @return Collection<int, int> */
    private function idsBy(Workspace $workspace, LedgerFilter $filter, string $figure, string $direction): Collection
    {
        $all = [];
        $this->each($workspace, $filter, $this->leaveFor($workspace, $filter), function (array $figures) use (&$all, $figure) {
            $all[] = [$figures[$figure], $figures['day']->work_date->toDateString(), $figures['day']->id];
        });
        usort($all, fn (array $a, array $b) => ($direction === 'asc' ? $a[0] <=> $b[0] : $b[0] <=> $a[0]) ?: $b[1] <=> $a[1] ?: $a[2] <=> $b[2]);

        return collect($all)->pluck(2);
    }

    /** @param  Collection<int, LeaveDay>  $leave */
    private function each(Workspace $workspace, LedgerFilter $filter, Collection $leave, callable $use): void
    {
        $this->days($workspace, $filter)->chunkById(self::CHUNK, fn (Collection $days) => $this->attendance->figures($days, $leave)->each($use));
    }

    /** @return Collection<int, LeaveDay> */
    private function leaveFor(Workspace $workspace, LedgerFilter $filter): Collection
    {
        return $this->leave->between($workspace, $filter->from->toDateString(), $filter->to->toDateString(), $filter->people);
    }

    /** @return array<string, mixed> */
    private function person(int $id, ?User $user): array
    {
        return [
            'user_id' => $id,
            'user_name' => $user?->name ?? 'Former teammate',
            'user_email' => $user?->email,
            'days' => 0,
            'worked' => 0,
            'overtime' => 0,
            'breaks' => 0,
            'leave' => 0,
        ];
    }
}
