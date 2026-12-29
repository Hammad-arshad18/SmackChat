<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** The periods of a pay schedule. All dates are `YYYY-MM-DD`, both ends included. */
final readonly class PayPeriods
{
    public const MONTHLY = 'monthly';

    public const TWICE_A_MONTH = 'twice_a_month';

    public const TWO_WEEKS = 'two_weeks';

    public const WEEKLY = 'weekly';

    /** What share of a month one period is: parts, of how many. */
    private const SHARES = [
        self::MONTHLY => [1, 1],
        self::TWICE_A_MONTH => [1, 2],
        self::TWO_WEEKS => [6, 13],
        self::WEEKLY => [3, 13],
    ];

    public const ALL = [self::MONTHLY, self::TWICE_A_MONTH, self::TWO_WEEKS, self::WEEKLY];

    public function __construct(public string $frequency, private int $startDay = 1, private ?string $anchor = null) {}

    /** @return array{int, int} */
    public static function share(string $frequency): array
    {
        return self::SHARES[$frequency];
    }

    /** @return array{string, string} the period this date is in */
    public function around(string $date): array
    {
        $day = Carbon::parse($date);

        if ($this->frequency === self::MONTHLY) {
            // The 31st of a schedule that starts there does not exist every month, so days stop at 28.
            $from = $day->copy()->startOfMonth()->addDays($this->startDay - 1);
            if ($from->gt($day)) {
                $from = $day->copy()->startOfMonth()->subMonthNoOverflow()->addDays($this->startDay - 1);
            }

            return [$from->toDateString(), $from->copy()->addMonthNoOverflow()->subDay()->toDateString()];
        }

        if ($this->frequency === self::TWICE_A_MONTH) {
            return $day->day <= 15
                ? [$day->copy()->startOfMonth()->toDateString(), $day->copy()->startOfMonth()->addDays(14)->toDateString()]
                : [$day->copy()->startOfMonth()->addDays(15)->toDateString(), $day->copy()->endOfMonth()->toDateString()];
        }

        $length = $this->frequency === self::WEEKLY ? 7 : 14;
        $anchor = Carbon::parse($this->anchor ?? '2024-01-01');
        $since = (int) $anchor->diffInDays($day, false);
        $from = $anchor->addDays((int) floor($since / $length) * $length);

        return [$from->toDateString(), $from->copy()->addDays($length - 1)->toDateString()];
    }

    /** @return array{string, string} */
    public function after(string $to): array
    {
        return $this->around(Carbon::parse($to)->addDay()->toDateString());
    }

    /** @return array{string, string} the last period that ended before this date */
    public function before(string $date): array
    {
        return $this->around(Carbon::parse($this->around($date)[0])->subDay()->toDateString());
    }

    /** @return list<array{string, string}> the periods that touch these dates */
    public function between(string $from, string $to): array
    {
        $periods = [];
        for ($period = $this->around($from); $period[0] <= $to; $period = $this->after($period[1])) {
            $periods[] = $period;
        }

        return $periods;
    }
}
