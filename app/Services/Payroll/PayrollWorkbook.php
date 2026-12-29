<?php

namespace App\Services\Payroll;

use App\Models\EmployeeRecord;
use App\Models\PayAccount;
use App\Models\PayLoan;
use App\Models\Payroll;
use App\Models\Payslip;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Money;
use App\Support\XlsxFile;
use App\Support\XlsxSheet;
use Illuminate\Support\Collection;
use Throwable;

/** The files of payroll: one payroll in detail, the list of payments, and a year. */
class PayrollWorkbook
{
    /** resources/js/lib/payroll.js shows these; the company chooses which, and in what order. */
    public const PAYMENT_COLUMNS = [
        'name' => 'Name',
        'employee_number' => 'Employee no.',
        'method' => 'Method',
        'account_name' => 'Account name',
        'account_number' => 'Account number / IBAN',
        'bank' => 'Bank',
        'branch' => 'Branch',
        'swift' => 'SWIFT / BIC',
        'currency' => 'Currency',
        'amount' => 'Amount',
        'pay_on' => 'Pay on',
        'reference' => 'Reference',
    ];

    private const KINDS = [
        'earning' => 'Earning', 'reduction' => 'Time not worked', 'deduction' => 'Deduction', 'employer' => 'Paid by the company',
        'expense' => 'Expense', 'advance' => 'Loan handed over', 'repayment' => 'Loan taken back', 'rounding' => 'Rounding',
    ];

    /** What takes away from net pay. */
    private const MINUS = ['reduction', 'deduction', 'repayment'];

    // ---- one payroll -------------------------------------------------------------------------

    public function register(Payroll $payroll, User $by): string
    {
        $payroll->loadMissing(['payslips', 'schedule', 'submitter', 'approver']);
        $slips = $payroll->payslips->where('status', '!=', Payslip::LEFT_OUT)->sortBy(fn (Payslip $slip) => mb_strtolower($slip->name))->values();
        $records = $this->records($payroll->workspace_id);
        $main = $payroll->currency;

        return $this->write('Payroll '.$payroll->name, function (XlsxFile $file) use ($payroll, $slips, $records, $main, $by) {
            $sheet = $file->sheet('Register', [26, 14, 18, 10, 14, 14, 14, 14, 14, 12, 12, 12, 14, 14, 14, 13, 12], 1, 1);
            $sheet->row(['Employee', 'Employee no.', 'Department', 'Currency', 'Basic pay', 'Other earnings', 'Time not worked', 'Gross pay', 'Taxable pay', 'Deductions', 'Expenses', 'Loans out', 'Loans back', 'Net pay', 'Net pay in '.$main, 'Company cost in '.$main, 'Paid on'], 'head', 32);
            $all = ['net' => 0, 'cost' => 0];
            foreach ($slips as $slip) {
                $record = $records->get($slip->user_id);
                $money = fn (string $key) => Money::decimal($slip->total($key), $slip->currency);
                $net = $this->inMain($slip, $main, 'net');
                $cost = $this->inMain($slip, $main, 'cost');
                $all['net'] += (int) $net;
                $all['cost'] += (int) $cost;
                $sheet->row([
                    $slip->name, $record?->employee_number, $record?->department, $slip->currency, $money('basic'),
                    Money::decimal($slip->total('earnings') - $slip->total('basic'), $slip->currency), $money('reductions'), $money('gross'), $money('taxable'), $money('deductions'),
                    $money('expenses'), $money('advances'), $money('repaid'), $money('net'),
                    $net === null ? null : Money::decimal($net, $main), $cost === null ? null : Money::decimal($cost, $main), $slip->paid_on?->toDateString(),
                ], [...array_fill(0, 4, null), ...array_fill(4, 10, $this->style($slip->currency)), 14 => $this->style($main), 15 => $this->style($main)]);
            }
            $sheet->filter(1, 17);
            $sheet->row(['Total', ...array_fill(0, 13, ''), Money::decimal($all['net'], $main), Money::decimal($all['cost'], $main), ''], [...array_fill(0, 14, 'total'), 'total_'.$this->style($main), 'total_'.$this->style($main), 'total']);

            $lines = $file->sheet('Lines', [26, 20, 28, 36, 10, 14, 14, 40, 60], 1, 1);
            $lines->row(['Employee', 'Kind', 'Line', 'Worked out from', 'Currency', 'Amount', 'Account code', 'Days', 'Agreed'], 'head', 24);
            foreach ($slips as $slip) {
                foreach ($slip->figures['lines'] as $line) {
                    $lines->row([$slip->name, self::KINDS[$line['kind']], $line['label'], $line['how'], $slip->currency, Money::decimal($this->signed($line), $slip->currency), $line['code'], PayslipWords::days($line), PayslipWords::agreed($line, $slip->currency)], [5 => $this->style($slip->currency)]);
                }
            }
            $lines->filter(1, 9);

            $this->groups($file, 'By department', 'Department', $slips->groupBy(fn (Payslip $slip) => $records->get($slip->user_id)?->department ?: 'No department'), $main);
            $this->journal($file->sheet('Journal', [16, 34, 16, 16], 1), $slips, $main);
            $this->guide($file->sheet('Guide', [26, 100]), $payroll, $by);
        });
    }

