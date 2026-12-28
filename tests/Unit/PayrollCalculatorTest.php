<?php

namespace Tests\Unit;

use App\Support\PayrollCalculator;
use App\Support\PayrollRules;
use PHPUnit\Framework\TestCase;

/** One payslip at a time, in cents unless a test says otherwise. A month here has 22 working days of 8 hours. */
class PayrollCalculatorTest extends TestCase
{
    private const NO_TIME = [
        'worked_minutes' => 0, 'regular_minutes' => 0, 'missing_break' => 0, 'present_units' => 0, 'off_units' => 0, 'paid_leave_units' => 0,
        'holiday_units' => 0, 'unpaid_units' => 0, 'absent_units' => 0, 'late_minutes' => 0, 'early_minutes' => 0,
        'overtime' => ['work' => 0, 'off' => 0, 'holiday' => 0],
    ];

    public function test_a_plain_month_is_the_salary(): void
    {
        $slip = $this->pay();
        $this->assertSame([['earning', 'basic', 440_000]], $this->lines($slip));
        $this->assertSame(440_000, $slip['totals']['net']);
    }

    public function test_time_not_worked_is_taken_off_only_where_the_company_said_so(): void
    {
        $time = ['unpaid_units' => 3, 'absent_units' => 2, 'late_minutes' => 60, 'early_minutes' => 30];
        // A day is 200.00: one and a half days of unpaid leave, and nothing else is on.
        $this->assertSame(410_000, $this->pay(time: $time)['totals']['net']);

        $all = ['deduct_absence' => true, 'deduct_late' => true, 'deduct_early' => true];
        $slip = $this->pay($all, $time);
        $this->assertSame([['earning', 'basic', 440_000], ['reduction', 'unpaid-leave', 30_000], ['reduction', 'absence', 20_000], ['reduction', 'late', 2_500], ['reduction', 'early', 1_250]], $this->lines($slip));
        $this->assertSame(386_250, $slip['totals']['gross']);

        // Someone whose pay does not follow the clock still has no pay for unpaid leave.
        $this->assertSame(410_000, $this->pay($all, $time, ['follows_attendance' => false])['totals']['net']);
        // It never goes below nothing.
        $this->assertSame(0, $this->pay($all, ['unpaid_units' => 44, 'absent_units' => 10])['totals']['net']);
    }

    public function test_a_day_is_worth_what_the_company_divides_the_month_by(): void
    {
        $time = ['unpaid_units' => 2];
        $this->assertSame(440_000 - 14_194, $this->pay(['day_basis' => 'calendar'], $time)['totals']['net']);
        $this->assertSame(440_000 - 14_667, $this->pay(['day_basis' => 'fixed'], $time)['totals']['net']);
        // A whole month is the whole salary, whatever its length.
        foreach (['working', 'calendar', 'fixed'] as $basis) {
            $this->assertSame(440_000, $this->pay(['day_basis' => $basis])['totals']['net']);
        }
    }

    public function test_overtime_is_paid_by_the_kind_of_day(): void
    {
        $time = ['overtime' => ['work' => 120, 'off' => 60, 'holiday' => 60]];
        $this->assertSame(440_000, $this->pay(time: $time)['totals']['net']);
        // An hour is 25.00.
        $slip = $this->pay(['overtime' => true], $time);
        $this->assertSame([['earning', 'basic', 440_000], ['earning', 'overtime-work', 6_250], ['earning', 'overtime-off', 3_750], ['earning', 'overtime-holiday', 5_000]], $this->lines($slip));
        $this->assertSame(440_000, $this->pay(['overtime' => true], $time, ['earns_overtime' => false])['totals']['net']);
        // At most two hours, and by a fixed number of hours a month.
        $this->assertSame(446_250, $this->pay(['overtime' => true, 'overtime_max_hours' => 2], $time)['totals']['net']);
        $this->assertSame(440_000 + 5_500, $this->pay(['overtime' => true, 'month_hours' => 200], ['overtime' => ['work' => 120, 'off' => 0, 'holiday' => 0]])['totals']['net']);
    }

