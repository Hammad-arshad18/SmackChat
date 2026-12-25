<?php

namespace Tests\Unit;

use App\Support\LeaveLedger;
use PHPUnit\Framework\TestCase;

/** All amounts are half days. */
class LeaveLedgerTest extends TestCase
{
    public function test_unused_days_move_on_up_to_the_limit_and_not_from_before_the_first_year(): void
    {
        $ledger = $this->ledger(quota: 40, carry: 10, used: [2027 => 36, 2028 => 10]);

        $this->assertSame(0, $ledger->carried(2027));
        $this->assertSame(4, $ledger->carried(2028));
        $this->assertSame(34, $ledger->remaining(2028));
        $this->assertSame(10, $ledger->carried(2029));
        $this->assertSame(0, $ledger->carried(2026));
        $this->assertSame(40, $ledger->remaining(2026));
    }

    public function test_days_past_the_quota_are_unpaid_unless_the_approver_pays_for_them(): void
    {
        $days = ['2027-03-03' => 2, '2027-03-01' => 2, '2027-03-02' => 2];

        $this->assertSame(['2027-03-01' => 2, '2027-03-02' => 1, '2027-03-03' => 0], $this->ledger(quota: 3)->spend($days));

        $ledger = $this->ledger(quota: 3);
        $this->assertSame(6, array_sum($ledger->spend($days, payOver: true)));
        $this->assertSame(-3, $ledger->remaining(2027));
    }

    public function test_leave_over_new_year_draws_on_each_year_and_never_spends_a_day_twice(): void
    {
        // Two days left, and next year has only what is carried into it.
        $ledger = new LeaveLedger(fn (int $year) => $year === 2027 ? 4 : 0, fn () => 10, 2027);
        $paid = $ledger->spend(['2027-12-31' => 2, '2028-01-03' => 2, '2028-01-04' => 2]);

        $this->assertSame(['2027-12-31' => 2, '2028-01-03' => 2, '2028-01-04' => 0], $paid);
        // The day lent to January cannot be taken again in December.
        $this->assertSame(2, $ledger->remaining(2027));
        $this->assertSame(2, $ledger->lent(2027));
        $this->assertSame(0, $ledger->available(2027));
    }

    public function test_paying_past_next_years_quota_does_not_take_days_from_this_year(): void
    {
        $ledger = $this->ledger(quota: 10, carry: 0, used: [2028 => 30]);

        $this->assertSame(10, $ledger->available(2027));
    }

    public function test_leave_without_a_limit_is_always_paid_and_carries_nothing(): void
    {
        $ledger = $this->ledger(quota: null, carry: 10, used: [2027 => 200]);

        $this->assertNull($ledger->remaining(2027));
        $this->assertSame(0, $ledger->carried(2028));
        $this->assertSame(['2027-03-01' => 2], $ledger->spend(['2027-03-01' => 2]));
    }

    private function ledger(?int $quota, int $carry = 0, array $used = []): LeaveLedger
    {
        return new LeaveLedger(fn () => $quota, fn () => $carry, 2027, $used);
    }
}