    /** The company's side of it: what was spent, and what is owed to whom. Debits and credits are equal. */
    private function journal(XlsxSheet $sheet, Collection $slips, string $main): void
    {
        $style = $this->style($main);
        $rows = [];
        $add = function (string $code, string $name, int $debit, int $credit) use (&$rows) {
            $rows[$code.'|'.$name] ??= [$code, $name, 0, 0];
            $rows[$code.'|'.$name][2] += $debit;
            $rows[$code.'|'.$name][3] += $credit;
        };

        foreach ($slips as $slip) {
            $rate = (float) ($slip->figures['rate'] ?? 0);
            foreach ($slip->figures['lines'] as $line) {
                $amount = Money::convert($line['amount'], $slip->currency, $main, $rate);
                $code = (string) $line['code'];
                match ($line['kind']) {
                    'earning', 'expense' => $add($code, $line['kind'] === 'expense' ? 'Expenses paid back' : $line['label'], $amount, 0),
                    'reduction' => $add($code, $line['label'], 0, $amount),
                    'deduction' => $add($code, $line['label'].' (owed)', 0, $amount),
                    'employer' => [$add($code, $line['label'], $amount, 0), $add($code, $line['label'].' (owed)', 0, $amount)],
                    'advance' => $add($code, 'Loans to employees', $amount, 0),
                    'repayment' => $add($code, 'Loans to employees', 0, $amount),
                    default => $amount >= 0 ? $add($code, 'Rounding', $amount, 0) : $add($code, 'Rounding', 0, -$amount),
                };
            }
            $add('', 'Net pay (owed)', 0, Money::convert($slip->total('net'), $slip->currency, $main, $rate));
        }

        $debit = array_sum(array_column($rows, 2));
        $credit = array_sum(array_column($rows, 3));
        // Each line of another currency is rounded on its own.
        if ($debit !== $credit) {
            $debit > $credit ? $add('', 'Exchange rounding', 0, $debit - $credit) : $add('', 'Exchange rounding', $credit - $debit, 0);
        }

        $sheet->row(['Account code', 'Account', 'Debit '.$main, 'Credit '.$main], 'head', 24);
        foreach ($rows as [$code, $name, $in, $out]) {
            $sheet->row([$code, $name, $in ? Money::decimal($in, $main) : null, $out ? Money::decimal($out, $main) : null], [2 => $style, 3 => $style]);
        }
        $total = Money::decimal(max($debit, $credit), $main);
        $sheet->row(['Total', '', $total, $total], ['total', 'total', 'total_'.$style, 'total_'.$style]);
    }