    public function test_a_raise_and_a_late_start_split_the_period(): void
    {
        $first = $this->segment(['calendar' => 15, 'working' => 11]);
        $second = $this->segment(['calendar' => 16, 'working' => 11, 'amount' => 550_000]);
        $slip = $this->pay(with: ['segments' => [$first, $second]]);
        $this->assertSame([['earning', 'basic', 220_000 + 275_000]], $this->lines($slip));

        // Joined for the last 16 days of 31.
        $late = ['segments' => [$this->segment(['calendar' => 16, 'working' => 11, 'whole' => false])]];
        $this->assertSame(220_000, $this->pay(with: $late)['totals']['net']);
        $this->assertSame(227_097, $this->pay(['day_basis' => 'calendar'], with: $late)['totals']['net']);
        $this->assertSame(234_667, $this->pay(['day_basis' => 'fixed'], with: $late)['totals']['net']);
        // With a raise and thirty days, the two parts still make a whole month.
        $this->assertSame(440_000, $this->pay(['day_basis' => 'fixed'], with: ['segments' => [$first, ['amount' => 440_000] + $second]])['totals']['net']);
    }

    public function test_pay_by_the_hour_and_by_the_day(): void
    {
        $hourly = fn (array $rules, array $time) => $this->pay($rules, with: ['segments' => [$this->segment(['basis' => 'hourly', 'amount' => 2_000, 'time' => $time + self::NO_TIME])]])['totals']['net'];
        // Ten hours, one of them a break the machine did not see.
        $time = ['regular_minutes' => 540, 'missing_break' => 60, 'overtime' => ['work' => 60, 'off' => 0, 'holiday' => 0]];
        $this->assertSame(18_000, $hourly([], $time));
        $this->assertSame(20_000, $hourly(['machine_break' => false], $time));
        $this->assertSame(16_000 + 2_500, $hourly(['overtime' => true], $time));
        // A day of paid leave and a holiday are eight hours each.
        $this->assertSame(32_000, $hourly([], ['paid_leave_units' => 2, 'holiday_units' => 2]));
        $this->assertSame(16_000, $hourly(['holidays_paid' => false], ['paid_leave_units' => 2, 'holiday_units' => 2]));

        $daily = fn (array $rules, array $time) => $this->pay($rules, with: ['segments' => [$this->segment(['basis' => 'daily', 'amount' => 10_000, 'time' => $time + self::NO_TIME])]])['totals']['net'];
        $this->assertSame(35_000, $daily([], ['present_units' => 4, 'paid_leave_units' => 1, 'off_units' => 2]));
        // Two and a half days, a tenth of a day late, and two hours on a day off.
        $this->assertSame(25_000 - 1_000 + 3_750, $daily(['overtime' => true, 'deduct_late' => true], ['present_units' => 4, 'paid_leave_units' => 1, 'late_minutes' => 48, 'overtime' => ['work' => 0, 'off' => 120, 'holiday' => 0]]));
    }

    public function test_items_tax_and_contributions_come_in_order(): void
    {
        $items = [
            $this->item(1, 'earning', 'fixed', ['amount' => 60_000, 'taxable' => false]),
            $this->item(2, 'earning', 'percent', ['percent' => 10, 'of' => 'basic']),
            $this->item(3, 'deduction', 'percent', ['percent' => 5, 'of' => 'basic', 'before_tax' => true]),
            $this->item(4, 'deduction', 'bands', ['of' => 'taxable', 'bands' => [['up_to' => 100_000, 'percent' => 0], ['up_to' => 300_000, 'percent' => 10], ['up_to' => null, 'percent' => 20]]]),
            $this->item(5, 'employer', 'percent', ['percent' => 12.5, 'of' => 'gross', 'max' => 50_000]),
        ];
        $slip = $this->pay(with: ['items' => $items]);

        // Gross 5,440.00. Taxed: without the allowance and the pension, 4,620.00.
        $this->assertSame(['basic' => 440_000, 'gross' => 544_000, 'taxable' => 462_000], array_intersect_key($slip['totals'], ['basic' => 1, 'gross' => 1, 'taxable' => 1]));
        $this->assertSame([['deduction', 'item-3', 22_000], ['deduction', 'item-4', 20_000 + 32_400], ['employer', 'item-5', 50_000]], array_slice($this->lines($slip), 3));
        $this->assertSame(544_000 - 22_000 - 52_400, $slip['totals']['net']);
        $this->assertSame(594_000, $slip['totals']['cost']);
    }

