<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Gate pass {{ $number }}</title>
    <style>
        /* dompdf knows no flexbox or grid, so columns are tables. */
        @page { margin: 14mm 14mm 16mm; }
        body { font-family: Helvetica, "DejaVu Sans", sans-serif; font-size: 12px; line-height: 1.35; color: #1d2421; }
        .wide { font-family: "DejaVu Sans"; font-size: 92%; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; text-align: left; vertical-align: top; font-weight: normal; }
        .label { font-size: 9px; letter-spacing: 0.7px; text-transform: uppercase; color: #59625e; }
        .head td { vertical-align: middle; padding-bottom: 14px; border-bottom: 2px solid #1d2421; }
        .head img { max-height: 48px; max-width: 190px; }
        .company { font-size: 17px; font-weight: bold; }
        .right { text-align: right; }
        .title { font-size: 13px; }
        .number { font-size: 24px; font-weight: bold; line-height: 1.15; }
        .void { margin-top: 14px; padding: 8px; border: 2px solid #b4541a; text-align: center; font-size: 15px; font-weight: bold; color: #b4541a; }
        .facts { margin-top: 6px; }
        .facts td { width: 33.3%; padding: 10px 12px 10px 0; border-bottom: 1px solid #dde2df; }
        .facts strong { display: block; margin-top: 3px; font-size: 13px; }
        .items { margin-top: 20px; }
        .items th { padding: 0 8px 6px 0; border-bottom: 1.5px solid #1d2421; }
        .items td { padding: 7px 8px 7px 0; border-bottom: 1px solid #dde2df; }
        .items tr { page-break-inside: avoid; }
        .note { margin-top: 16px; padding: 10px 12px; border: 1px solid #dde2df; white-space: pre-line; page-break-inside: avoid; }
        .signs { margin-top: 26px; page-break-inside: avoid; }
        .signs h2 { margin: 0 0 8px; font-size: 13px; }
        .signs td { width: 33.3%; padding-right: 18px; }
        .signs .line { height: 40px; border-bottom: 1px solid #1d2421; }
        .signs .who { margin-top: 5px; font-weight: bold; min-height: 16px; }
        .signs .when { margin-top: 12px; color: #59625e; font-size: 10px; }
    </style>
</head>
<body>
    @php
        $day = fn ($date) => $date->format('j M Y');
        $facts = [
            ['Date', $day($pass->issued_on)],
            ['Reason', $reason],
            ['Coming back', ! $pass->comes_back ? 'No' : ($pass->expected_on ? 'Yes, by '.$day($pass->expected_on) : 'Yes, date not known yet')],
            ['Going to', $pass->destination],
            ['Contact', collect([$pass->contact, $pass->phone])->filter()->implode(', ') ?: '–'],
            ['Carried by', $pass->carried_by],
        ];
    @endphp
    <table class="head">
        <tr>
            <td>
                @if ($logo)
                    <img src="{{ $logo }}" alt="">
                @endif
                <div class="company"><span @class(['wide' => $wide($workspace->name)])>{{ $workspace->name }}</span></div>
            </td>
            <td class="right">
                <div class="title">Gate pass</div>
                <div class="number">{{ $number }}</div>
            </td>
        </tr>
    </table>
    @if ($pass->cancelled_at)
        <div class="void">Cancelled. Nothing may leave with this gate pass.</div>
    @endif
    <table class="facts">
        @foreach (array_chunk($facts, 3) as $row)
            <tr>
                @foreach ($row as [$label, $value])
                    <td><span class="label">{{ $label }}</span><strong><span @class(['wide' => $wide($value)])>{{ $value }}</span></strong></td>
                @endforeach
            </tr>
        @endforeach
    </table>
    <table class="items">
        <thead>
            <tr>
                <th class="label" style="width: 6%">No.</th>
                <th class="label" style="width: 44%">Item</th>
                <th class="label" style="width: 20%">Tag</th>
                <th class="label" style="width: 30%">Serial number</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($pass->items as $item)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    @foreach ([$item->asset->name, $item->asset->tag, $item->asset->serial ?? '–'] as $text)
                        <td><span @class(['wide' => $wide($text)])>{{ $text }}</span></td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($pass->note)
        <div class="note"><span @class(['wide' => $wide($pass->note)])>{{ $pass->note }}</span></div>
    @endif
    <div class="signs">
        <h2>Going out</h2>
        <table>
            <tr>
                @foreach (['Issued by' => $pass->issuer_name, 'Carried by' => $pass->carried_by, 'Security' => ''] as $role => $name)
                    <td>
                        <span class="label">{{ $role }}</span>
                        <div class="line"></div>
                        <div class="who"><span @class(['wide' => $wide($name)])>{{ $name }}</span></div>
                        <div class="when">Date and time:</div>
                    </td>
                @endforeach
            </tr>
        </table>
    </div>
    @if ($pass->comes_back)
        <div class="signs">
            <h2>{{ $pass->reason === 'transfer' ? 'Arrived' : 'Coming back in' }}</h2>
            <table>
                <tr>
                    @foreach (['Brought by', 'Received by', 'Security'] as $role)
                        <td>
                            <span class="label">{{ $role }}</span>
                            <div class="line"></div>
                            <div class="who"></div>
                            <div class="when">Date and time:</div>
                        </td>
                    @endforeach
                </tr>
            </table>
        </div>
    @endif
</body>
</html>
