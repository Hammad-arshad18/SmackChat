<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AttendanceCalculator
{
    /**
     * @param  Collection<int, object{type: string, happened_at: CarbonInterface|string}>  $events
     * @return array{work_minutes: int, break_minutes: int}
     */
    public function summarize(Collection $events, CarbonInterface $checkOut): array
    {
        $work = 0;
        $break = 0;
        $openWork = null;
        $openBreak = null;

        // Reading a date from an event is the slow part of a team's month, so it is done once each.
        $moments = $events
            ->map(fn ($event) => ['type' => $event->type, 'at' => $this->milliseconds($event->happened_at)])
            ->sortBy(fn (array $moment) => intdiv($moment['at'], 1000));

        foreach ($moments as ['type' => $type, 'at' => $at]) {
            if ($type === 'check_in') {
                $openWork = $at;
                $openBreak = null;
            } elseif ($type === 'break_in' && $openWork) {
                $work += $this->minutesBetween($openWork, $at);
                $openWork = null;
                $openBreak = $at;
            } elseif ($type === 'break_out' && $openBreak) {
                $break += $this->minutesBetween($openBreak, $at);
                $openBreak = null;
                $openWork = $at;
            } elseif ($type === 'check_out') {
                if ($openBreak) {
                    $break += $this->minutesBetween($openBreak, $at);
                    $openBreak = null;
                } elseif ($openWork) {
                    $work += $this->minutesBetween($openWork, $at);
                    $openWork = null;
                }
            }
        }

        $end = $this->milliseconds($checkOut);

        if ($openBreak) {
            $break += $this->minutesBetween($openBreak, $end);
        } elseif ($openWork) {
            $work += $this->minutesBetween($openWork, $end);
        }

        return [
            'work_minutes' => $work,
            'break_minutes' => $break,
        ];
    }

    /**
     * Breaks are already out of $workMinutes. Time past a standard day is overtime.
     * On off days (outside the working week or a holiday), all worked time is overtime.
     *
     * @return array{regular_minutes: int, overtime_minutes: int}
     */
    public function portions(int $workMinutes, int $standardMinutes = 480, bool $offDay = false): array
    {
        $worked = max($workMinutes, 0);

        if ($offDay) {
            return [
                'regular_minutes' => 0,
                'overtime_minutes' => $worked,
            ];
        }

        $regular = min($worked, max($standardMinutes, 0));

        return [
            'regular_minutes' => $regular,
            'overtime_minutes' => $worked - $regular,
        ];
    }

    private function minutesBetween(int $start, int $end): int
    {
        return $end > $start ? intdiv($end - $start, 60000) : 0;
    }

    private function milliseconds(CarbonInterface|string $moment): int
    {
        return ($moment instanceof CarbonInterface ? $moment : Carbon::parse($moment))->getTimestampMs();
    }
}
