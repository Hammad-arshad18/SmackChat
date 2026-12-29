@php
    $onColour = $letterhead === null;
    $figure = $amount($net);
    // The net pay is as large as its length allows.
    $size = match (true) { mb_strlen($figure) <= 9 => 46, mb_strlen($figure) <= 12 => 36, default => 27 } * ($onColour ? 1 : 0.72);
    $brand = $logo || $design['company'];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $heading }} {{ $payroll->name }}, {{ $slip->name }}</title>
    <style>@include('payslip.style')</style>
</head>
<body>
    @if ($letterhead)<img class="paper" src="{{ $letterhead }}" alt="">@endif
    <div @class(['foot', 'small' => $wide($workspace->name)])>Made electronically, so it has no signature. Questions? Ask whoever looks after payroll at {{ $workspace->name }}.</div>

    <div class="head">
        <table class="top">
            <tr>
                @if ($design['title'] === 'left')
                    <td class="title">@include('payslip.title')</td>
                    @if ($brand)<td class="brand end">@include('payslip.brand')</td>@endif
                @else
                    @if ($brand)<td class="brand">@include('payslip.brand')</td>@endif
                    <td @class(['title', 'end' => $brand || $design['title'] === 'right', 'middle' => ! $brand && $design['title'] === 'center'])>@include('payslip.title')</td>
                @endif
            </tr>
        </table>
        <div class="card">
            <table>
                <tr>
                    <td class="pay">
                        <div class="quiet">Net pay</div>
                        <div class="net" style="font-size: {{ $size }}pt"><span class="currency">{{ $slip->currency }}</span> {{ $figure }}</div>
                    </td>
                    <td class="person end">
                        <div class="quiet">Employee</div>
                        <div class="name"><span @class(['wide' => $wide($slip->name)])>{{ $slip->name }}</span></div>
                        @if ($job)<div class="quiet"><span @class(['wide' => $wide($job)])>{{ $job }}</span></div>@endif
                    </td>
                </tr>
            </table>
            @if ($bar)
                <img class="bar" src="{{ $bar['picture'] }}" alt="">
                <table class="shares">
                    <tr>
                        @foreach ($bar['parts'] as $part)
                            <td style="width: {{ $loop->count === 1 ? 100 : ($loop->first ? 31 : 69 / ($loop->count - 1)) }}%">
                                <table><tr>
                                    <td class="dot"><div style="background: {{ $part['colour'] }}"></div></td>
                                    <td><strong>{{ $part['share'] }}</strong> {{ $part['label'] }}<div class="quiet">{{ $amount($part['amount']) }}</div></td>
                                </tr></table>
                            </td>
                        @endforeach
                    </tr>
                </table>
            @endif
        </div>
    </div>

    <table class="facts">
        <tr>
            @foreach ($facts as $label => $value)
                <td><div class="grey">{{ $label }}</div><strong><span @class(['wide' => $wide($value)])>{{ $value }}</span></strong></td>
            @endforeach
        </tr>
    </table>

    @if ($stacked)
        @foreach ($sides as $side)
            @include('payslip.side')
        @endforeach
    @else
        <table class="columns">
            <tr>
                <td class="column">@include('payslip.side', ['side' => $sides[0]])@if ($tucked)@include('payslip.employer')@endif</td>
                <td class="gap"></td>
                <td class="column">@include('payslip.side', ['side' => $sides[1]])</td>
            </tr>
        </table>
    @endif

    @if ($calendar)
        <table class="columns month">
            <tr>
                <td>
                    <h2>{{ $calendar['title'] }}</h2>
                    <table class="calendar">
                        <tr>@foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday)<th>{{ $weekday }}</th>@endforeach</tr>
                        @foreach ($calendar['weeks'] as $week)
                            <tr>
                                @foreach ($week as $day)
                                    <td>@if ($day)<div class="day {{ $day['kind'] }}"><span>{{ $day['label'] }}</span>@foreach ($day['words'] as $word)<div @class(['word', 'tight' => count($day['words']) > 1])>{{ $word }}</div>@endforeach</div>@endif</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </table>
                    <div class="legend">@foreach ($calendar['legend'] as $kind => $name)<div class="key {{ $kind }}"></div><span>{{ $name }}</span>@endforeach</div>
                </td>
                @if ($time)<td class="beside">@include('payslip.time')</td>@endif
            </tr>
        </table>
    @elseif ($time)
        <div class="part">
            <h2>Time</h2>
            <table class="across"><tr>@foreach ($time as $label => $value)<td><div class="grey">{{ $label }}</div><strong>{{ $value }}</strong></td>@endforeach</tr></table>
        </div>
    @endif

    @foreach ($days as $list)
        <div class="part whole">
            <h2>{{ $list['label'] }}: {{ $list['summary'] }}</h2>
            <table class="dates">
                @foreach ($list['rows'] as $row)
                    <tr>@foreach ($row as $cell)<td class="grey">{{ $cell['date'] ?? '' }}</td><td class="much">{{ $cell['amount'] ?? '' }}</td>@endforeach</tr>
                @endforeach
            </table>
        </div>
    @endforeach

    @if ($employer->isNotEmpty() && ! $tucked)
        @include('payslip.employer')
    @endif
</body>
</html>
