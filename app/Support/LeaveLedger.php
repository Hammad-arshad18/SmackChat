<?php

namespace App\Support;

/**
 * One person's account for one leave type, in half days. Pure arithmetic: the
 * quotas and what was used come in, so nothing is stored that could go stale.
 *
 * A calendar year is a leave year. Unused days move to the next year up to a
 * limit, starting with those of $firstYear.
 */
class LeaveLedger
{
    /**
     * @param  \Closure(int): ?int  $quota  half days in a year, null for no limit
     * @param  \Closure(int): int  $carryLimit  most half days that may move into a year
     * @param  array<int, int>  $used  year => paid half days
     */
    public function __construct(
        private \Closure $quota,
        private \Closure $carryLimit,
        private int $firstYear,
        private array $used = [],
    ) {}

    public function quota(int $year): ?int
    {
        return ($this->quota)($year);
    }

    public function used(int $year): int
    {
        return $this->used[$year] ?? 0;
    }

    public function carried(int $year): int
    {
        $carried = 0;

        for ($next = $this->firstYear + 1; $next <= $year; $next++) {
            $quota = $this->quota($next - 1);
            $carried = $quota === null ? 0 : min(($this->carryLimit)($next), max(0, $quota + $carried - $this->used($next - 1)));
        }

        return $carried;
    }

    /** Null for no limit. Below zero when an approver paid for more than there was. */
    public function remaining(int $year): ?int
    {
        $quota = $this->quota($year);

        return $quota === null ? null : $quota + $this->carried($year) - $this->used($year);
    }

    /** Days of this year that leave already approved for next year counts on carrying over. */
    public function lent(int $year): int
    {
        $next = $this->quota($year + 1);

        return $next === null ? 0 : min($this->carried($year + 1), max(0, $this->used($year + 1) - $next));
    }

    /** What can still be paid for in a year. */
    public function available(int $year): ?int
    {
        $remaining = $this->remaining($year);

        return $remaining === null ? null : max(0, $remaining - $this->lent($year));
    }

    /**
     * Pays for days in date order, each from its own year.
     *
     * @param  array<string, int>  $days  date => half days
     * @param  bool  $payOver  also pay for what the quota does not cover
     * @return array<string, int> date => paid half days
     */
    public function spend(array $days, bool $payOver = false): array
    {
        ksort($days);
        $paid = [];

        foreach ($days as $date => $units) {
            $year = (int) substr($date, 0, 4);
            $available = $this->available($year);
            $paid[$date] = $payOver || $available === null ? $units : min($units, $available);
            $this->used[$year] = $this->used($year) + $paid[$date];
        }

        return $paid;
    }
}
