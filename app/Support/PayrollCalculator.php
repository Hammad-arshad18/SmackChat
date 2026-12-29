<?php

namespace App\Support;

use App\Models\PayItem;

/**
 * Works out one payslip. It knows nothing but what it is given: no database, no clock, no person.
 *
 * In this order: basic pay and what time takes off it, earnings, deductions before tax, tax and
 * deductions after it, expenses, then loans. All amounts are in the currency the person is paid
 * in; what the company set in its main currency is converted with the payroll's rate.
 *
 * Kinds of a line: `earning`, `reduction` (time not worked), `deduction`, `employer`, `expense`,
 * `advance` (a loan handed over), `repayment` and `rounding`.
 *
 * A deduction can have `days` (the dates it is for) and `agreed`: a smaller amount than the rules make,
 * with what it would have been. Tax and everything after it are worked out with the smaller one.
 */
final class PayrollCalculator
{
    /** Time is counted in half days, like leave. */
    private const HALVES = 2;

    /** @var list<array<string, mixed>> */
    private array $lines = [];

    private int $basic = 0;

    /** What a full month of the terms that apply last is worth, basic and with the earnings counted in rates. */
    private int $month = 0;

    private int $countedMonth = 0;

    private int $untaxed = 0;

    /**
     * @param  array<string, mixed>  $in  currency, main, rate (one unit of currency in main), frequency, kind, rules,
     *                                    standard (minutes of a day), segments, items, entries, expenses, loans,
     *                                    earns_overtime, follows_attendance, leaving, agreed (by the key of a line)
     */
    private function __construct(private array $in) {}

    /**
     * @param  array<string, mixed>  $in
     * @return array{lines: list<array<string, mixed>>, totals: array<string, int>}
     */
    public static function run(array $in): array
    {
        return (new self($in))->work();
    }

    /**
     * Whether a smaller amount can be agreed on: time not worked, fixed deductions, what was added by hand
     * and loan installments. Not a tax or a contribution, which is a share of the pay.
     *
     * @param  array<string, mixed>  $line
     * @param  list<array<string, mixed>>  $items  the pay items it was worked out with
     */
    public static function canAgree(array $line, array $items): bool
    {
        return match ($line['kind']) {
            'reduction', 'repayment' => true,
            'deduction' => str_starts_with($line['key'], 'entry-')
                || in_array(array_column($items, 'method', 'id')[(int) substr($line['key'], 5)] ?? null, ['fixed', 'rate'], true),
            default => false,
        };
    }

    /** @return array{lines: list<array<string, mixed>>, totals: array<string, int>} */
    private function work(): array
    {
        $rules = $this->in['rules'];

        foreach ($this->in['segments'] as $index => $segment) {
            $this->segment($segment, $index === count($this->in['segments']) - 1);
        }
        // Only now: a raise makes the same line in two parts.
        $this->lines = array_map(fn (array $line) => $line['kind'] === 'reduction' ? $this->agree($line) : $line, $this->lines);
        $this->leaving();
        $this->items(PayItem::EARNING);
        $this->entries('earning');

        $earned = $this->sum('earning');
        $gross = $earned - $this->sum('reduction');
        $this->items(PayItem::DEDUCTION, before: true, gross: $gross);
        $this->entries('deduction', before: true);
        $taxable = max(0, $gross - $this->untaxed - $this->sum('deduction'));
        $this->items(PayItem::DEDUCTION, before: false, gross: $gross, taxable: $taxable);
        $this->entries('deduction', before: false);
        $this->items(PayItem::EMPLOYER, gross: $gross, taxable: $taxable);

        foreach ($this->in['expenses'] ?? [] as $expense) {
            $this->line('expense', 'expense-'.$expense['id'], $expense['label'], $expense['amount'], $expense['how'] ?? null);
        }

        $net = $gross - $this->sum('deduction') + $this->sum('expense');
        $net = $this->loans($net);

        if ($rules['round_net'] && $net > 0) {
            $unit = Money::unit($this->in['currency']);
            $rounded = Money::share($net, 1, $unit) * $unit;
            $this->line('rounding', 'rounding', 'Rounding', $rounded - $net);
            $net = $rounded;
        }

        $employer = $this->sum('employer');

        return [
            'lines' => $this->lines,
            'totals' => [
                'basic' => $this->basic,
                'earnings' => $earned,
                'reductions' => $this->sum('reduction'),
                'gross' => $gross,
                'taxable' => $taxable,
                'deductions' => $this->sum('deduction'),
                'expenses' => $this->sum('expense'),
                'advances' => $this->sum('advance'),
                'repaid' => $this->sum('repayment'),
                'employer' => $employer,
                'cost' => $gross + $employer,
                'net' => $net,
            ],
        ];
    }

