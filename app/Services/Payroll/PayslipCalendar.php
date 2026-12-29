<?php

namespace App\Services\Payroll;

use App\Models\LeaveDay;
use App\Support\Duration;
use Illuminate\Support\Carbon;

/** The days of a pay period as a calendar, with what was taken off for each: late, early, absent, unpaid leave. */
final class PayslipCalendar
{
    /** The key of a deduction, and what it is called under the calendar. The last one of a day gives it its colour. */
    private const KINDS = ['early' => 'Left early', 'late' => 'Late', 'unpaid-leave' => 'Unpaid leave', 'absence' => 'Absent'];

    /** A final settlement can cover many months. That is a list, not a calendar. */
    private const MOST_WEEKS = 6;

    /**
     * @param  iterable<array<string, mixed>>  $lines  of a payslip
     * @return array{title: string, weeks: list<list<array{label: string, kind: ?string, words: list<string>}|null>>, legend: array<string, string>}|null
     *                                                                                                                                                    null when there is nothing to show, or too much
     */
    public static function of(iterable $lines, Carbon $from, Carbon $to): ?array
    {
        $marks = [];
        $legend = [];
        $lines = collect($lines)->keyBy('key');
        foreach (self::KINDS as $kind => $name) {
            foreach ($lines[$kind]['days'] ?? [] as $day) {
                $marks[$day['date']][$kind] = $day;
                $legend[$kind] = $name;
            }
        }

        $first = $from->copy()->startOfWeek(Carbon::MONDAY);
        $weeks = intdiv((int) $first->diffInDays($to), 7) + 1;
        if ($marks === [] || $weeks > self::MOST_WEEKS) {
            return null;
        }

        $days = array_map(function (int $offset) use ($first, $from, $to, $marks) {
            $day = $first->copy()->addDays($offset);
            if ($day->lt($from->copy()->startOfDay()) || $day->gt($to->copy()->endOfDay())) {
                return null;
            }
            $mine = $marks[$day->toDateString()] ?? [];

            return [
                // The month where one begins, or nobody knows which days these are.
                'label' => $day->isSameDay($from) || $day->day === 1 ? $day->format('j M') : (string) $day->day,
                'kind' => array_key_last($mine),
                'words' => array_values(array_map(fn (string $kind) => self::words($kind, $mine[$kind], count($mine) > 1), array_keys($mine))),
            ];
        }, range(0, $weeks * 7 - 1));

        return [
            'title' => $from->day === 1 && $to->isSameDay($from->copy()->endOfMonth()) ? 'Your '.$from->format('F') : 'Day by day',
            'weeks' => array_chunk($days, 7),
            'legend' => $legend,
        ];
    }

    /** @param  array<string, mixed>  $day */
    private static function words(string $kind, array $day, bool $more): string
    {
        if (isset($day['minutes'])) {
            // Alone, its colour says which of the two it is.
            return Duration::label($day['minutes']).($more ? ' '.$kind : '');
        }

        return ($day['units'] < LeaveDay::FULL ? '½ ' : '').($kind === 'absence' ? 'Absent' : 'Unpaid');
    }
}
