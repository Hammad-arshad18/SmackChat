<?php

namespace Tests\Unit;

use App\Support\AmountInWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AmountInWordsTest extends TestCase
{
    #[DataProvider('amounts')]
    public function test_an_amount_is_written_as_on_a_voucher(int $amount, string $currency, string $words): void
    {
        $this->assertSame($words, AmountInWords::write($amount, $currency));
    }

    /** @return list<array{int, string, string}> */
    public static function amounts(): array
    {
        return [
            [12550, 'AED', 'AED one hundred twenty-five and 50/100 only'],
            [5, 'AED', 'AED zero and 05/100 only'],
            [100000, 'USD', 'USD one thousand only'],
            [1500, 'JPY', 'JPY one thousand five hundred only'],
            [12005, 'KWD', 'KWD twelve and 005/1000 only'],
            [9_999_999_99, 'AED', 'AED nine million nine hundred ninety-nine thousand nine hundred ninety-nine and 99/100 only'],
            [100_000_000_000, 'JPY', 'JPY one hundred billion only'],
        ];
    }
}