    // ---- basic pay and time ------------------------------------------------------------------

    /** @param  array<string, mixed>  $segment  days with the same terms, inside one period */
    private function segment(array $segment, bool $last): void
    {
        [$part, $of] = $this->share($segment);
        $time = $segment['time'];
        $basis = $segment['basis'];
        $amount = $segment['amount'];
        $standard = max(1, $this->in['standard']);
        $overtime = $this->in['rules']['overtime'] && $this->in['earns_overtime'];

        if ($basis === 'monthly') {
            $counted = $amount + $this->countedEarnings();
            $pay = Money::share($this->ofMonth($amount), $part, $of);
            $this->merge('earning', 'basic', 'Basic pay', $pay, $part === $of ? null : $this->number($part).' of '.$this->number($of).' days');
            $this->timeOff($segment, $counted, Money::share($this->ofMonth($counted), $part, $of));
        } elseif ($basis === 'daily') {
            $counted = $amount;
            $units = $time['present_units'] + $time['paid_leave_units'] + ($overtime ? 0 : $time['off_units']) + ($this->in['rules']['holidays_paid'] ? $time['holiday_units'] : 0);
            $pay = Money::share($amount, $units, self::HALVES);
            $this->merge('earning', 'basic', 'Basic pay', $pay, $this->days($units).' at '.$this->money($amount));
            $this->punctuality($time, $amount, $standard, $pay);
        } else {
            $counted = $amount;
            $extra = array_sum($time['overtime']);
            // A day off is worth the hours the office had on it, which special hours can make fewer.
            $away = ($time['paid_leave_minutes'] ?? intdiv($standard * $time['paid_leave_units'], self::HALVES))
                + ($this->in['rules']['holidays_paid'] ? $time['holiday_minutes'] ?? intdiv($standard * $time['holiday_units'], self::HALVES) : 0);
            $minutes = max(0, $time['regular_minutes'] - ($this->in['rules']['machine_break'] ? $time['missing_break'] : 0))
                + ($overtime ? 0 : $extra)
                + $away;
            $pay = Money::share($amount, $minutes, 60);
            $this->merge('earning', 'basic', 'Basic pay', $pay, $this->hours($minutes).' at '.$this->money($amount));
        }

        $this->basic += $pay;
        if ($overtime) {
            $this->overtime($segment, $counted);
        }
        if ($last) {
            $this->month = match ($basis) {
                'monthly' => $amount,
                'daily' => $amount * max(1, $this->in['rules']['leaving_days']),
                default => Money::share($amount, $standard * max(1, $this->in['rules']['leaving_days']), 60),
            };
            $this->countedMonth = $this->month + ($basis === 'monthly' ? $this->countedEarnings() : 0);
        }
    }

    /**
     * What part of its period a segment covers.
     *
     * @return array{int, int}
     */
    private function share(array $segment): array
    {
        $basis = PayrollRules::dayBasis($this->in['rules'], $this->in['frequency']);

        if ($basis === 'fixed') {
            $days = max(1, (int) $this->in['rules']['fixed_days']);
            // The days that make up the whole month are spread over its segments; the last takes the rest.
            $group = array_values(array_filter($this->in['segments'], fn (array $other) => $other['period']['key'] === $segment['period']['key']));
            $total = $segment['whole'] ? $days : min($days, array_sum(array_column($group, 'calendar')));
            $left = $total;
            foreach ($group as $index => $other) {
                $take = $index === count($group) - 1 ? $left : min($left, $other['calendar']);
                if ($other === $segment) {
                    return [$take, $days];
                }
                $left -= $take;
            }
        }

        return $basis === 'working' && $segment['period']['working'] > 0
            ? [$segment['working'], $segment['period']['working']]
            : [$segment['calendar'], max(1, $segment['period']['calendar'])];
    }

