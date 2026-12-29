{{-- What the company's papers have in common. dompdf knows no flexbox, grid or variables, so columns are tables and the colour is written out. Sizes are points and millimetres: this is paper. --}}
* { box-sizing: border-box; }
body { margin: 0; font-family: {!! ($serif ?? false) ? 'Times, "DejaVu Serif", serif' : 'Helvetica, "DejaVu Sans", sans-serif' !!}; font-size: 9pt; line-height: 1.4; color: #1c2321; }
.wide { font-family: "DejaVu {{ ($serif ?? false) ? 'Serif' : 'Sans' }}"; font-size: 91%; }
table { width: 100%; border-collapse: collapse; }
td, th { padding: 0; text-align: left; vertical-align: top; font-weight: normal; }
.right { text-align: right; }
.center { text-align: center; }

/* The head: the logo, or the first letter where there is none, and where to reach the company. */
.lh td { vertical-align: middle; }
.lh img { max-height: 15mm; max-width: 58mm; }
.lh .sign-cell { width: 15.5mm; }
.mono { width: 12mm; height: 12mm; background: {{ $accent }}; color: #ffffff; text-align: center; font-size: 17pt; font-weight: bold; line-height: 10mm; border-radius: 1.6mm; }
.lh .co { font-size: 14pt; font-weight: bold; line-height: 1.2; letter-spacing: -0.1pt; }
.lh .reg { margin-top: 0.6mm; font-size: 7pt; color: #66716c; }
.lh .reach { width: 74mm; text-align: right; font-size: 7.6pt; line-height: 1.55; color: #4c5753; }
.rule { height: 0.7mm; margin-top: 5.5mm; border-bottom: 0.25mm solid #cbd3cf; }
.rule div { width: 24mm; height: 0.7mm; background: {{ $accent }}; }

.doc { margin-top: 8mm; }
.doc td { vertical-align: bottom; }
.doc h1 { margin: 0; font-size: 19pt; line-height: 1.15; letter-spacing: -0.3pt; }
.doc .no { font-size: 11pt; font-weight: bold; }
.label { font-size: 7.4pt; color: #66716c; }
.state { margin-top: 6mm; padding: 2.6mm 4mm; border-left: 1.2mm solid #b4541a; background: #fdf1ea; font-size: 10.5pt; font-weight: bold; color: #8f3f10; }

/* Details in a grid, a line above each: it holds together without boxes. */
.facts { margin-top: 6mm; }
.facts td { padding: 2.1mm 5mm 2.6mm 0; border-top: 0.25mm solid #cbd3cf; }
.facts strong { display: block; margin-top: 0.3mm; font-size: 9.6pt; line-height: 1.35; }

.items { margin-top: 7mm; }
.items th { padding: 0 3mm 1.8mm 0; border-bottom: 0.5mm solid {{ $accent }}; font-size: 7.8pt; color: #4c5753; }
.items td { padding: 2.3mm 3mm 2.3mm 0; border-bottom: 0.2mm solid #dde2df; }
.items tr { page-break-inside: avoid; }
h2 { margin: 0 0 2mm; font-size: 10pt; line-height: 1.3; }
.part { margin-top: 8mm; page-break-inside: avoid; }
.foot { position: fixed; left: 0; right: 0; bottom: -13mm; height: 9mm; padding-top: 2mm; border-top: 0.2mm solid #cbd3cf; font-size: 7pt; line-height: 1.4; color: #66716c; }
