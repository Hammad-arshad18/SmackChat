<?php

namespace Tests\Unit;

use App\Services\Payroll\PayslipCalendar;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class PayslipCalendarTest extends TestCase
{
    public function test_a_period_across_two_months_starts_and_ends_on_its_own_days(): void
    {
        $calendar = $this->of([
            ['key' => 'late', 'days' => [['date' => '2026-12-01', 'minutes' => 21], ['date' => '2026-12-08', 'minutes' => 75]]],
            ['key' => 'early', 'days' => [['date' => '2026-12-08', 'minutes' => 30]]],
            ['key' => 'absence', 'days' => [['date' => '2026-12-14', 'units' => 1]]],
            ['key' => 'basic'],
        ], '2026-11-27', '2026-12-26');

        $this->assertSame('Day by day', $calendar['title']);
        $this->assertSame([null, null, null, null, '27 Nov', '28', '29'], array_map(fn (?array $day) => $day['label'] ?? null, $calendar['weeks'][0]));
        $this->assertNull($calendar['weeks'][4][6], 'The 27th is of the next one.');
        $this->assertSame(['label' => '1 Dec', 'kind' => 'late', 'words' => ['21m']], $calendar['weeks'][1][1]);
        // Two on one day say which is which.
        $this->assertSame(['30m early', '1h 15m late'], $calendar['weeks'][2][1]['words']);
        $this->assertSame(['½ Absent'], $calendar['weeks'][3][0]['words']);
        $this->assertSame(['early' => 'Left early', 'late' => 'Late', 'absence' => 'Absent'], $calendar['legend']);
    }

    public function test_there_is_none_without_a_day_to_show_or_for_many_months(): void
    {
        $late = [['key' => 'late', 'days' => [['date' => '2026-10-05', 'minutes' => 21]]]];
        $this->assertSame('Your October', $this->of($late, '2026-10-01', '2026-10-31')['title']);
        $this->assertCount(6, $this->of([['key' => 'late', 'days' => [['date' => '2026-08-31', 'minutes' => 5]]]], '2026-08-01', '2026-08-31')['weeks']);
        $this->assertNull($this->of([['key' => 'basic']], '2026-10-01', '2026-10-31'));
        $this->assertNull($this->of($late, '2026-10-01', '2026-12-15'));
    }

    private function of(array $lines, string $from, string $to): ?array
    {
        return PayslipCalendar::of($lines, Carbon::parse($from), Carbon::parse($to));
    }
}