    private function guide(XlsxSheet $sheet, Payroll $payroll, User $by): void
    {
        $line = fn (string $label, ?string $text) => $sheet->row([$label, $text], ['bold', 'wrap']);
        $sheet->row([$payroll->workspace->name.' payroll'], 'title', 26);
        $sheet->gap();
        $line('Payroll', $payroll->name);
        $line('Period', $payroll->period_from->format('j M Y').' to '.$payroll->period_to->format('j M Y'));
        $line('Pay on', $payroll->pay_on->format('j M Y'));
        $line('Status', ucfirst($payroll->status).($payroll->isFinal() ? '' : '. The figures can still change.'));
        $line('Submitted by', $payroll->submitter?->name);
        $line('Approved by', $payroll->approver?->name);
        $line('Made by', $by->name.', '.now()->timezone($payroll->workspace->timezone)->format('j M Y, H:i'));
        foreach ($payroll->rates ?? [] as $currency => $rate) {
            $line('Exchange rate', '1 '.$currency.' = '.$rate.' '.$payroll->currency);
        }
        $sheet->gap();
        $line('Gross pay', 'Basic pay and other earnings, without the time that was not worked.');
        $line('Net pay', 'Gross pay less deductions and loan installments, with expenses and loans that were handed over.');
        $line('Company cost', 'Gross pay and what the company pays on top. Expenses and loans are not in it.');
        $line('Journal', 'The same payroll by account code, in the main currency. Codes are set on each pay item.');
    }

    // ---- payments ----------------------------------------------------------------------------

    /**
     * Payslips that were not paid yet, with the bank details as they were approved.
     *
     * @param  list<string>  $columns
     */
    public function payments(Payroll $payroll, array $columns, string $format): string
    {
        $columns = array_values(array_intersect($columns, array_keys(self::PAYMENT_COLUMNS))) ?: ['name', 'account_number', 'currency', 'amount'];
        $records = $this->records($payroll->workspace_id);
        $rows = $payroll->payslips()->where('status', Payslip::INCLUDED)->whereNull('paid_on')->get()->filter(fn (Payslip $slip) => $slip->total('net') > 0)
            ->sortBy(fn (Payslip $slip) => mb_strtolower($slip->name))->map(fn (Payslip $slip) => [$slip->currency, array_map(fn (string $column) => match ($column) {
                'name' => $slip->name,
                'employee_number' => $records->get($slip->user_id)?->employee_number,
                'method' => ucfirst($slip->account['method'] ?? 'not set'),
                'currency' => $slip->currency,
                'amount' => Money::decimal($slip->total('net'), $slip->currency),
                'pay_on' => $payroll->pay_on->toDateString(),
                'reference' => $payroll->name,
                default => in_array($column, PayAccount::DETAILS, true) ? ($slip->account[$column] ?? null) : null,
            }, $columns)])->values();
        $heads = array_map(fn (string $column) => self::PAYMENT_COLUMNS[$column], $columns);

        if ($format === 'csv') {
            $file = fopen('php://temp', 'w+b');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, $heads, escape: '');
            foreach ($rows as [$currency, $row]) {
                fputcsv($file, array_map(fn (mixed $value) => is_float($value) ? number_format($value, Money::decimals($currency), '.', '') : $this->harmless($value), $row), escape: '');
            }
            rewind($file);

            return (string) stream_get_contents($file);
        }