    public function test_yearly_tax_is_spread_over_the_periods(): void
    {
        $tax = [$this->item(1, 'deduction', 'bands', ['spread' => 'year', 'bands' => [['up_to' => 1_200_000, 'percent' => 0], ['up_to' => null, 'percent' => 10]]])];
        // 52,800.00 a year, 12,000.00 of it free: 4,080.00 of tax, a twelfth each month.
        $this->assertSame(440_000 - 34_000, $this->pay(with: ['items' => $tax])['totals']['net']);
        // Paid twice a month: half of both.
        $this->assertSame(220_000 - 17_000, $this->pay(with: ['items' => $tax, 'frequency' => 'twice_a_month'])['totals']['net']);
    }

    public function test_an_item_can_be_reduced_for_part_of_a_month_and_count_in_the_daily_rate(): void
    {
        $half = [$this->segment(['calendar' => 16, 'working' => 11, 'whole' => false])];
        $this->assertSame(220_000 + 22_000, $this->pay(with: ['segments' => $half, 'items' => [$this->item(1, 'earning', 'fixed', ['amount' => 44_000])]])['totals']['net']);
        $this->assertSame(220_000 + 44_000, $this->pay(with: ['segments' => $half, 'items' => [$this->item(1, 'earning', 'fixed', ['amount' => 44_000, 'prorated' => false])]])['totals']['net']);
        // A day of 4,840.00 is 220.00.
        $this->assertSame(484_000 - 22_000, $this->pay(time: ['unpaid_units' => 2], with: ['items' => [$this->item(1, 'earning', 'fixed', ['amount' => 44_000, 'in_rates' => true])]])['totals']['net']);
    }

    public function test_entries_expenses_and_units(): void
    {
        $slip = $this->pay(with: [
            'items' => [$this->item(1, 'earning', 'rate', ['per' => 'unit', 'amount' => 1_500]), $this->item(2, 'deduction', 'percent', ['of' => 'taxable', 'percent' => 10])],
            'entries' => [
                $this->entry(1, 'earning', 100_000),
                $this->entry(2, 'earning', 50_000, taxable: false),
                $this->entry(3, 'deduction', 10_000, taxable: false),
                ['item_id' => 1, 'quantity' => 2.5] + $this->entry(4, 'earning', 0),
            ],
            'expenses' => [['id' => 9, 'label' => 'Travel', 'amount' => 12_345]],
        ]);
        $this->assertSame(440_000 + 100_000 + 3_750, $slip['totals']['taxable']);
        $this->assertSame(593_750 - 10_000 - 54_375 + 12_345, $slip['totals']['net']);
    }

    public function test_an_extra_payroll_does_not_repeat_the_regular_items(): void
    {
        $slip = $this->pay(with: [
            'kind' => 'extra', 'segments' => [], 'entries' => [$this->entry(1, 'earning', 100_000)],
            'items' => [$this->item(1, 'earning', 'fixed', ['amount' => 60_000]), $this->item(2, 'deduction', 'percent', ['of' => 'gross', 'percent' => 10])],
        ]);
        $this->assertSame(90_000, $slip['totals']['net']);
    }

    public function test_a_loan_never_takes_net_pay_below_zero(): void
    {
        $loan = fn (int $due, int $out = 0) => ['id' => 1, 'label' => 'Loan', 'due' => $due, 'out' => $out, 'balance' => 900_000];
        $this->assertSame(390_000, $this->pay(with: ['loans' => [$loan(50_000)]])['totals']['net']);

        $slip = $this->pay(with: ['loans' => [$loan(500_000)]]);
        $this->assertSame([0, 440_000], [$slip['totals']['net'], $slip['totals']['repaid']]);
        // Handed over with this payslip: not used to pay another one back.
        $slip = $this->pay(with: ['loans' => [$loan(500_000), ['id' => 2] + $loan(0, 100_000)]]);
        $this->assertSame([100_000, 440_000], [$slip['totals']['net'], $slip['totals']['repaid']]);
        // Already below zero from deductions: nothing is taken back, and the problem stays to be seen.
        $slip = $this->pay(with: ['entries' => [$this->entry(1, 'deduction', 500_000)], 'loans' => [$loan(50_000)]]);
        $this->assertSame([-60_000, 0], [$slip['totals']['net'], $slip['totals']['repaid']]);
    }

