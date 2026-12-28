<?php

namespace App\Services\Payroll;

use App\Models\EmployeeRecord;
use App\Models\LeaveDay;
use App\Models\PayAccount;
use App\Models\Payroll;
use App\Models\Payslip;
use App\Models\PayslipDesign;
use App\Models\User;
use App\Models\Workspace;
use App\Services\FileStore;
use App\Support\Colour;
use App\Support\Duration;
use App\Support\Money;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/** One payslip on paper. Made each time it is asked for, and never kept. */
class PayslipPdf
{
    public function __construct(private FileStore $files) {}

    /** What a page without a letterhead has, in millimetres and otherwise as in PayslipDesign. */
    private const STANDARD = ['top' => 11.6, 'bottom' => 8.5, 'left' => 13.8, 'right' => 13.8, 'accent' => '#0e7c66', 'font' => 'sans', 'look' => 'filled', 'title' => 'right', 'company' => true];

    /** On the company's letterhead, when it has one in use. */
    public function render(Workspace $workspace, Payslip $slip): string
    {
        $design = PayslipDesign::inUse($workspace->id);
        // Gone from storage: a plain payslip is better than none. Storage being away is an error to try again after.
        $letterhead = $design ? $this->files->contents($design->disk, $design->path) : null;

        return $this->draw($workspace, $slip, $letterhead === null ? null : $design, $letterhead);
    }

    /** Someone who does not exist, to see a design with. It has a line of every kind. */
    public function sample(Workspace $workspace, string $currency, PayslipDesign $design, string $letterhead): string
    {
        $unit = Money::unit($currency);
        $line = fn (string $kind, string $label, float $amount, ?string $how = null) => ['kind' => $kind, 'key' => $label, 'label' => $label, 'amount' => (int) round($amount * $unit), 'how' => $how, 'code' => null];
        $lines = [
            $line('earning', 'Basic pay', 8000), $line('earning', 'Housing allowance', 2000), $line('earning', 'Overtime', 187.5, '3 h × 1.25'),
            $line('reduction', 'Unpaid leave', 380.95, '1 day'),
            $line('deduction', 'Health insurance', 150),
            $line('expense', 'Taxi to a client', 45), $line('repayment', 'Loan', 500, '2 of 6'),
        ];
        $sum = fn (string $kind) => (int) collect($lines)->where('kind', $kind)->sum('amount');
        $gross = $sum('earning') - $sum('reduction');
        $month = now()->timezone($workspace->timezone)->subMonthNoOverflow();
        $payroll = new Payroll(['kind' => Payroll::REGULAR, 'name' => $month->format('F Y'), 'period_from' => $month->copy()->startOfMonth(), 'period_to' => $month->copy()->endOfMonth(), 'pay_on' => $month->copy()->endOfMonth(), 'status' => Payroll::APPROVED]);
        $slip = new Payslip(['name' => 'Sample Employee', 'currency' => $currency, 'account' => ['method' => 'bank', 'bank' => 'Bank', 'account_number' => '00001234'], 'figures' => [
            'lines' => $lines,
            'totals' => ['earnings' => $sum('earning'), 'reductions' => $sum('reduction'), 'gross' => $gross, 'deductions' => $sum('deduction'), 'net' => $gross - $sum('deduction') + $sum('expense') - $sum('repayment')],
            'time' => ['present_units' => 40, 'off_units' => 0, 'worked_minutes' => 9780, 'overtime' => ['work' => 180, 'off' => 0, 'holiday' => 0], 'holiday_units' => 0, 'paid_leave_units' => 0, 'unpaid_units' => 2, 'absent_units' => 0, 'late_minutes' => 0],
        ]]);
        $slip->setRelation('payroll', $payroll)->setRelation('user', new User(['title' => 'Job title']));

        return $this->draw($workspace, $slip, $design, $letterhead);
    }

