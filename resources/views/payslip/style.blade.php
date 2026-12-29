{{-- dompdf knows no flexbox, grid or variables, so columns are tables and colours are written out. Sizes are points and millimetres: this is paper. --}}
@php($serif = $design['font'] === 'serif')
/* The foot stands in the margin, nine millimetres above what the letterhead has there. */
@page { margin: {{ $design['top'] }}mm {{ $design['right'] }}mm {{ $design['bottom'] + 9 }}mm {{ $design['left'] }}mm; }
body { margin: 0; font-family: {!! $serif ? 'Times, "DejaVu Serif", serif' : 'Helvetica, "DejaVu Sans", sans-serif' !!}; font-size: 9pt; line-height: 1.35; color: #141a24; }
/* Words with letters Helvetica lacks, whole: two fonts inside one name look broken. */
.wide { font-family: "DejaVu {{ $serif ? 'Serif' : 'Sans' }}"; font-size: 91%; }
table { width: 100%; border-collapse: collapse; }
td, th { padding: 0; text-align: left; vertical-align: top; font-weight: normal; }
.end { text-align: right; }
.middle { text-align: center; }
.num { width: 1%; padding-left: 3mm; text-align: right; white-space: nowrap; }
.grey, .how { color: #646c7a; }
.how { font-size: 7.6pt; line-height: 1.3; }
h2 { margin: 0 0 2.2mm; font-size: 12pt; line-height: 1.2; letter-spacing: -0.2pt; }

.paper { position: fixed; z-index: -1; top: -{{ $design['top'] }}mm; left: -{{ $design['left'] }}mm; width: {{ $page['width'] }}mm; height: {{ $page['height'] }}mm; }
.foot { position: fixed; bottom: -8mm; height: 5mm; left: 0; right: 0; padding-top: 2.2mm; border-top: 0.2mm solid #dfe3ea; font-size: 7pt; color: #646c7a; }
.small { font-family: "DejaVu {{ $serif ? 'Serif' : 'Sans' }}"; font-size: 6.2pt; }

.top td { vertical-align: middle; }
.top strong { font-size: 11pt; line-height: 1.25; }
/* A logo without a background of its own stands on white, like on any other paper: a dark one would be lost on the colour. */
.logo .mark { width: 1%; padding-right: 3.5mm; }
.logo img { max-width: 42mm; max-height: 12mm; }
.plate { padding: 1.6mm 2mm; background: #ffffff; border-radius: 1.4mm; }
.draft { display: inline-block; margin-top: 1.5mm; padding: 0.7mm 2.4mm 0.9mm; background: #f0b545; border-radius: 1mm; font-size: 7.6pt; font-weight: bold; color: #141a24; }
.pay { width: 62%; }
.net { font-weight: bold; line-height: 1.02; letter-spacing: -1.4pt; white-space: nowrap; }
.currency { font-size: 15pt; letter-spacing: 0; }
.person .name { margin: 0.8mm 0; font-size: 14pt; font-weight: bold; line-height: 1.2; }
.bar { display: block; width: 100%; height: 5mm; margin-top: 8mm; }
.shares { margin-top: 2.6mm; }
.shares table td { font-size: 8.6pt; line-height: 1.35; }
.shares .dot { width: 4.4mm; padding-top: 1mm; }
.shares .dot div { width: 2.5mm; height: 2.5mm; border-radius: 0.6mm; }

@if ($onColour)
    /* The whole top of the page in the company's colour, out to the edges of the paper. */
    .head { margin: -{{ $design['top'] }}mm -{{ $design['right'] }}mm 0 -{{ $design['left'] }}mm; padding: 12mm {{ $design['right'] }}mm 9mm {{ $design['left'] }}mm; background: {{ $design['accent'] }}; color: #ffffff; }
    .card { margin-top: 11mm; }
    .quiet, .currency { color: {{ $design['soft'] }}; }
@else
    .top strong { font-size: 15pt; }
    .quiet { color: #4c5563; }
    .card { margin-top: 5mm; }
    .net, .currency { color: {{ $design['accent'] }}; }
    .bar { height: 3.6mm; margin-top: 5mm; }
    @if ($design['look'] === 'filled')
        .card { padding: 5mm 5.5mm 4.5mm; background: {{ $design['tint'] }}; border-radius: 2mm; }
    @elseif ($design['look'] === 'lined')
        .card { padding: 4.5mm 0 4mm; border-top: 0.6mm solid {{ $design['accent'] }}; border-bottom: 0.25mm solid {{ $design['accent'] }}; }
    @endif
@endif

.facts { margin-top: {{ $onColour ? 6 : 4 }}mm; }
.facts td { padding-right: 4mm; font-size: 8pt; }
.facts strong { font-size: 9pt; }

.columns { margin-top: {{ $onColour ? 8 : 5.5 }}mm; }
.column { width: 47%; }
.gap { width: 6%; }
.part { margin-top: {{ $onColour ? 8 : 5.5 }}mm; }
.lines tr { page-break-inside: avoid; }
.lines td { padding-top: {{ $onColour ? 1.8 : 1.3 }}mm; padding-bottom: {{ $onColour ? 1.8 : 1.3 }}mm; border-top: 0.2mm solid #dfe3ea; }
.lines .total td { border-top: 0.45mm solid #141a24; font-weight: bold; }

/* Short enough to stay in one piece: it goes to the next page whole. */
.month, .whole { page-break-inside: avoid; }
.beside { width: 46mm; padding-left: 8mm; }
.calendar { table-layout: fixed; }
.calendar th { padding: 0 0 0.8mm 1.4mm; font-size: 7pt; color: #646c7a; }
.day { height: {{ $onColour ? 7.6 : 6.6 }}mm; margin: 0 1.1mm 1.1mm 0; padding: 0.8mm 0 0 1.4mm; background: #f4f5f8; border-radius: 1mm; line-height: 1.12; }
.day span { font-size: 6.6pt; color: #646c7a; }
.word { font-size: 7.8pt; font-weight: bold; }
.tight { font-size: 5.8pt; }
.late { background: {{ $design['tint'] }}; color: {{ $design['accent'] }}; }
.early { background: #fdf0d3; color: #6d4a06; }
/* The line stands outside of what it goes around. */
.day.unpaid-leave { height: {{ ($onColour ? 7.6 : 6.6) - 0.6 }}mm; }
.key.unpaid-leave { width: 2.4mm; height: 2.4mm; }
.unpaid-leave { border: 0.3mm solid #141a24; background: #ffffff; color: #141a24; }
.absence, .absence span { background: #141a24; color: #ffffff; }
.legend { margin-top: 1mm; font-size: 7.4pt; color: #646c7a; }
.legend span { margin-right: 5mm; }
.key { display: inline-block; width: 3mm; height: 3mm; margin-right: 1.4mm; border-radius: 0.7mm; vertical-align: middle; }

.across td { font-size: 8pt; }
.across strong { font-size: 10pt; }
.dates td { padding: 0.8mm 0; }
.dates .much { width: 12%; padding-right: 6mm; text-align: right; white-space: nowrap; font-weight: bold; }
