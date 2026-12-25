<?php

namespace App\Services;

use App\Models\LeaveDay;
use App\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who is on approved leave on which day. Attendance asks here each time and
 * never keeps a copy, so approving or cancelling old leave needs no repair.
 */
class LeaveCalendar
{
    /**
     * @param  int|list<int>|null  $userId  one person, some, or everyone
     * @return Collection<int, LeaveDay>
     */
    public function between(Workspace $workspace, string $from, string $to, int|array|null $userId = null): Collection
    {
        return LeaveDay::query()
            ->with(['type:id,name', 'request:id,half,end_date'])
            ->where('workspace_id', $workspace->id)
            // Not whereDate(): every open tab asks who is away, and that would skip the index.
            ->where('date', '>=', $from)
            ->where('date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->when($userId !== null, fn (Builder $query) => $query->whereIn('user_id', (array) $userId))
            ->orderBy('date')
            ->get();
    }

    public static function key(int $userId, CarbonInterface $date): string
    {
        return $userId.'|'.$date->toDateString();
    }

    /**
     * What coworkers may know: the type, which half, and the last day. Never the reason or the pay.
     *
     * @return Collection<int, array{type: string, half: ?string, until: string}> by user id
     */
    public function awayToday(Workspace $workspace): Collection
    {
        $today = now()->timezone($workspace->timezone)->toDateString();

        return $this->between($workspace, $today, $today)->mapWithKeys(fn (LeaveDay $day) => [$day->user_id => [
            'type' => $day->type->name,
            'half' => $day->request->half,
            'until' => $day->request->end_date->toDateString(),
        ]]);
    }

    /**
     * The hours the schedule asks of someone, without their leave.
     *
     * @param  array<int, string>  $workingDates
     * @param  Collection<int, LeaveDay>  $leave  theirs
     */
    public function expectedMinutes(Workspace $workspace, array $workingDates, Collection $leave): int
    {
        $standard = $workspace->standardDayMinutes();
        $units = $leave->mapWithKeys(fn (LeaveDay $day) => [$day->date->toDateString() => $day->units]);

        return array_sum(array_map(fn (string $date) => LeaveDay::minutesLeft($standard, $units[$date] ?? 0), $workingDates));
    }
}