    private function draw(Workspace $workspace, Payslip $slip, ?PayslipDesign $chosen, ?string $letterhead): string
    {
        $design = [...self::STANDARD, ...($chosen->design ?? [])];
        [$across, $down] = PayslipDesign::PAPERS[$chosen->paper ?? 'a4'];
        $options = new Options([
            // The page is ours, but names and notes in it are not: nothing is fetched and nothing runs.
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'tempDir' => sys_get_temp_dir(),
            'fontCache' => sys_get_temp_dir(),
            'chroot' => base_path('vendor/dompdf'),
        ]);
        $payroll = $slip->payroll;
        $record = $slip->user_id ? EmployeeRecord::query()->where('workspace_id', $workspace->id)->where('user_id', $slip->user_id)->first(['employee_number', 'department']) : null;
        $lines = collect($slip->figures['lines']);
        $totals = $slip->figures['totals'];
        $other = $lines->whereIn('kind', ['expense', 'advance', 'repayment', 'rounding'])->map($this->signed(...));

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('payslip', [
            'workspace' => $workspace,
            'slip' => $slip,
            'payroll' => $payroll,
            'settlement' => $payroll->kind === Payroll::SETTLEMENT,
            'heading' => $payroll->kind === Payroll::SETTLEMENT ? 'Final settlement' : 'Payslip',
            'final' => $payroll->isFinal(),
            'job' => collect([$slip->user?->title, $record?->department])->filter()->unique()->implode(' · '),
            // The letterhead has its own.
            'logo' => $letterhead === null ? $this->logo($workspace) : null,
            'letterhead' => $letterhead === null ? null : 'data:image/jpeg;base64,'.base64_encode($letterhead),
            'page' => ['width' => $across, 'height' => $down],
            'design' => [...$design, 'accent' => Colour::readable($design['accent'])],
            'facts' => array_filter([
                'Employee no.' => $record?->employee_number,
                'Pay period' => $payroll->kind === Payroll::EXTRA ? null : $payroll->period_from->format('j M Y').' – '.$payroll->period_to->format('j M Y'),
                'Paid to' => $this->paidTo($slip),
            ]),
            'parts' => collect([
                ['title' => 'Earnings', 'lines' => $lines->where('kind', 'earning'), 'sum' => null],
                ['title' => 'Time not worked', 'lines' => $lines->where('kind', 'reduction')->map($this->signed(...)), 'sum' => null],
                ['title' => 'Deductions', 'lines' => $lines->where('kind', 'deduction'), 'sum' => ['Total deductions', $totals['deductions']]],
                ['title' => 'Expenses and loans', 'lines' => $other, 'sum' => null],
            ])->filter(fn (array $part) => $part['lines']->isNotEmpty())->values()->pipe(function (Collection $parts) use ($totals) {
                // Gross pay stands under what it is made of: earnings, less the time not worked.
                $last = $parts->keys()->last(fn (int $index) => in_array($parts[$index]['title'], ['Earnings', 'Time not worked'], true));

                return $parts->map(fn (array $part, int $index) => $index === $last ? [...$part, 'sum' => ['Gross pay', $totals['gross']]] : $part);
            }),
            'time' => $this->time($slip->figures['time'] ?? null),
            'summary' => array_filter([
                'Earnings' => $totals['earnings'],
                'Time not worked' => -$totals['reductions'],
                'Deductions' => -$totals['deductions'],
                'Expenses and loans' => $other->sum('amount'),
            ]),
            'employer' => $lines->where('kind', 'employer'),
            'totals' => $totals,
            // Helvetica has the letters of Western Europe. The rest is in DejaVu, which has more of them.
            'wide' => fn (?string $text) => mb_convert_encoding(mb_convert_encoding((string) $text, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') !== (string) $text,
            // The currency stands in the headings, so that the figures line up.
            'amount' => fn (int $amount) => ($amount < 0 ? '–' : '').Str::after(Money::format(abs($amount), $slip->currency), ' '),
        ])->render(), 'UTF-8');
        $pdf->setPaper($chosen->paper ?? 'a4');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        if (($pages = $canvas->get_page_count()) > 1) {
            $font = $pdf->getFontMetrics()->getFont($design['font'] === 'serif' ? 'Times' : 'Helvetica');
            $width = $pdf->getFontMetrics()->getTextWidth("{$pages} of {$pages}", $font, 6.75);
            // At the right end of the line at the foot of the payslip. Three millimetres are 8.5 points.
            $canvas->page_text($canvas->get_width() - $design['right'] * 2.835 - $width, $canvas->get_height() - $design['bottom'] * 2.835 - 4.4, '{PAGE_NUM} of {PAGE_COUNT}', $font, 6.75, [0.4, 0.44, 0.42]);
        }

        return (string) $pdf->output();
    }

    /**
     * What is taken off, below zero.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function signed(array $line): array
    {
        return [...$line, 'amount' => in_array($line['kind'], ['reduction', 'repayment'], true) ? -$line['amount'] : $line['amount']];
    }

    /** Enough to recognise the account by. A payslip is mailed around and printed. */
    private function paidTo(Payslip $slip): ?string
    {
        return match ($slip->account['method'] ?? null) {
            'cash' => 'Cash',
            'cheque' => 'Cheque',
            'bank' => trim(($slip->account['bank'] ?? '').' '.PayAccount::masked($slip->account['account_number'] ?? null)) ?: null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>|null  $time
     * @return array<string, string> only what there was
     */
    private function time(?array $time): array
    {
        if ($time === null) {
            return [];
        }
        $days = fn (int $units) => $units === 0 ? null : ($units / LeaveDay::FULL).($units === LeaveDay::FULL ? ' day' : ' days');
        $hours = fn (int $minutes) => $minutes === 0 ? null : Duration::label($minutes);

        return array_filter([
            'Days worked' => $days($time['present_units'] + $time['off_units']),
            'Hours worked' => $hours($time['worked_minutes']),
            'Overtime' => $hours(array_sum($time['overtime'])),
            'Holidays' => $days($time['holiday_units']),
            'Paid leave' => $days($time['paid_leave_units']),
            'Unpaid leave' => $days($time['unpaid_units']),
            'Absent' => $days($time['absent_units']),
            'Late' => $hours($time['late_minutes']),
        ]);
    }

    /** As part of the page, or none: a payslip without a logo is better than no payslip. */
    private function logo(Workspace $workspace): ?string
    {
        if (! $workspace->logo_path) {
            return null;
        }

        try {
            $bytes = $this->files->contents($workspace->logo_disk, $workspace->logo_path);
            $picture = $bytes ? imagecreatefromstring($bytes) : false;
            if (! $picture) {
                return null;
            }
            // Always the same format and a small one, whatever was uploaded.
            $small = imagescale($picture, min(320, imagesx($picture)));
            imagesavealpha($small, true);
            ob_start();
            imagepng($small);

            return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        } catch (Throwable) {
            return null;
        }
    }
}