    /** Leave without pay, absence, and coming late, for someone paid by the month. Never more than they earned. */
    private function timeOff(array $segment, int $month, int $pay): void
    {
        $rules = $this->in['rules'];
        $time = $segment['time'];
        $of = $this->daysInPeriod($segment) * self::HALVES;
        $left = $pay;

        if ($rules['deduct_unpaid_leave'] && $time['unpaid_units'] > 0) {
            $left -= $this->takeOff('unpaid-leave', 'Unpaid leave', min($left, Money::share($this->ofMonth($month), $time['unpaid_units'], $of)), $this->days($time['unpaid_units']), $time['days']['unpaid-leave'] ?? []);
        }
        if (! $this->in['follows_attendance']) {
            return;
        }
        if ($rules['deduct_absence'] && $time['absent_units'] > 0) {
            $left -= $this->takeOff('absence', 'Absence', min($left, Money::share($this->ofMonth($month), $time['absent_units'], $of)), $this->days($time['absent_units']), $time['days']['absence'] ?? []);
        }
        if ($left > 0) {
            foreach ($this->unpunctual($time) as [$key, $label, $minutes]) {
                $left -= $this->takeOff($key, $label, min($left, $this->forMinutes($segment, $month, $minutes, 100)), $this->hours($minutes), $time['days'][$key] ?? []);
            }
        }
    }

    /** The same for someone paid by the day. */
    private function punctuality(array $time, int $day, int $standard, int $left): void
    {
        if (! $this->in['follows_attendance']) {
            return;
        }
        foreach ($this->unpunctual($time) as [$key, $label, $minutes]) {
            $left -= $this->takeOff($key, $label, min($left, Money::share($day, $minutes, $standard)), $this->hours($minutes), $time['days'][$key] ?? []);
        }
    }

    /** @return list<array{string, string, int}> */
    private function unpunctual(array $time): array
    {
        return array_values(array_filter([
            $this->in['rules']['deduct_late'] ? ['late', 'Late arrival', $time['late_minutes']] : null,
            $this->in['rules']['deduct_early'] ? ['early', 'Left early', $time['early_minutes']] : null,
        ], fn (?array $row) => $row && $row[2] > 0));
    }

    private function overtime(array $segment, int $rate): void
    {
        $labels = ['work' => 'Overtime', 'off' => 'Overtime on days off', 'holiday' => 'Overtime on holidays'];
        $cap = $this->in['rules']['overtime_max_hours'];
        $left = $cap === null ? PHP_INT_MAX : (int) round($cap * 60);

        foreach ($labels as $kind => $label) {
            $minutes = min($left, $segment['time']['overtime'][$kind]);
            $left -= $minutes;
            if ($minutes > 0) {
                $times = (float) $this->in['rules']['overtime_'.$kind];
                $this->merge('earning', 'overtime-'.$kind, $label, $this->forMinutes($segment, $rate, $minutes, (int) round($times * 100)), $this->hours($minutes).' × '.$this->number($times));
            }
        }
    }

    /** @param  int  $times  in hundredths */
    private function forMinutes(array $segment, int $rate, int $minutes, int $times): int
    {
        $standard = max(1, $this->in['standard']);
        $hours = $this->in['rules']['month_hours'];

        return match (true) {
            $segment['basis'] === 'hourly' => Money::share($rate, $minutes * $times, 6000),
            $segment['basis'] === 'daily' => Money::share($rate, $minutes * $times, $standard * 100),
            $hours !== null => Money::share($rate, $minutes * $times, (int) round($hours * 6000)),
            default => Money::share($this->ofMonth($rate), $minutes * $times, $this->daysInPeriod($segment) * $standard * 100),
        };
    }

