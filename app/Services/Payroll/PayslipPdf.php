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
use App\Services\Paper;
use App\Support\Colour;
use App\Support\Duration;
use App\Support\Money;
use Dompdf\Dompdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** One payslip on paper. Made each time it is asked for, and never kept. */
class PayslipPdf
{
    public function __construct(private FileStore $files, private Paper $paper) {}

    /** What a page without a letterhead has, in millimetres and otherwise as in PayslipDesign. Its colour is the company's. */
    private const STANDARD = ['top' => 13, 'bottom' => 8, 'left' => 16, 'right' => 16, 'font' => 'sans', 'look' => 'filled', 'title' => 'right', 'company' => true];

    /** Two columns are one row of a table, which cannot go on on the next page. So higher ones, in millimetres, stand under each other. */
    private const SIDE_BY_SIDE = 100;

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
        $month = now()->timezone($workspace->timezone)->subMonthNoOverflow()->startOfMonth();
        $line = fn (string $kind, string $label, float $amount, ?string $how = null, array $more = []) => ['kind' => $kind, 'key' => $label, 'label' => $label, 'amount' => (int) round($amount * $unit), 'how' => $how, 'code' => null, ...$more];
        $day = fn (int $day) => $month->copy()->addDays($day - 1)->toDateString();
        $lines = [
            $line('earning', 'Basic pay', 8000), $line('earning', 'Housing allowance', 2000), $line('earning', 'Overtime', 187.5, '3 h × 1.25'),
            $line('reduction', 'Unpaid leave', 380.95, '1 day', ['key' => 'unpaid-leave', 'days' => [['date' => $day(16), 'units' => LeaveDay::FULL]]]),
            $line('reduction', 'Late arrival', 55.95, '1.17 h', ['key' => 'late', 'days' => [['date' => $day(7), 'minutes' => 25], ['date' => $day(21), 'minutes' => 45]]]),
            $line('deduction', 'Health insurance', 150),
            $line('expense', 'Taxi to a client', 45), $line('repayment', 'Loan', 500, '2 of 6'),
        ];
        $sum = fn (string $kind) => (int) collect($lines)->where('kind', $kind)->sum('amount');
        $gross = $sum('earning') - $sum('reduction');
        $payroll = new Payroll(['kind' => Payroll::REGULAR, 'name' => $month->format('F Y'), 'period_from' => $month->copy(), 'period_to' => $month->copy()->endOfMonth(), 'pay_on' => $month->copy()->endOfMonth(), 'status' => Payroll::APPROVED]);
        $slip = new Payslip(['name' => 'Sample Employee', 'currency' => $currency, 'account' => ['method' => 'bank', 'bank' => 'Bank', 'account_number' => '00001234'], 'figures' => [
            'lines' => $lines,
            'totals' => ['earnings' => $sum('earning'), 'reductions' => $sum('reduction'), 'gross' => $gross, 'deductions' => $sum('deduction'), 'net' => $gross - $sum('deduction') + $sum('expense') - $sum('repayment')],
            'time' => ['present_units' => 40, 'off_units' => 0, 'worked_minutes' => 9780, 'overtime' => ['work' => 180, 'off' => 0, 'holiday' => 0], 'holiday_units' => 0, 'paid_leave_units' => 0, 'unpaid_units' => 2, 'absent_units' => 0, 'late_minutes' => 70],
        ]]);
        $slip->setRelation('payroll', $payroll)->setRelation('user', new User(['title' => 'Job title']));

