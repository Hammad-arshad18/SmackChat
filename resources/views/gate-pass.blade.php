<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Gate pass {{ $number }}</title>
    <style>
        @page { margin: 16mm 17mm 22mm; }
        @include('paper.style')
        .note { margin-top: 5mm; white-space: pre-line; }
        .signs td { width: 33.3%; padding-right: 7mm; }
        .signs .line { height: 14mm; border-bottom: 0.25mm solid #1c2321; }
        .signs .who { margin-top: 1.4mm; min-height: 5mm; font-weight: bold; }
        .signs .when { margin-top: 2.5mm; font-size: 8pt; color: #66716c; }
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
    <div class="foot"><table><tr><td><span @class(['wide' => $wide($workspace->name)])>{{ $workspace->name }}, gate pass {{ $number }}</span></td></tr></table></div>
    @include('paper.letterhead')
    <table class="doc">
        <tr>
            <td><h1>Gate pass</h1></td>
            <td class="right"><span class="label">Pass number</span><div class="no">{{ $number }}</div></td>
        </tr>
    </table>
    @if ($pass->cancelled_at)
        <div class="state">Cancelled. Nothing may leave with this gate pass.</div>
    @endif
    <table class="facts">
        @foreach (array_chunk($facts, 3) as $row)
            <tr>
                @foreach ($row as [$label, $value])
                    <td style="width: 33.3%"><span class="label">{{ $label }}</span><strong><span @class(['wide' => $wide($value)])>{{ $value }}</span></strong></td>
                @endforeach
            </tr>
        @endforeach
    </table>
    <table class="items">
        <thead>
            <tr>
                <th style="width: 6%">No.</th>
                <th style="width: 44%">Item</th>
                <th style="width: 20%">Tag</th>
                <th style="width: 30%">Serial number</th>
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
    <div class="part signs">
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
        <div class="part signs">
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