    public function test_another_currency_uses_the_rate_for_what_the_company_set(): void
    {
        // Paid in dinar, three decimals. The company counts in dollars: one dinar is 3.25.
        $slip = $this->pay(with: [
            'currency' => 'KWD', 'main' => 'USD', 'rate' => 3.25,
            'segments' => [$this->segment(['amount' => 1_000_000])],
            'items' => [
                $this->item(1, 'earning', 'fixed', ['amount' => 32_500]),
                ['own_amount' => 50_000] + $this->item(2, 'earning', 'fixed', ['amount' => 999]),
                $this->item(3, 'deduction', 'bands', ['bands' => [['up_to' => 325_000, 'percent' => 0], ['up_to' => null, 'percent' => 10]]]),
            ],
        ]);
        // 1,000 + 100 + 50 dinar; the first 1,000 are free of tax.
        $this->assertSame([1_150_000, 15_000], [$slip['totals']['gross'], $slip['totals']['deductions']]);
    }

    public function test_leaving_pays_unused_leave_and_the_years(): void
    {
        $rules = ['service_pay' => true, 'service_bands' => [['up_to' => 5, 'days' => 21], ['up_to' => null, 'days' => 30]]];
        $leaving = fn (int $days) => ['leaving' => ['unused_units' => 15, 'service_days' => $days]];
        $slip = $this->pay($rules, with: $leaving(365 * 7));
        // A day is a thirtieth: 7.5 days, and 5 × 21 + 2 × 30 days.
        $this->assertSame([['earning', 'leave-payout', 110_000], ['earning', 'service-pay', 2_420_000]], array_slice($this->lines($slip), 1));
        $this->assertSame(440_000, $slip['totals']['taxable']);

        $this->assertSame(550_000, $this->pay($rules, with: $leaving(200))['totals']['net']);
        $this->assertSame(550_000 + 880_000, $this->pay($rules + ['service_max_months' => 2], with: $leaving(365 * 7))['totals']['net']);
    }

    public function test_net_pay_can_be_rounded_to_whole_units(): void
    {
        $slip = $this->pay(['round_net' => true], with: ['entries' => [$this->entry(1, 'earning', 51)]]);
        $this->assertSame([440_100, 49], [$slip['totals']['net'], collect($slip['lines'])->firstWhere('key', 'rounding')['amount']]);
    }

    /** @return array<string, mixed> */
    private function pay(array $rules = [], array $time = [], array $with = []): array
    {
        return PayrollCalculator::run([
            'currency' => 'USD', 'main' => 'USD', 'rate' => 1.0, 'frequency' => 'monthly', 'kind' => 'regular', 'standard' => 480,
            'segments' => [$this->segment(['time' => $time + self::NO_TIME])],
            'items' => [], 'entries' => [], 'expenses' => [], 'loans' => [], 'earns_overtime' => true, 'follows_attendance' => true,
            ...$with,
            'rules' => PayrollRules::complete($rules),
        ]);
    }

    private function segment(array $with = []): array
    {
        return [...[
            'period' => ['key' => 'march', 'working' => 22, 'calendar' => 31],
            'calendar' => 31, 'working' => 22, 'whole' => true, 'basis' => 'monthly', 'amount' => 440_000, 'time' => self::NO_TIME,
        ], ...$with];
    }

    private function item(int $id, string $kind, string $method, array $config): array
    {
        return ['id' => $id, 'name' => 'Item '.$id, 'kind' => $kind, 'method' => $method, 'config' => $config, 'code' => null];
    }

    private function entry(int $id, string $kind, int $amount, bool $taxable = true): array
    {
        return ['id' => $id, 'kind' => $kind, 'label' => 'Entry '.$id, 'amount' => $amount, 'taxable' => $taxable, 'item_id' => null, 'quantity' => null, 'note' => null];
    }

    /** @return list<array{string, string, int}> */
    private function lines(array $slip): array
    {
        return array_map(fn (array $line) => [$line['kind'], $line['key'], $line['amount']], $slip['lines']);
    }
}
