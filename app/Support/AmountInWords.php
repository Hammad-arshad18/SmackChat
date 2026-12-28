<?php

namespace App\Support;

/** An amount the way it is written on a voucher: AED one hundred twenty-five and 50/100 only. */
final class AmountInWords
{
    private const SMALL = [
        'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve',
        'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen',
    ];

    private const TENS = [2 => 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

    private const LARGE = [1_000_000_000 => 'billion', 1_000_000 => 'million', 1_000 => 'thousand', 100 => 'hundred'];

    /** @param  int  $amount  in the currency's smallest unit */
    public static function write(int $amount, string $currency): string
    {
        $unit = Money::unit($currency);
        $rest = $amount % $unit;
        $part = $rest === 0 ? '' : ' and '.str_pad((string) $rest, Money::decimals($currency), '0', STR_PAD_LEFT).'/'.$unit;

        return $currency.' '.self::number(intdiv($amount, $unit)).$part.' only';
    }

    private static function number(int $number): string
    {
        foreach (self::LARGE as $size => $name) {
            if ($number >= $size) {
                $rest = $number % $size;

                return self::number(intdiv($number, $size)).' '.$name.($rest === 0 ? '' : ' '.self::number($rest));
            }
        }
        if ($number < 20) {
            return self::SMALL[$number];
        }

        return self::TENS[intdiv($number, 10)].($number % 10 === 0 ? '' : '-'.self::SMALL[$number % 10]);
    }
}
