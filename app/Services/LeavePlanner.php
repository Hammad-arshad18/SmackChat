<?php

namespace App\Services;

use App\Models\LeaveDay;
use App\Models\LeaveType;
use App\Models\Workspace;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;

/** Which dates of a request count as leave. */
class LeavePlanner
{
    public function __construct(private ScheduleInspector $schedule) {}

    /** @return array<string, int> date => half days */
    public function days(Workspace $workspace, LeaveType $type, CarbonInterface $start, CarbonInterface $end, ?string $half): array
    {
        $dates = $type->counting === LeaveType::CALENDAR
            ? collect(CarbonPeriod::create($start->toDateString(), $end->toDateString()))->map(fn (CarbonInterface $date) => $date->toDateString())->all()
            : $this->schedule->workingDates($workspace, $start, $end);

        return array_fill_keys($dates, $half ? LeaveDay::HALF : LeaveDay::FULL);
    }
}
