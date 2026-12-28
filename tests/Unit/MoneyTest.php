<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_amounts_follow_the_decimals_of_their_currency(): void
    {
        $this->assertSame('USD 1,234.50', Money::format(123450, 'USD'));
        $this->assertSame('JPY 1,235', Money::format(1235, 'JPY'));
        $this->assertSame('KWD 1.235', Money::format(1235, 'KWD'));
        $this->assertSame(1.235, Money::decimal(1235, 'KWD'));
    }

    public function test_a_share_is_rounded_to_the_nearest_unit_both_ways(): void
    {
        $this->assertSame(33, Money::share(100, 1, 3));
        $this->assertSame(67, Money::share(100, 2, 3));
        $this->assertSame(1, Money::share(1, 1, 2));
        $this->assertSame(-1, Money::share(-1, 1, 2));
        $this->assertSame(0, Money::share(100, 1, 0));
        // The largest amount for a month of minutes at ten times the rate does not overflow.
        $this->assertSame(Money::MAX * 10, Money::share(Money::MAX, 44_640 * 1000, 44_640 * 100));
    }

    public function test_percentages_and_conversion(): void
    {
        $this->assertSame(1235, Money::percent(10_000, 12.345));
        // One dollar is 3.6725 dirham.
        $this->assertSame(367_250, Money::convert(100_000, 'USD', 'AED', 3.6725));
        // One dinar is 3.25 dollars: three decimals to two.
        $this->assertSame(325, Money::convert(1000, 'KWD', 'USD', 3.25));
        $this->assertSame(500, Money::convert(500, 'USD', 'USD', 9));
    }
}
