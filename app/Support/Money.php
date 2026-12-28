<?php

namespace App\Support;

/** Money is a whole number of the currency's smallest unit everywhere, so nothing is lost in between. */
final class Money
{
    /** The largest amount taken, so that an amount times minutes times a rate still fits. */
    public const MAX = 100_000_000_000;

    /** resources/js/lib/payroll.js has the same two lists; change both. */
    private const NO_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    private const THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public static function decimals(string $currency): int
    {
        return match (true) {
            in_array($currency, self::NO_DECIMALS, true) => 0,
            in_array($currency, self::THREE_DECIMALS, true) => 3,
            default => 2,
        };
    }

    /** One whole unit: 100 for dollars, 1 for yen. */
    public static function unit(string $currency): int
    {
        return 10 ** self::decimals($currency);
    }

    /** `amount × part ÷ of`, rounded to the nearest unit, halves away from zero. */
    public static function share(int $amount, int $part, int $of): int
    {
        if ($of === 0) {
            return 0;
        }
        $product = $amount * $part;
        $sign = ($product < 0) === ($of < 0) ? 1 : -1;
        $product = abs($product);
        $of = abs($of);

        return $sign * (intdiv($product, $of) + (($product % $of) * 2 >= $of ? 1 : 0));
    }

    /** @param  int|float|string  $percent  up to three decimals */
    public static function percent(int $amount, int|float|string $percent): int
    {
        return self::share($amount, (int) round((float) $percent * 1000), 100_000);
    }

    /** @param  float  $rate  what one unit of `$from` is worth in `$to` */
    public static function convert(int $amount, string $from, string $to, float $rate): int
    {
        return $from === $to ? $amount : (int) round($amount / self::unit($from) * $rate * self::unit($to));
    }

    /** For a file or a sheet: 1234.5 */
    public static function decimal(int $amount, string $currency): float
    {
        return round($amount / self::unit($currency), self::decimals($currency));
    }

    public static function format(int $amount, string $currency): string
    {
        return $currency.' '.number_format($amount / self::unit($currency), self::decimals($currency));
    }
}