        return $this->write('Payments '.$payroll->name, function (XlsxFile $file) use ($columns, $heads, $rows) {
            $sheet = $file->sheet('Payments', array_map(fn (string $column) => in_array($column, ['name', 'account_name', 'account_number', 'bank'], true) ? 30 : 16, $columns), 1);
            $sheet->row($heads, 'head', 24);
            $place = array_search('amount', $columns, true);
            foreach ($rows as [$currency, $row]) {
                $sheet->row($row, $place === false ? null : [$place => $this->style($currency)]);
            }
            $sheet->filter(1, count($columns));
        });
    }

    /** A spreadsheet runs text that begins like a formula. Names and references are typed by people. */
    private function harmless(mixed $value): string
    {
        $text = (string) $value;

        return $text !== '' && str_contains("=+-@\t\r", $text[0]) ? "'".$text : $text;
    }

    // ---- a year ------------------------------------------------------------------------------

    /**
     * What was approved for payment in a year, in the main currency.
     *
     * @return array<string, mixed>
     */
    public function year(Workspace $workspace, int $year): array
    {
        $slips = $this->ofYear($workspace, $year);
        $records = $this->records($workspace->id);
        $sum = fn (Collection $group) => collect(['gross', 'deductions', 'employer', 'net', 'cost'])->mapWithKeys(fn (string $key) => [$key => (int) $group->sum(fn (Payslip $slip) => $this->inMain($slip, $slip->payroll->currency, $key))])->all();
        $lines = [];
        foreach ($slips as $slip) {
            foreach ($slip->figures['lines'] as $line) {
                $key = $line['kind'].'|'.(str_starts_with($line['key'], 'expense-') ? 'Expenses' : $line['label']);
                $lines[$key] = ($lines[$key] ?? 0) + Money::convert($line['amount'], $slip->currency, $slip->payroll->currency, (float) $slip->figures['rate']);
            }
        }

        return [
            'year' => $year,
            'currency' => $slips->first()?->payroll->currency,
            'totals' => $sum($slips),
            'months' => collect(range(1, 12))->map(fn (int $month) => ['month' => $month, ...$sum($slips->filter(fn (Payslip $slip) => $slip->payroll->pay_on->month === $month))]),
            'departments' => $slips->groupBy(fn (Payslip $slip) => $records->get($slip->user_id)?->department ?: 'No department')
                ->map(fn (Collection $group, string $name) => ['name' => $name, 'people' => $group->map(fn (Payslip $slip) => $slip->user_id ?? $slip->name)->unique()->count(), ...$sum($group)])->sortByDesc('cost')->values(),
            'people' => $slips->groupBy(fn (Payslip $slip) => $slip->user_id ?? 'gone-'.$slip->name)
                ->map(fn (Collection $group) => ['user_id' => $group->first()->user_id, 'name' => $group->sortByDesc('id')->first()->name, 'payslips' => $group->count(), ...$sum($group)])->sortBy(fn (array $row) => mb_strtolower($row['name']))->values(),
            'lines' => collect($lines)->map(function (int $amount, string $key) {
                [$kind, $label] = explode('|', $key, 2);

                return ['kind' => $kind, 'label' => $label, 'amount' => $amount];
            })->sortBy(fn (array $row) => array_search($row['kind'], array_keys(self::KINDS), true))->values(),
        ];
    }

    public function yearFile(Workspace $workspace, int $year): string
    {
        $data = $this->year($workspace, $year);
        $main = $data['currency'] ?? 'USD';
        $style = $this->style($main);

        return $this->write('Payroll '.$year, function (XlsxFile $file) use ($workspace, $data, $main, $style) {
            $table = function (string $name, string $first, iterable $rows, callable $label) use ($file, $data, $main, $style) {
                $sheet = $file->sheet($name, [30, 16, 16, 16, 16, 16], 1, 1);
                $sheet->row([$first, 'Gross '.$main, 'Deductions '.$main, 'Net '.$main, 'Paid on top '.$main, 'Company cost '.$main], 'head', 24);
                foreach ($rows as $row) {
                    $sheet->row([$label($row), ...array_map(fn (string $key) => Money::decimal($row[$key], $main), ['gross', 'deductions', 'net', 'employer', 'cost'])], [null, ...array_fill(0, 5, $style)]);
                }
                $sheet->filter(1, 6);
                $sheet->row(['Total', ...array_map(fn (string $key) => Money::decimal($data['totals'][$key], $main), ['gross', 'deductions', 'net', 'employer', 'cost'])], ['total', ...array_fill(0, 5, 'total_'.$style)]);
            };
            $table('Months', 'Month', $data['months'], fn (array $row) => date('F', mktime(0, 0, 0, $row['month'], 1)));
            $table('People', 'Employee', $data['people'], fn (array $row) => $row['name']);
            $table('Departments', 'Department', $data['departments'], fn (array $row) => $row['name']);

            $sheet = $file->sheet('Pay items', [22, 34, 18], 1);
            $sheet->row(['Kind', 'Line', 'Amount '.$main], 'head', 24);
            foreach ($data['lines'] as $row) {
                $sheet->row([self::KINDS[$row['kind']], $row['label'], Money::decimal($this->signed($row), $main)], [2 => $style]);
            }
            $sheet->filter(1, 3);
            $this->loans($file->sheet('Loans', [28, 12, 10, 16, 16, 16, 14], 1), $workspace);
        });
    }

    private function loans(XlsxSheet $sheet, Workspace $workspace): void
    {
        $sheet->row(['Employee', 'Kind', 'Currency', 'Amount', 'Returned', 'Left', 'Installments'], 'head', 24);
        $loans = PayLoan::query()->with(['user', 'payments'])->where('workspace_id', $workspace->id)->where('status', PayLoan::APPROVED)->get()->sortBy(fn (PayLoan $loan) => mb_strtolower((string) $loan->user?->name));
        foreach ($loans as $loan) {
            $style = $this->style($loan->currency);
            $sheet->row([$loan->user?->name, ucfirst($loan->kind), $loan->currency, ...array_map(fn (int $amount) => Money::decimal($amount, $loan->currency), [$loan->amount, $loan->sum('back'), $loan->balance()]), $loan->installments], [3 => $style, $style, $style]);
        }
        $sheet->filter(1, 7);
    }

    /** @return Collection<int, Payslip> */
    private function ofYear(Workspace $workspace, int $year): Collection
    {
        return Payslip::query()->with('payroll')->where('workspace_id', $workspace->id)->where('status', '!=', Payslip::LEFT_OUT)
            ->whereHas('payroll', fn ($query) => $query->whereIn('status', [Payroll::APPROVED, Payroll::PAID])->whereYear('pay_on', $year))->get();
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function groups(XlsxFile $file, string $name, string $heading, Collection $groups, string $main): void
    {
        $style = $this->style($main);
        $sheet = $file->sheet($name, [28, 10, 16, 16, 16], 1);
        $sheet->row([$heading, 'People', 'Gross '.$main, 'Net '.$main, 'Company cost '.$main], 'head', 24);
        foreach ($groups->sortKeys() as $label => $slips) {
            $sheet->row([$label, $slips->count(), ...array_map(fn (string $key) => Money::decimal((int) $slips->sum(fn (Payslip $slip) => $this->inMain($slip, $main, $key)), $main), ['gross', 'net', 'cost'])], [2 => $style, $style, $style]);
        }
    }

    /** @return Collection<int, EmployeeRecord> */
    private function records(int $workspaceId): Collection
    {
        return EmployeeRecord::query()->where('workspace_id', $workspaceId)->get(['user_id', 'employee_number', 'department'])->keyBy('user_id');
    }

    private function inMain(Payslip $slip, string $main, string $key): ?int
    {
        $rate = (float) ($slip->figures['rate'] ?? 0);

        return $rate ? Money::convert($slip->total($key), $slip->currency, $main, $rate) : null;
    }

    /** @param  array<string, mixed>  $line */
    private function signed(array $line): int
    {
        return in_array($line['kind'], self::MINUS, true) ? -$line['amount'] : $line['amount'];
    }

    private function style(string $currency): string
    {
        return match (Money::decimals($currency)) {
            0 => 'money0',
            3 => 'money3',
            default => 'money',
        };
    }

    /** @param  callable(XlsxFile): void  $fill */
    private function write(string $title, callable $fill): string
    {
        $file = new XlsxFile($title);

        try {
            $fill($file);
            $path = $file->save();
        } catch (Throwable $error) {
            $file->discard();

            throw $error;
        }

        try {
            return (string) file_get_contents($path);
        } finally {
            unlink($path);
        }
    }
}
