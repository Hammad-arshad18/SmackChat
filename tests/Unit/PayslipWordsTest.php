<?php

namespace Tests\Unit;

use App\Services\Payroll\PayslipWords;
use PHPUnit\Framework\TestCase;

class PayslipWordsTest extends TestCase
{
    public function test_a_few_dates_stand_beside_the_amount_and_many_in_a_table(): void
    {
        $late = fn (int $count) => ['how' => '9 h', 'days' => array_map(fn (int $day) => ['date' => sprintf('2026-12-%02d', $day), 'minutes' => 30], range(1, $count))];
        $this->assertSame('1 Dec (30m), 2 Dec (30m)', PayslipWords::details($late(2), 'USD'));
        $this->assertSame('10 days, 5h', PayslipWords::details($late(10), 'USD'));
        $this->assertFalse(PayslipWords::hasTable($late(3)));

        // Read downwards: ten dates in four columns are three rows, and the last column is shorter.
        $rows = PayslipWords::table($late(10), 4);
        $this->assertSame(['Tue 1 Dec', 'Fri 4 Dec', 'Mon 7 Dec', 'Thu 10 Dec'], array_column($rows[0], 'date'));
        $this->assertCount(3, $rows);
        $this->assertNull($rows[1][3]);
        $this->assertSame(10, count(array_filter(array_merge(...$rows))));

        $away = ['how' => '2.5 days', 'days' => [['date' => '2026-12-01', 'units' => 2], ['date' => '2026-12-02', 'units' => 1], ['date' => '2026-12-03', 'units' => 2]]];
        $this->assertSame('2.5 days', PayslipWords::summary($away));
        $this->assertSame('1 Dec, 2 Dec (half a day), 3 Dec', PayslipWords::details($away, 'USD'));
        $this->assertSame('5% of 100', PayslipWords::details(['how' => '5% of 100'], 'USD'));
    }
}
