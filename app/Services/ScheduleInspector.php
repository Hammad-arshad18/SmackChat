<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class ScheduleInspector
{
    public function describe(Workspace $workspace, CarbonInterface $moment): array
    {
        $local = Carbon::parse($moment)->timezone($workspace->timezone);
        $days = collect($workspace->work_days ?? [])->map(fn ($day) => (int) $day)->all();
        $holiday = $this->holidayOn($workspace, $local);
        $hours = $workspace->hoursOn($local->toDateString());
        $start = $this->clock($hours['work_start']);
        $end = $this->clock($hours['work_end']);
        $startAt = Carbon::parse($local->toDateString().' '.$start, $workspace->timezone);
        $endAt = Carbon::parse($local->toDateString().' '.$end, $workspace->timezone);
        $nonWorking = ! in_array($local->dayOfWeekIso, $days, true);
        $outside = $local->lt($startAt) || $local->gte($endAt);

        return [
            'date' => $local->toDateString(),
            'weekday' => $local->format('l'),
            'iso_day' => $local->dayOfWeekIso,
            'non_working_day' => $nonWorking,
            'holiday' => $holiday?->name,
            'outside_hours' => $outside && ! $nonWorking && $holiday === null,
            'work_start' => substr($start, 0, 5),
            'work_end' => substr($end, 0, 5),
            // Of the special hours that apply on this date.
            'hours_name' => $hours['name'],
            'timezone' => $workspace->timezone,
            'office_open' => ! $nonWorking && $holiday === null,
        ];
    }

    public function holidayOn(Workspace $workspace, CarbonInterface $local): ?Holiday
    {
        $holidays = $workspace->relationLoaded('holidays')
            ? $workspace->holidays
            : $workspace->holidays()->get();

        return $holidays->first(function (Holiday $holiday) use ($local) {
            $observed = $holiday->observed_on->copy();

            if ($holiday->repeats_yearly) {
                return $observed->month === $local->month && $observed->day === $local->day;
            }

            return $observed->toDateString() === $local->toDateString();
        });
    }

    public function workingDays(Workspace $workspace, CarbonInterface $start, CarbonInterface $end): int
    {
        return count($this->workingDates($workspace, $start, $end));
    }

    /**
     * Office days in the range: on the working week, and not a holiday.
     *
     * @return array<int, string>
     */
    public function workingDates(Workspace $workspace, CarbonInterface $start, CarbonInterface $end): array
    {
        $workspace->loadMissing('holidays');
        $days = collect($workspace->work_days ?? [])->map(fn ($day) => (int) $day)->all();
        $cursor = Carbon::parse($start->toDateString())->startOfDay();
        $last = Carbon::parse($end->toDateString())->startOfDay();
        $dates = [];

        while ($cursor->lte($last)) {
            if (in_array($cursor->dayOfWeekIso, $days, true) && $this->holidayOn($workspace, $cursor) === null) {
                $dates[] = $cursor->toDateString();
            }

            $cursor->addDay();
        }

        return $dates;
    }

    /**
     * What each date in the range is for the office: a day to work and how many minutes a full one has, a
     * day off, or a holiday.
     *
     * @return array<int, array{date: string, working: bool, holiday: ?string, minutes: int}>
     */
    public function calendar(Workspace $workspace, CarbonInterface $start, CarbonInterface $end): array
    {
        $workspace->loadMissing('holidays');
        $working = array_flip($this->workingDates($workspace, $start, $end));
        $dates = [];

        for ($day = Carbon::parse($start->toDateString()); $day->toDateString() <= $end->toDateString(); $day->addDay()) {
            $date = $day->toDateString();
            $dates[] = [
                'date' => $date,
                'working' => isset($working[$date]),
                'holiday' => $this->holidayOn($workspace, $day)?->name,
                'minutes' => $workspace->standardDayMinutes($date),
            ];
        }

        return $dates;
    }

    public function clock(string $value): string
    {
        $value = substr($value, 0, 8);

        return strlen($value) === 5 ? $value.':00' : $value;
    }
}
