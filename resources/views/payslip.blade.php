<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $heading }} {{ $payroll->name }}, {{ $slip->name }}</title>
    <style>
        /* dompdf knows no flexbox or grid, so columns are tables. */
        /* The foot stands in the margin, nine millimetres above what the letterhead has there. */
        @page { margin: {{ $design['top'] }}mm {{ $design['right'] }}mm {{ $design['bottom'] + 9 }}mm {{ $design['left'] }}mm; }
        body { font-family: {!! $design['font'] === 'serif' ? 'Times, "DejaVu Serif", serif' : 'Helvetica, "DejaVu Sans", sans-serif' !!}; font-size: 12px; line-height: 1.35; color: #1d2421; }
        /* Words with letters Helvetica lacks, whole: two fonts inside one name look broken. */
        .wide { font-family: "DejaVu {{ $design['font'] === 'serif' ? 'Serif' : 'Sans' }}"; font-size: 92%; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; text-align: left; vertical-align: top; font-weight: normal; }
        .num { text-align: right; white-space: nowrap; }
        .label { font-size: 9px; letter-spacing: 0.7px; text-transform: uppercase; color: #66706b; }

        .edge { position: fixed; top: -{{ $design['top'] }}mm; left: -{{ $design['left'] }}mm; width: {{ $page['width'] }}mm; height: 7px; background: {{ $design['accent'] }}; }
        .paper { position: fixed; z-index: -1; top: -{{ $design['top'] }}mm; left: -{{ $design['left'] }}mm; width: {{ $page['width'] }}mm; height: {{ $page['height'] }}mm; }
        .foot { position: fixed; bottom: -8mm; height: 6mm; left: 0; right: 0; padding-top: 9px; border-top: 1px solid #dde2df; font-size: 9px; color: #66706b; }
        .small { font-family: "DejaVu {{ $design['font'] === 'serif' ? 'Serif' : 'Sans' }}"; font-size: 8px; }

        .head td { vertical-align: middle; padding-bottom: 18px; }
        .head img { max-height: 48px; max-width: 190px; }
        .company { font-size: 18px; font-weight: bold; }
        .under-logo { margin-top: 5px; font-size: 11px; color: #4a5450; }
        .title { font-size: 23px; font-weight: bold; line-height: 1.15; }
        .month { margin-top: 3px; font-size: 13px; color: #4a5450; }
        .draft { display: inline-block; margin-top: 7px; padding: 3px 9px; border: 1px solid #b4541a; border-radius: 3px; font-size: 9px; font-weight: bold; letter-spacing: 0.7px; text-transform: uppercase; color: #b4541a; }

        .top .person { width: 58%; padding: 14px 14px; background: #f4f6f5; }
        .top .pay { width: 42%; padding: 14px 14px 14px 20px; background: {{ $design['accent'] }}; color: #ffffff; }
        .top .pay .label { color: #ffffff; }
        .name { margin-top: 5px; font-size: 18px; font-weight: bold; line-height: 1.2; }
        .job { margin-top: 3px; color: #4a5450; }
        .net { margin-top: 5px; font-size: 23px; font-weight: bold; line-height: 1.1; white-space: nowrap; }
        .when { margin-top: 5px; font-size: 11px; }

        .facts td { padding: 10px 14px; border-bottom: 1px solid #dde2df; }
        .facts strong { display: block; margin-top: 3px; font-size: 11px; }

        .lines { margin-top: 18px; }
        .lines thead th { padding: 0 14px 7px; border-bottom: 1.5px solid #1d2421; }
        .lines td { padding: 5px 14px; border-bottom: 1px solid #e9edeb; }
        .lines tr { page-break-inside: avoid; }
        .lines .part td { padding: 12px 14px 4px; font-size: 12px; font-weight: bold; color: {{ $design['accent'] }}; border-bottom: 1px solid #dde2df; }
        .lines .how { color: #66706b; font-size: 11px; }
        .lines .sum td { font-weight: bold; background: #f4f6f5; border-bottom: 0; }

        .end { margin-top: 20px; page-break-inside: avoid; }
        .end .gap { width: 36px; }
        .end h2 { margin: 0 0 4px; padding: 0 14px 7px; border-bottom: 1.5px solid #1d2421; font-size: 9px; font-weight: normal; letter-spacing: 0.7px; text-transform: uppercase; color: #66706b; }
        .end .pairs td { padding: 4px 14px; border-bottom: 1px solid #e9edeb; }
        .end .pairs .total td { padding-top: 8px; border-bottom: 0; font-size: 14px; font-weight: bold; color: {{ $design['accent'] }}; }

        .note { margin-top: 18px; padding: 10px 14px; background: #f4f6f5; font-size: 11px; page-break-inside: avoid; }
        .note td { padding: 3px 0; }
        .note .muted { color: #66706b; }

        @if ($design['look'] !== 'filled')
            .top .person, .top .pay, .lines .sum td, .note { background: transparent; }
            .top .pay, .top .pay .net { color: {{ $design['accent'] }}; }
            .top .pay .label { color: #66706b; }
            .top .when { color: #4a5450; }
            .lines .sum td { border-top: 1px solid #aab3af; }
            .note { border: 1px solid #dde2df; }
        @endif
        @if ($letterhead && $design['look'] !== 'filled')
            /* In line with the text below: there is no box whose edge it could follow. */
            .head td { padding-left: 14px; padding-right: 14px; }
        @endif
        @if ($design['look'] === 'lined')
            .top td { border-top: 1.5px solid {{ $design['accent'] }}; border-bottom: 1.5px solid {{ $design['accent'] }}; }
            .top .pay { border-left: 1px solid #dde2df; }
        @endif
        @if ($design['look'] === 'plain')
            .top td { border-bottom: 1px solid #dde2df; }
            .top .person, .top .pay { padding-top: 4px; }
        @endif
        @if ($letterhead)
            .head td { padding-bottom: 12px; vertical-align: bottom; }
            .facts td { padding: 7px 14px; }
            .lines { margin-top: 12px; }
            .lines td, .lines .part td { padding-top: 4px; padding-bottom: 4px; }
            .lines .part td { padding-top: 8px; }
            .end, .note { margin-top: 14px; }
            .end .pairs td { padding-top: 3px; padding-bottom: 3px; }
        @endif
    </style>
</head>
<body>
    @if ($letterhead)<img class="paper" src="{{ $letterhead }}" alt="">@else<div class="edge"></div>@endif
    <div @class(['foot', 'small' => $wide($workspace->name)])>Made electronically, so it has no signature. Questions? Ask whoever looks after payroll at {{ $workspace->name }}.</div>

    @php
        $brand = $logo || $design['company'];
        $middle = ! $brand && $design['title'] === 'center';
        // The title stands on the other side of the company's name.
        $side = $middle ? 'center' : $design['title'];
    @endphp
    <table class="head">
        <tr>
            @foreach ($side === 'left' ? ['title', 'brand'] : ['brand', 'title'] as $cell)
                @if ($cell === 'brand' && $brand)
                    <td style="text-align: {{ $side === 'left' ? 'right' : 'left' }}">
                        @if ($logo)
                            <img src="{{ $logo }}" alt="">
                            <div class="under-logo"><span @class(['wide' => $wide($workspace->name)])>{{ $workspace->name }}</span></div>
                        @else
                            <div class="company"><span @class(['wide' => $wide($workspace->name)])>{{ $workspace->name }}</span></div>
                        @endif
                    </td>
                @elseif ($cell === 'title')
                    <td style="text-align: {{ $side === 'center' && $brand ? 'right' : $side }}">
                        <div class="title">{{ $heading }}</div>
                        <div class="month">{{ $settlement ? 'Last day '.$payroll->period_to->format('j F Y') : $payroll->name }}</div>
                        @unless ($final)<div class="draft">Draft, not approved yet</div>@endunless
                    </td>
                @endif
            @endforeach
        </tr>
    </table>

    <table class="top">
        <tr>
            <td class="person">
                <div class="label">Employee</div>
                <div class="name"><span @class(['wide' => $wide($slip->name)])>{{ $slip->name }}</span></div>
                @if ($job)<div class="job"><span @class(['wide' => $wide($job)])>{{ $job }}</span></div>@endif
            </td>
            <td class="pay">
                <div class="label">Net pay</div>
                <div class="net">{{ $slip->currency }} {{ $amount($totals['net']) }}</div>
                <div class="when">{{ $slip->paid_on ? 'Paid on' : 'Payday' }} {{ ($slip->paid_on ?? $payroll->pay_on)->format('j F Y') }}</div>
            </td>
        </tr>
    </table>

    @if ($facts)
        <table class="facts">
            <tr>
                @foreach ($facts as $label => $value)
                    <td style="width: {{ $loop->count === 2 && $loop->first ? 62 : intdiv(100, $loop->count) }}%{{ $loop->count === 2 && $loop->last ? '; padding-left: 20px' : '' }}"><span class="label">{{ $label }}</span><strong><span @class(['wide' => $wide($value)])>{{ $value }}</span></strong></td>
                @endforeach
            </tr>
        </table>
    @endif

    <table class="lines">
        <thead>
            <tr>
                <th class="label" style="width: 42%">Description</th>
                <th class="label" style="width: 34%">Details</th>
                <th class="label num">Amount ({{ $slip->currency }})</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($parts as $part)
                <tr class="part"><td colspan="3">{{ $part['title'] }}</td></tr>
                @foreach ($part['lines'] as $line)
                    <tr>
                        <td><span @class(['wide' => $wide($line['label'])])>{{ $line['label'] }}</span></td>
                        <td class="how"><span @class(['wide' => $wide($line['how'])])>{{ $line['how'] }}</span></td>
                        <td class="num">{{ $amount($line['amount']) }}</td>
                    </tr>
                @endforeach
                @if ($part['sum'])
                    <tr class="sum"><td colspan="2">{{ $part['sum'][0] }}</td><td class="num">{{ $amount($part['sum'][1]) }}</td></tr>
                @endif
            @endforeach
        </tbody>
    </table>

    <table class="end">
        <tr>
            <td style="width: 46%">
                @if ($time)
                    <h2>Attendance</h2>
                    <table class="pairs">
                        @foreach ($time as $label => $value)
                            <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
                        @endforeach
                    </table>
                @endif
            </td>
            <td class="gap"></td>
            <td>
                <h2>Summary ({{ $slip->currency }})</h2>
                <table class="pairs">
                    @foreach ($summary as $label => $value)
                        <tr><td>{{ $label }}</td><td class="num">{{ $amount($value) }}</td></tr>
                    @endforeach
                    <tr class="total"><td>Net pay</td><td class="num">{{ $amount($totals['net']) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    @if ($employer->isNotEmpty())
        <div class="note">
            <strong>Paid by the company on top</strong> <span class="muted">This is not taken from the pay above.</span>
            <table style="margin-top: 5px">
                @foreach ($employer as $line)
                    <tr><td style="width: 42%"><span @class(['wide' => $wide($line['label'])])>{{ $line['label'] }}</span></td><td class="muted">{{ $line['how'] }}</td><td class="num">{{ $slip->currency }} {{ $amount($line['amount']) }}</td></tr>
                @endforeach
            </table>
        </div>
    @endif
</body>
</html>
