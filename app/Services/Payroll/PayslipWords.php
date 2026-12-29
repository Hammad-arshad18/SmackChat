<?php

namespace App\Services\Payroll;

use App\Models\LeaveDay;
use App\Support\Duration;
use App\Support\Money;
use Illuminate\Support\Carbon;

/** What a line of a payslip says beside its amount, on paper and in Excel. The app has the same in lib/payroll.js. */
final class PayslipWords
{
    /** @param  array<string, mixed>  $line  the days a deduction is for: "3 Nov (1h 00m), 5 Nov" */
    public static function days(array $line): ?string
    {
        return implode(', ', array_map(fn (array $day) => Carbon::parse($day['date'])->format('j M').match (true) {
            isset($day['minutes']) => ' ('.Duration::label($day['minutes']).')',
            $day['units'] < LeaveDay::FULL => ' (half a day)',
            default => '',
        }, $line['days'] ?? [])) ?: null;
    }

    /** @param  array<string, mixed>  $line */
    public static function agreed(array $line, string $currency): ?string
    {
        return isset($line['agreed'])
            ? 'Agreed '.Carbon::parse($line['agreed']['on'])->format('j M Y').', instead of '.Money::format($line['agreed']['was'], $currency).': '.$line['agreed']['reason']
            : null;
    }

    /** @param  array<string, mixed>  $line */
    public static function details(array $line, string $currency): ?string
    {
        return implode('. ', array_filter([$line['how'] ?? null, self::days($line), self::agreed($line, $currency)])) ?: null;
    }
}
