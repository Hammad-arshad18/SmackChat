<?php

namespace App\Support;

/**
 * The rules a company sets for its payroll, and what applies until it does. No country is built in:
 * what the law asks for is for the company to enter.
 */
final class PayrollRules
{
    public const DEFAULTS = [
        // When people see their payslip: approved, payday or paid.
        'show_payslips' => 'paid',
        // Whoever submits may approve it too.
        'one_person' => false,
        // The approver is told when someone's net pay moved more than this.
        'change_percent' => 10,
        'round_net' => false,

        // What a day of a month's pay is: the month divided by its working days, its calendar days, or a fixed number.
        'day_basis' => 'working',
        'fixed_days' => 30,
        // An hour is a day's pay by the hours of a standard day, or the month divided by this.
        'month_hours' => null,
        'deduct_unpaid_leave' => true,
        'deduct_absence' => false,
        'deduct_late' => false,
        'late_grace' => 10,
        'deduct_early' => false,
        'early_grace' => 10,
        // For people paid by the hour: a break the attendance machine did not record is still not paid.
        'machine_break' => true,
        // For people paid by the day or the hour.
        'holidays_paid' => true,

        'overtime' => false,
        'overtime_work' => 1.25,
        'overtime_off' => 1.5,
        'overtime_holiday' => 2,
        // Minutes a day below which it does not count, and the steps it is rounded down to.
        'overtime_minimum' => 0,
        'overtime_step' => 1,
        'overtime_max_hours' => null,

        'loans' => true,
        // In the main currency; null for no limit.
        'loan_max' => null,
        'loan_installments' => 12,
        'expenses' => true,
        'expense_categories' => ['Travel', 'Meals', 'Supplies', 'Other'],
        'receipt_required' => true,

        // When someone leaves. A day is a month's pay divided by this.
        'leaving_days' => 30,
        'leaving_counted' => false,
        'leaving_taxable' => false,
        'leave_payout_types' => [],
        // Only the part of the year's days that was earned by the last day.
        'leave_payout_earned' => true,
        'service_pay' => false,
        'service_min_years' => 1,
        'service_bands' => [],
        'service_max_months' => null,

        'payment_columns' => ['name', 'account_name', 'account_number', 'bank', 'swift', 'currency', 'amount', 'reference'],
    ];

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function complete(array $rules): array
    {
        return [...self::DEFAULTS, ...array_intersect_key($rules, self::DEFAULTS)];
    }

    public static function dayBasis(array $rules, string $frequency): string
    {
        // A fixed number of days is one of a month.
        return $rules['day_basis'] === 'fixed' && $frequency !== PayPeriods::MONTHLY ? 'calendar' : $rules['day_basis'];
    }
}