    /** What a period's pay is divided by to get a day's. */
    private function daysInPeriod(array $segment): int
    {
        return max(1, match (PayrollRules::dayBasis($this->in['rules'], $this->in['frequency'])) {
            'fixed' => (int) $this->in['rules']['fixed_days'],
            'calendar' => $segment['period']['calendar'],
            default => $segment['period']['working'] ?: $segment['period']['calendar'],
        });
    }

    // ---- pay items ---------------------------------------------------------------------------

    private function items(string $kind, bool $before = false, int $gross = 0, int $taxable = 0): void
    {
        foreach ($this->in['items'] as $item) {
            if ($item['kind'] !== $kind || ($kind === PayItem::DEDUCTION && ($item['config']['before_tax'] ?? false) !== $before)) {
                continue;
            }
            // An extra payroll repeats nothing that the regular one pays every period.
            if ($this->in['kind'] === 'extra' && in_array($item['method'], ['fixed', 'rate'], true)) {
                continue;
            }
            [$amount, $how] = $this->amountOf($item, $gross, $taxable);
            $amount = $this->within($item, $amount);
            if ($amount !== 0) {
                $this->line($kind, 'item-'.$item['id'], $item['name'], $amount, $how, $item);
                if ($kind === PayItem::EARNING && ! ($item['config']['taxable'] ?? true)) {
                    $this->untaxed += $amount;
                }
            }
        }
    }

    /** @return array{int, ?string} */
    private function amountOf(array $item, int $gross, int $taxable): array
    {
        $config = $item['config'];

        if ($item['method'] === 'fixed') {
            $month = $this->itemAmount($item);
            [$part, $of] = ($config['prorated'] ?? true) ? $this->employed() : [1, 1];

            return [Money::share($this->ofMonth($month), $part, $of), $part === $of ? null : $this->number($part).' of '.$this->number($of).' days'];
        }
        if ($item['method'] === 'rate') {
            $each = $this->itemAmount($item);
            $time = array_column($this->in['segments'], 'time');

            return match ($config['per']) {
                'hour' => [Money::share($each, $minutes = array_sum(array_column($time, 'worked_minutes')), 60), $this->hours($minutes).' at '.$this->money($each)],
                'day' => [Money::share($each, $units = array_sum(array_column($time, 'present_units')) + array_sum(array_column($time, 'off_units')), self::HALVES), $this->days($units).' at '.$this->money($each)],
                default => $this->byUnits($item, $each),
            };
        }

        $base = match ($config['of'] ?? 'taxable') {
            'basic' => $this->basic,
            'items' => $this->sumOf($config['items'] ?? []),
            'gross' => $gross,
            default => $taxable,
        };
        if ($item['method'] === 'percent') {
            return [Money::percent($base, $config['percent']), $this->number($config['percent']).'% of '.$this->money($base)];
        }

        return [$this->bands($config, $base), 'on '.$this->money($base)];
    }

    /** @return array{int, ?string} */
    private function byUnits(array $item, int $each): array
    {
        $quantity = array_sum(array_map(fn (array $entry) => $entry['item_id'] === $item['id'] ? (float) $entry['quantity'] : 0, $this->in['entries']));

        return [Money::share($each, (int) round($quantity * 100), 100), $this->number($quantity).' at '.$this->money($each)];
    }

    /** A tax in steps: each part of the pay by its own percentage. The steps are for a month or a year. */
    private function bands(array $config, int $base): int
    {
        [$part, $of] = PayPeriods::share($this->in['frequency']);
        $months = ($config['spread'] ?? 'month') === 'year' ? 12 : 1;
        $whole = Money::share($this->toMain($base), $of * $months, $part);
        $tax = 0;
        $from = 0;

        foreach ($config['bands'] as $band) {
            $to = $band['up_to'] ?? $whole;
            $tax += Money::percent(max(0, min($whole, $to) - $from), $band['percent']);
            $from = max($from, $to);
            if ($whole <= $from) {
                break;
            }
        }

        return $this->fromMain(Money::share($tax, $part, $of * $months));
    }

