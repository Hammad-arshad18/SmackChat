<?php

namespace App\Services\Payroll;

use App\Models\LeaveDay;
use App\Support\Duration;
use App\Support\Money;
use Illuminate\Support\Carbon;

/** What a line of a payslip says beside its amount, on paper and in Excel. The app has the same in lib/payroll.js. */
final class PayslipWords
{
    /** So many dates still fit beside the amount. */
    private const BESIDE = 3;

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

    /**
     * Beside the amount on paper. More than a few dates would be a block of text there: they have a table of
     * their own further down.
     *
     * @param  array<string, mixed>  $line
     */
    public static function details(array $line, string $currency): ?string
    {
        $what = match (true) {
            ($line['days'] ?? []) === [] => $line['how'] ?? null,
            self::hasTable($line) => self::summary($line),
            default => self::days($line),
        };

        return implode('. ', array_filter([$what, self::agreed($line, $currency)])) ?: null;
    }

    /** @param  array<string, mixed>  $line */
    public static function hasTable(array $line): bool
    {
        return count($line['days'] ?? []) > self::BESIDE;
    }

    /** @param  array<string, mixed>  $line  all of its days: "20 days, 13h 2m" */
    public static function summary(array $line): string
    {
        $minutes = array_sum(array_column($line['days'], 'minutes'));
        $count = $minutes > 0 ? count($line['days']) : array_sum(array_column($line['days'], 'units')) / LeaveDay::FULL;

        return $count.($count === 1 ? ' day' : ' days').($minutes > 0 ? ', '.Duration::label($minutes) : '');
    }

    /**
     * The dates in columns that are read downwards, row by row for a table.
     *
     * @param  array<string, mixed>  $line
     * @return list<list<array{date: string, amount: string}|null>>
     */
    public static function table(array $line, int $columns): array
    {
        $cells = array_map(fn (array $day) => [
            'date' => Carbon::parse($day['date'])->format('D j M'),
            'amount' => isset($day['minutes']) ? Duration::label($day['minutes']) : ($day['units'] < LeaveDay::FULL ? 'Half day' : ''),
        ], $line['days']);
        $rows = (int) ceil(count($cells) / $columns);

        return array_map(fn (int $row) => array_map(fn (int $column) => $cells[$column * $rows + $row] ?? null, range(0, $columns - 1)), range(0, $rows - 1));
    }
}