        return $this->draw($workspace, $slip, $design, $letterhead);
    }

    private function draw(Workspace $workspace, Payslip $slip, ?PayslipDesign $chosen, ?string $letterhead): string
    {
        $design = [...self::STANDARD, 'accent' => $this->paper->accent($workspace), ...($chosen->design ?? [])];
        [$across, $down] = PayslipDesign::PAPERS[$chosen->paper ?? 'a4'];
        $payroll = $slip->payroll;
        $record = $slip->user_id ? EmployeeRecord::query()->where('workspace_id', $workspace->id)->where('user_id', $slip->user_id)->first(['employee_number', 'department']) : null;
        $lines = collect($slip->figures['lines']);
        $totals = $slip->figures['totals'];
        [$added, $taken] = $this->sides($lines);
        $employer = $lines->where('kind', 'employer');
        $stacked = max($this->height($added, $slip->currency), $this->height($taken, $slip->currency)) > self::SIDE_BY_SIDE;
        $calendar = $payroll->kind === Payroll::EXTRA ? null : PayslipCalendar::of($lines, $payroll->period_from, $payroll->period_to);
        // Small white words on it have to be read too, so without a letterhead it is darker.
        $accent = Colour::readable($design['accent'], $letterhead === null ? 7 : 4.5);

        $pdf = new Dompdf($this->paper->options());
        $pdf->loadHtml(view('payslip', [
            'workspace' => $workspace,
            'slip' => $slip,
            'payroll' => $payroll,
            'heading' => $payroll->kind === Payroll::SETTLEMENT ? 'Final settlement' : 'Payslip',
            'when' => $payroll->kind === Payroll::SETTLEMENT ? 'Last day '.$payroll->period_to->format('j F Y') : $payroll->name,
            'final' => $payroll->isFinal(),
            'job' => collect([$slip->user?->title, $record?->department])->filter()->unique()->implode(' · '),
            // The letterhead has its own.
            'logo' => $letterhead === null ? $this->paper->logo($workspace) : null,
            'framed' => $letterhead === null && $this->paper->logoIsFramed($workspace),
            'letterhead' => $letterhead === null ? null : 'data:image/jpeg;base64,'.base64_encode($letterhead),
            'page' => ['width' => $across, 'height' => $down],
            'design' => [...$design, 'accent' => $accent, 'tint' => Colour::lighter($accent, 0.87), 'soft' => Colour::lighter($accent, 0.82)],
            'facts' => array_filter([
                'Pay period' => $payroll->kind === Payroll::EXTRA ? null : $payroll->period_from->format('j M Y').' – '.$payroll->period_to->format('j M Y'),
                $slip->paid_on ? 'Paid on' : 'Payday' => ($slip->paid_on ?? $payroll->pay_on)->format('j M Y'),
                'Paid to' => $this->paidTo($slip),
                'Employee no.' => $record?->employee_number,
                'Gross pay' => Money::format($totals['gross'], $slip->currency),
            ]),
            'sides' => [
                ['title' => $lines->contains(fn (array $line) => in_array($line['kind'], ['expense', 'advance'], true)) ? 'What you get' : 'What you earned', 'lines' => $added, 'total' => $added->sum('amount')],
                ['title' => 'What came off', 'lines' => $taken, 'total' => $taken->sum('amount')],
            ],
            'stacked' => $stacked,
            'bar' => $this->bar($totals['net'], $taken, $accent, $letterhead === null),
            'calendar' => $calendar,
            // In a calendar they are all there. Without one, only what does not fit beside its amount.
            'days' => $calendar ? collect() : $lines->filter(PayslipWords::hasTable(...))->map(fn (array $line) => ['label' => $line['label'], 'summary' => PayslipWords::summary($line), 'rows' => PayslipWords::table($line, 4)]),
            'time' => $this->time($slip->figures['time'] ?? null),
            'employer' => $employer,
            // Under the shorter column, mostly, or a line of it would start another page.
            'tucked' => ! $stacked && $employer->isNotEmpty() && $this->height($added, $slip->currency) + $this->height($employer, $slip->currency) < self::SIDE_BY_SIDE,
            'net' => $totals['net'],
            'wide' => Paper::wide(...),
            'details' => fn (array $line) => PayslipWords::details($line, $slip->currency),
            // The currency stands beside the net pay and over each column, so that the figures line up.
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
     * What is added and what is taken, each above zero: the first less the second is the net pay.
     *
     * @param  Collection<int, array<string, mixed>>  $lines
     * @return array{Collection<int, array<string, mixed>>, Collection<int, array<string, mixed>>}
     */
    private function sides(Collection $lines): array
    {
        $of = fn (string ...$kinds) => collect($kinds)->flatMap(fn (string $kind) => $lines->where('kind', $kind));
        // The one kind that goes either way.
        [$up, $down] = $lines->where('kind', 'rounding')->where('amount', '!=', 0)->partition('amount', '>', 0);

        return [
            $of('earning', 'expense', 'advance')->concat($up)->values(),
            $of('reduction', 'deduction', 'repayment')->concat($down->map(fn (array $line) => [...$line, 'amount' => -$line['amount']]))->values(),
        ];
    }

    /**
     * Where all of it went, as a picture and in words. The shares are of what was added up, so they make a whole.
     *
     * @param  Collection<int, array<string, mixed>>  $taken
     * @return array{picture: string, parts: list<array{label: string, amount: int, share: string, colour: string}>}|null null when nothing reaches the person
     */
    private function bar(int $net, Collection $taken, string $accent, bool $onColour): ?array
    {
        if ($net <= 0) {
            return null;
        }
        $of = fn (string $kind) => $taken->where('kind', $kind)->sum('amount');
        $parts = array_filter([
            ['To you', $net, $onColour ? '#ffffff' : $accent],
            ['Time not worked', $of('reduction'), '#f0b545'],
            ['Deductions', $of('deduction'), Colour::lighter($accent, $onColour ? 0.55 : 0.6)],
            ['Loan', $of('repayment'), Colour::lighter($accent, $onColour ? 0.3 : 0.35)],
        ], fn (array $part) => $part[1] > 0);
        // Of these, and not of what a rounding took: it is no part of its own.
        $all = array_sum(array_column($parts, 1));

        // The smallest part can still be seen, and the largest one makes room for it.
        $widths = array_map(fn (array $part) => max(8, $part[1] / $all * 1000), $parts);
        $widths[0] -= array_sum($widths) - 1000;
        $x = 0;
        $shapes = '';
        foreach ($parts as $index => [, , $colour]) {
            $shapes .= sprintf('<rect x="%.2f" y="0" width="%.2f" height="28" fill="%s"/>', $x, $widths[$index] - 3, $colour);
            $x += $widths[$index];
        }

        return [
            'picture' => 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="28" viewBox="0 0 1000 28">'.$shapes.'</svg>'),
            'parts' => array_values(array_map(fn (array $part) => [
                'label' => $part[0], 'amount' => $part[1], 'colour' => $part[2],
                'share' => $this->share($part[1] / $all),
            ], $parts)),
        ];
    }

    /** @param  Collection<int, array<string, mixed>>  $lines  about how high they are in half the width, in millimetres */
    private function height(Collection $lines, string $currency): float
    {
        return $lines->sum(fn (array $line) => 8 + 3.6 * ceil(mb_strlen((string) PayslipWords::details($line, $currency)) / 48));
    }

    /** Never all or nothing when it is not quite. */
    private function share(float $part): string
    {
        return match (true) {
            $part < 1 && $part > 0.999 => 'over 99.9%',
            $part < 0.001 => 'under 0.1%',
            default => round($part * 100, 1).'%',
        };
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
}