    private function within(array $item, int $amount): int
    {
        $limit = fn (string $key) => $this->ofMonth($this->fromMain((int) $item['config'][$key]));
        if (isset($item['config']['min']) && $amount > 0) {
            $amount = max($amount, $limit('min'));
        }

        return isset($item['config']['max']) ? min($amount, $limit('max')) : $amount;
    }

    /** Set for the person in their own currency, or for everyone in the main one. */
    private function itemAmount(array $item): int
    {
        return $item['own_amount'] ?? $this->fromMain((int) ($item['config']['amount'] ?? 0));
    }

    /** Fixed earnings a month that the company counts when it works out what a day or an hour is worth. */
    private function countedEarnings(): int
    {
        return array_sum(array_map(
            fn (array $item) => $item['kind'] === PayItem::EARNING && $item['method'] === 'fixed' && ($item['config']['in_rates'] ?? false) ? $this->itemAmount($item) : 0,
            $this->in['items'],
        ));
    }

    /**
     * How much of the period they were employed for, over all segments.
     *
     * @return array{int, int}
     */
    private function employed(): array
    {
        $parts = 0;
        $of = 1;
        foreach ($this->in['segments'] as $segment) {
            [$part, $of] = $this->share($segment);
            $parts += $part;
        }

        // Months of different lengths, in the pay of someone who leaves: count each by its own.
        $lengths = array_unique(array_map(fn (array $segment) => $this->share($segment)[1], $this->in['segments']));
        if (count($lengths) > 1) {
            $sum = array_sum(array_map(fn (array $segment) => $this->share($segment)[0] / $this->share($segment)[1], $this->in['segments']));

            return [(int) round($sum * 1000), 1000];
        }

        return $this->in['segments'] === [] ? [0, 1] : [$parts, $of];
    }

    // ---- by hand, leaving, loans -------------------------------------------------------------

    private function entries(string $kind, bool $before = false): void
    {
        foreach ($this->in['entries'] as $entry) {
            if ($entry['item_id'] !== null || $entry['kind'] !== $kind || ($kind === 'deduction' && $entry['taxable'] !== $before)) {
                continue;
            }
            $this->line($kind, 'entry-'.$entry['id'], $entry['label'], $entry['amount'], $entry['note'] ?? null);
            if ($kind === 'earning') {
                $this->untaxed += $entry['taxable'] ? 0 : $entry['amount'];
            }
        }
    }

    /** Leave that was not taken, and pay for the years someone worked here. */
    private function leaving(): void
    {
        $leaving = $this->in['leaving'] ?? null;
        if (! $leaving) {
            return;
        }
        $rules = $this->in['rules'];
        $month = $rules['leaving_counted'] ? $this->countedMonth : $this->month;
        $days = max(1, (int) $rules['leaving_days']);
        $add = function (string $key, string $label, int $amount, string $how) use ($rules) {
            if ($amount > 0) {
                $this->line('earning', $key, $label, $amount, $how);
                $this->untaxed += $rules['leaving_taxable'] ? 0 : $amount;
            }
        };

        $add('leave-payout', 'Unused leave', Money::share($month, $leaving['unused_units'], $days * self::HALVES), $this->days($leaving['unused_units']));

        $served = max(0, $leaving['service_days']) / 365;
        if (! $rules['service_pay'] || $served < $rules['service_min_years']) {
            return;
        }
        $owed = 0;
        $from = 0;
        foreach ($rules['service_bands'] as $band) {
            $to = $band['up_to'] ?? $served;
            $owed += max(0, min($served, $to) - $from) * $band['days'];
            $from = max($from, $to);
        }
        $amount = Money::share($month, (int) round($owed * 1000), $days * 1000);
        if ($rules['service_max_months'] !== null) {
            $amount = min($amount, Money::share($month, (int) round($rules['service_max_months'] * 100), 100));
        }
        $add('service-pay', 'End-of-service pay', $amount, $this->number(round($served, 2)).' years, '.$this->number(round($owed, 2)).' days of pay');
    }

