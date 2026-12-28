<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Payslip {{ $payroll->name }}</title>
    <style>
        @page { margin: 42px 46px; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; line-height: 1.45; color: #25231f; }
        table { width: 100%; border-collapse: collapse; }
        td, th { text-align: left; vertical-align: top; padding: 5px 0; }
        .num { text-align: right; white-space: nowrap; }
        .muted { color: #6b675f; font-size: 10px; }
        h1 { font-size: 20px; margin: 0; color: #0e7c66; }
        .head td { padding: 0 0 18px; }
        .head img { max-height: 46px; max-width: 170px; }
        .who td { width: 25%; padding: 8px 10px 8px 0; border-top: 1px solid #d9d5cc; }
        .part { margin-top: 18px; }
        .part th { background: #f1efe9; padding: 6px 8px; font-size: 11px; }
        .part td { padding: 6px 8px; border-bottom: 1px solid #ece9e2; }
        .part .sum td { font-weight: bold; border-bottom: 0; }
        .net { margin-top: 22px; background: #0e7c66; color: #ffffff; }
        .net td { padding: 13px 12px; font-size: 14px; font-weight: bold; }
        .foot { margin-top: 24px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>@if ($logo)<img src="{{ $logo }}" alt="">@else<strong style="font-size: 15px">{{ $workspace->name }}</strong>@endif</td>
            <td class="num"><h1>Payslip</h1>{{ $payroll->name }}<br><span class="muted">{{ $workspace->name }}</span></td>
        </tr>
    </table>

    <table class="who">
        <tr>
            <td><span class="muted">Name</span><br><strong>{{ $slip->name }}</strong>@if ($title)<br>{{ $title }}@endif</td>
            <td><span class="muted">Employee no.</span><br>{{ $record?->employee_number ?: '–' }}@if ($record?->department)<br>{{ $record->department }}@endif</td>
            <td><span class="muted">Period</span><br>{{ $payroll->period_from->format('j M Y') }}<br>{{ $payroll->period_to->format('j M Y') }}</td>
            <td><span class="muted">{{ $slip->paid_on ? 'Paid on' : 'Payday' }}</span><br>{{ ($slip->paid_on ?? $payroll->pay_on)->format('j M Y') }}</td>
        </tr>
    </table>

    @foreach ([['Earnings', $earned, 'Gross pay', $totals['gross']], ['Deductions', $taken, 'Deductions', $totals['deductions']], ['Expenses and loans', $other, null, null]] as [$heading, $lines, $sum, $amount])
        @if ($lines->isNotEmpty())
            <table class="part">
                <tr><th style="width: 38%">{{ $heading }}</th><th style="width: 37%"></th><th class="num">Amount</th></tr>
                @foreach ($lines as $line)
                    <tr>
                        <td>{{ $line['label'] }}</td>
                        <td class="muted">{{ $line['how'] }}</td>
                        <td class="num">{{ $money(in_array($line['kind'], ['reduction', 'repayment'], true) ? -$line['amount'] : $line['amount']) }}</td>
                    </tr>
                @endforeach
                @if ($sum)<tr class="sum"><td>{{ $sum }}</td><td></td><td class="num">{{ $money($amount) }}</td></tr>@endif
            </table>
        @endif
    @endforeach

    <table class="net"><tr><td>Net pay</td><td class="num">{{ $money($totals['net']) }}</td></tr></table>

    @if ($employer->isNotEmpty())
        <table class="part">
            <tr><th style="width: 38%">Paid by the company on top</th><th style="width: 37%"></th><th class="num">Amount</th></tr>
            @foreach ($employer as $line)
                <tr><td>{{ $line['label'] }}</td><td class="muted">{{ $line['how'] }}</td><td class="num">{{ $money($line['amount']) }}</td></tr>
            @endforeach
        </table>
    @endif

    <p class="foot muted">Questions about this payslip? Ask whoever looks after payroll at {{ $workspace->name }}.</p>
</body>
</html>
