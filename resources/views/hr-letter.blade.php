<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $letter->name }} {{ $letter->number }}</title>
    @php
        $day = $letter->decided_at->copy()->timezone($workspace->timezone)->format('j F Y');
        $about = $workspace->paperDetails();
        $facts = $letter->page['facts'] ?? [];
        $to = $letter->page['to'] ?? [];
        $signs = $letter->page['signs'] ?? null;
        // In the middle of a certificate, or beside each other like in a form.
        $across = $serif ? 1 : (count($facts) === 4 ? 2 : 3);
    @endphp
    <style>
        @page { margin: {{ $margin['top'] }}mm {{ $margin['right'] }}mm {{ $margin['bottom'] }}mm {{ $margin['left'] }}mm; }
        @include('paper.style')
        body { font-size: {{ $serif ? '11.6pt' : '10.4pt' }}; line-height: {{ $serif ? '1.5' : '1.6' }}; }
        .paper { position: fixed; z-index: -1; top: -{{ $margin['top'] }}mm; left: -{{ $margin['left'] }}mm; width: {{ $page[0] }}mm; height: {{ $page[1] }}mm; }
        .meta { margin-top: {{ $look === 'plain' || $letterhead ? '0' : '9mm' }}; font-size: 9.4pt; line-height: 1.5; }
        .meta .on { width: 53mm; }
        .meta .on td { padding-bottom: 0.4mm; }
        .meta .on .label { width: 22mm; font-size: 9.4pt; }
        .meta .who { font-weight: bold; }
        .title { margin: {{ $serif ? '11mm 0 6mm' : '11mm 0 5mm' }}; font-size: {{ $serif ? '21pt' : '18pt' }}; line-height: 1.2; letter-spacing: {{ $serif ? '0.2pt' : '-0.3pt' }}; font-weight: bold; {{ $serif ? 'text-align: center;' : '' }} }
        .text { margin-top: 7mm; }
        .text p { margin: 0 0 4.2mm; {{ $serif ? 'text-align: justify;' : '' }} }
        .gap { border-bottom: 0.3mm dotted #8d9691; color: #8d9691; }
        .close { margin-top: 8mm; page-break-inside: avoid; }
        .close td { font-size: {{ $serif ? '11pt' : '9.6pt' }}; line-height: 1.45; }
        .close .line { height: 19mm; border-bottom: 0.25mm solid #1c2321; }
        .close .name { padding-top: 1.8mm; font-weight: bold; }
        .close .gutter { width: 12%; }
        .close .side { width: 44%; }

        /* The classic one: a frame around the page, and the company in the middle at the top. */
        .frame { position: fixed; top: -{{ $margin['top'] - 9 }}mm; left: -{{ $margin['left'] - 9 }}mm; width: {{ $page[0] - 18 }}mm; height: {{ $page[1] - 18 }}mm; border: 0.7mm solid {{ $accent }}; }
        .frame.in { top: -{{ $margin['top'] - 10.8 }}mm; left: -{{ $margin['left'] - 10.8 }}mm; width: {{ $page[0] - 21.6 }}mm; height: {{ $page[1] - 21.6 }}mm; border-width: 0.2mm; }
        .crest { text-align: center; }
        .crest img { max-height: 20mm; max-width: 70mm; }
        .crest .mono { margin: 0 auto; border-radius: 6mm; font-size: 18pt; }
        .crest .co { margin-top: 2.5mm; font-size: 19pt; font-weight: bold; line-height: 1.2; }
        .crest .reach { margin-top: 1.4mm; font-size: 8.8pt; line-height: 1.5; color: #4c5753; }
        .crest .orn { width: 40mm; height: 0.5mm; margin: 5mm auto 0; background: {{ $accent }}; }
        @if ($serif)
            .facts { width: 78%; margin: 0 auto; }
            .facts td { padding: 1.5mm 0; border-top: 0; border-bottom: 0.2mm solid #cbd3cf; }
            .facts .label { width: 40%; font-size: 11pt; color: #4c5753; }
            .facts strong { font-size: 11pt; }
            .foot { border-top: 0; bottom: -11mm; text-align: center; }
        @endif
    </style>
</head>
<body>
    @if ($letterhead)
        <img class="paper" src="{{ $letterhead }}" alt="">
    @elseif ($look === 'classic')
        <div class="frame"></div>
        <div class="frame in"></div>
    @endif
    <div class="foot">
        @if ($serif)
            {{ $day }}. Reference <span @class(['wide' => $wide($letter->number)])>{{ $letter->number }}</span>. {{ $letter->code ? 'HR confirms this letter with the code '.$letter->code.'.' : 'Not issued yet.' }}
        @else
            <table>
                <tr>
                    <td><span @class(['wide' => $wide($workspace->name.$letter->number)])>{{ $workspace->name }}, {{ $letter->number }}</span></td>
                    <td class="right">{{ $letter->code ? 'HR confirms this letter with the code '.$letter->code : 'Not issued yet' }}</td>
                </tr>
            </table>
        @endif
    </div>

    @if (! $letterhead && $look === 'modern')
        @include('paper.letterhead')
    @elseif (! $letterhead && $look === 'classic')
        <div class="crest">
            @if ($logo)
                <img src="{{ $logo }}" alt="">
            @else
                <div class="mono"><span @class(['wide' => $wide(mb_substr($workspace->name, 0, 1))])>{{ mb_strtoupper(mb_substr($workspace->name, 0, 1)) }}</span></div>
            @endif
            <div class="co"><span @class(['wide' => $wide($workspace->name)])>{{ $workspace->name }}</span></div>
            <div class="reach">
                @foreach (array_filter([str_replace(["\r\n", "\n"], ', ', (string) $about['address']), implode(', ', array_filter([$about['phone'], $about['email'], $about['website']])), $about['registration']]) as $line)
                    <div><span @class(['wide' => $wide($line)])>{{ $line }}</span></div>
                @endforeach
            </div>
            <div class="orn"></div>
        </div>
    @endif

    @if (! $serif || $to)
        <table class="meta">
            <tr>
                <td>
                    @foreach ($to as $line)
                        <div @class(['who' => $loop->first])><span @class(['wide' => $wide($line)])>{{ $line }}</span></div>
                    @endforeach
                </td>
                @unless ($serif)
                    <td class="on">
                        <table>
                            <tr><td class="label">Date</td><td>{{ $day }}</td></tr>
                            <tr><td class="label">Reference</td><td><span @class(['wide' => $wide($letter->number)])>{{ $letter->number }}</span></td></tr>
                        </table>
                    </td>
                @endunless
            </tr>
        </table>
    @endif
    @if ($letter->status === 'cancelled')
        <div class="state">Withdrawn. This letter is no longer valid.</div>
    @endif

    <div class="title"><span @class(['wide' => $wide($letter->name)])>{{ $letter->name }}</span></div>

    @if ($facts)
        <table class="facts">
            @foreach (array_chunk($facts, $across) as $row)
                <tr>
                    @foreach ($row as $fact)
                        @if ($serif)
                            <td class="label">{{ $fact['label'] }}</td>
                            <td><strong><span @class(['wide' => $wide($fact['value'])])>{!! filled($fact['value']) ? e($fact['value']) : '&nbsp;' !!}</span></strong></td>
                        @else
                            <td style="width: {{ 100 / $across }}%"><span class="label">{{ $fact['label'] }}</span><strong><span @class(['wide' => $wide($fact['value'])])>{!! filled($fact['value']) ? e($fact['value']) : '&nbsp;' !!}</span></strong></td>
                        @endif
                    @endforeach
                    @for ($empty = count($row); $empty < $across; $empty++)
                        <td></td>
                    @endfor
                </tr>
            @endforeach
        </table>
    @endif

    <div class="text">
        @foreach ($paragraphs as $paragraph)
            <p @class(['wide' => $wide($paragraph)])>{!! preg_replace('/\{[a-z_]+\}|\[[^\]\[\n]{3,80}\]/', '<span class="gap">'.str_repeat('&nbsp;', 26).'</span>', nl2br(e($paragraph))) !!}</p>
        @endforeach
    </div>

    <table class="close">
        <tr>
            <td class="side">{{ $to ? 'Yours sincerely,' : 'For the company,' }}</td>
            <td class="gutter"></td>
            <td class="side">{{ $signs ? 'Signed by the employee,' : '' }}</td>
        </tr>
        <tr>
            <td class="line"></td>
            <td></td>
            <td class="line"></td>
        </tr>
        <tr>
            <td>
                <div class="name"><span @class(['wide' => $wide($letter->signer_name)])>{{ $letter->signer_name }}</span></div>
                <div><span @class(['wide' => $wide($letter->signer_title.$workspace->name)])>{{ collect([$letter->signer_title, $workspace->name])->filter()->implode(', ') }}</span></div>
            </td>
            <td></td>
            <td>
                @if ($signs)
                    <div class="name"><span @class(['wide' => $wide($signs)])>{{ $signs }}</span></div>
                    <div>Date:</div>
                @else
                    <div class="name" style="font-weight: normal; color: #66716c">Company stamp</div>
                @endif
            </td>
        </tr>
    </table>
</body>
</html>