    /** Takes back only what there is: the rest stays on the loan. */
    private function loans(int $net): int
    {
        foreach ($this->in['loans'] ?? [] as $loan) {
            $due = max(0, min($net, $loan['due']));
            if ($due > 0) {
                $line = $this->agree(['kind' => 'repayment', 'key' => 'loan-'.$loan['id'], 'label' => $loan['label'], 'amount' => $due, 'how' => null, 'code' => null]);
                $this->lines[] = [...$line, 'how' => $this->money($loan['balance'] - $line['amount']).' left after this'];
                $net -= $line['amount'];
            }
        }
        foreach ($this->in['loans'] ?? [] as $loan) {
            if ($loan['out'] > 0) {
                $this->line('advance', 'advance-'.$loan['id'], $loan['label'], $loan['out']);
                $net += $loan['out'];
            }
        }

        return $net;
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function ofMonth(int $amount): int
    {
        return Money::share($amount, ...PayPeriods::share($this->in['frequency']));
    }

    private function toMain(int $amount): int
    {
        return Money::convert($amount, $this->in['currency'], $this->in['main'], $this->in['rate']);
    }

    private function fromMain(int $amount): int
    {
        return Money::convert($amount, $this->in['main'], $this->in['currency'], $this->in['rate'] > 0 ? 1 / $this->in['rate'] : 0);
    }

    /** @param  list<array<string, mixed>>  $days */
    private function takeOff(string $key, string $label, int $amount, string $how, array $days): int
    {
        if ($amount > 0) {
            $this->merge('reduction', $key, $label, $amount, $how, $days);
        }

        return max(0, $amount);
    }

    /**
     * With what was agreed on for it, if anything. What was let go is a fixed amount, the one that was
     * approved: when the deduction grew since, the rest of it is taken.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function agree(array $line): array
    {
        $agreed = $this->in['agreed'][$line['key']] ?? null;
        if ($agreed === null) {
            return $line;
        }

        return [...$line, 'amount' => min($line['amount'], $agreed['amount'] + max(0, $line['amount'] - $agreed['of'])), 'agreed' => ['was' => $line['amount'], ...array_diff_key($agreed, ['amount' => 1, 'of' => 1])]];
    }

    /**
     * Segments make the same line more than once, for example around a raise.
     *
     * @param  list<array<string, mixed>>  $days
     */
    private function merge(string $kind, string $key, string $label, int $amount, ?string $how, array $days = []): void
    {
        foreach ($this->lines as &$line) {
            if ($line['key'] === $key) {
                $line['amount'] += $amount;
                $line['how'] = implode(' + ', array_filter([$line['how'], $how])) ?: null;
                if ($days !== []) {
                    $line['days'] = [...$line['days'] ?? [], ...$days];
                }

                return;
            }
        }
        unset($line);
        $this->line($kind, $key, $label, $amount, $how, days: $days);
    }

    private function line(string $kind, string $key, string $label, int $amount, ?string $how = null, ?array $item = null, array $days = []): void
    {
        $line = ['kind' => $kind, 'key' => $key, 'label' => $label, 'amount' => $amount, 'how' => $how, 'code' => $item['code'] ?? null, ...($days === [] ? [] : ['days' => $days])];
        $this->lines[] = $kind === 'deduction' ? $this->agree($line) : $line;
    }

    private function sum(string $kind): int
    {
        return array_sum(array_map(fn (array $line) => $line['kind'] === $kind ? $line['amount'] : 0, $this->lines));
    }

    /** @param  list<int|string>  $items  `basic`, or the ids of earlier items */
    private function sumOf(array $items): int
    {
        $keys = array_map(fn (int|string $item) => $item === 'basic' ? 'basic' : 'item-'.$item, $items);

        return array_sum(array_map(fn (array $line) => in_array($line['key'], $keys, true) ? $line['amount'] : 0, $this->lines));
    }

    private function money(int $amount): string
    {
        return Money::format($amount, $this->in['currency']);
    }

    private function days(int $units): string
    {
        return $this->number($units / self::HALVES).($units === self::HALVES ? ' day' : ' days');
    }

    private function hours(int $minutes): string
    {
        return $this->number(round($minutes / 60, 2)).' h';
    }

    private function number(int|float|string $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }
}
