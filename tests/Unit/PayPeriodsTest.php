<?php

namespace Tests\Unit;

use App\Support\PayPeriods;
use PHPUnit\Framework\TestCase;

class PayPeriodsTest extends TestCase
{
    public function test_a_month_can_start_on_any_day(): void
    {
        $calendar = new PayPeriods(PayPeriods::MONTHLY);
        $this->assertSame(['2027-02-01', '2027-02-28'], $calendar->around('2027-02-14'));
        $this->assertSame(['2027-03-01', '2027-03-31'], $calendar->after('2027-02-28'));

        $late = new PayPeriods(PayPeriods::MONTHLY, 26);
        $this->assertSame(['2026-12-26', '2027-01-25'], $late->around('2027-01-01'));
        $this->assertSame(['2027-01-26', '2027-02-25'], $late->after('2027-01-25'));
        $this->assertSame(['2027-02-26', '2027-03-25'], $late->around('2027-02-26'));
        // The last one that has ended, also on the first day of the next.
        $this->assertSame(['2026-11-26', '2026-12-25'], $late->before('2026-12-29'));
        $this->assertSame(['2026-11-26', '2026-12-25'], $late->before('2026-12-26'));
    }

    public function test_shorter_periods_follow_each_other_without_a_gap(): void
    {
        $this->assertSame([['2027-02-01', '2027-02-15'], ['2027-02-16', '2027-02-28']], (new PayPeriods(PayPeriods::TWICE_A_MONTH))->between('2027-02-03', '2027-02-28'));

        $weeks = new PayPeriods(PayPeriods::TWO_WEEKS, 1, '2027-01-04');
        $this->assertSame(['2027-01-04', '2027-01-17'], $weeks->around('2027-01-17'));
        $this->assertSame(['2027-01-18', '2027-01-31'], $weeks->after('2027-01-17'));
        // Before the day the company named.
        $this->assertSame(['2026-12-21', '2027-01-03'], $weeks->around('2027-01-03'));
    }
}
