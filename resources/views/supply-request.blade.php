<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Supplies request {{ $request->number }}</title>
    <style>
        /* dompdf knows no flexbox or grid, so columns are tables. */
        @page { margin: 13mm 14mm 15mm; }
        body { font-family: Helvetica, "DejaVu Sans", sans-serif; font-size: 11.5px; line-height: 1.35; color: #1d2421; }
        .wide { font-family: "DejaVu Sans"; font-size: 92%; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; text-align: left; vertical-align: top; }
        .center { text-align: center; }
        .right { text-align: right; }
        .head td { vertical-align: middle; padding-bottom: 10px; border-bottom: 2px solid #1d2421; }
        .head img { max-height: 44px; max-width: 180px; }
        .company { font-size: 16px; font-weight: bold; }
        .number { font-size: 16px; font-weight: bold; }
        h1 { margin: 14px 0 12px; font-size: 17px; text-align: center; }
        .state { margin: 0 0 12px; padding: 7px; border: 1.5px solid #b4541a; text-align: center; font-size: 13px; font-weight: bold; color: #b4541a; }
        .facts td { width: 50%; padding: 4px 14px 4px 0; }
        .items { margin-top: 10px; }
        .items th, .items td { padding: 5px 7px; border: 1px solid #8d9691; }
        .items th { background: #eef1ef; }
        .items tr { page-break-inside: avoid; }
        .parts { margin-top: 14px; page-break-inside: avoid; }
        .parts > tbody > tr > td { width: 50%; padding: 10px 12px 12px; border: 1px solid #8d9691; }
        h2 { margin: 0 0 7px; font-size: 12.5px; }
        .line { margin-top: 6px; }
        .line td { padding-top: 5px; vertical-align: bottom; }
        .line .name { width: 1%; padding-right: 6px; white-space: nowrap; }
        .line .blank { height: 15px; border-bottom: 1px solid #1d2421; }
        .stamp { margin-top: 4px; padding: 8px 10px; border: 1.5px solid #1d7a4f; color: #14573a; }
        .stamp .by { font-size: 9.5px; }
        .stamp .who { font-size: 15px; font-weight: bold; }
        .stamp .code { margin-top: 3px; font-size: 9.5px; }
        .note { margin-top: 7px; }
    </style>
</head>
<body>
    @php
        $day = fn ($date) => $date->format('j F Y');
        // When something was pressed, by the clock of the company.
        $time = fn ($moment) => $moment->copy()->timezone($workspace->timezone)->format('j F Y, H:i');
        $zone = $request->decided_at?->copy()->timezone($workspace->timezone)->format('\U\T\CP');
        $state = match ($request->status) {
            'pending' => 'Not approved yet',
            'rejected' => 'Declined',
            'cancelled' => 'Cancelled',
            default => null,
        };
        $issue = [
            ['Request Number:', $request->number],
            ['Items Issued On:', $request->issued_at ? $time($request->issued_at) : null],
            ['Issued By (Store/Admin):', $request->issuer_name],
            ['Received By (Employee):', $request->receiver_name],
            ['Received On:', $request->received_at ? $time($request->received_at) : null],
        ];
        $money = [
            ['Cashier Name:', $request->cashier_name],
            ['Date:', $request->released_at ? $time($request->released_at) : null],
            ['Amount Released:', $amount],
            ['Amount in words:', $words],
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
                <div>Request Number</div>
                <div class="number"><span @class(['wide' => $wide($request->number)])>{{ $request->number }}</span></div>
            </td>
        </tr>
    </table>
    <h1>Internal Office Supplies Request Form</h1>
    @if ($state)
        <div class="state">{{ $state }}</div>
    @endif
    <table class="facts">
        @foreach ([
            [['Requested By (Employee Name):', $request->requester_name], ['Department:', $request->department]],
            [['Employee ID (if applicable):', $request->employee_number], ['Date of Request:', $day($request->requested_on)]],
        ] as $row)
            <tr>
                @foreach ($row as [$label, $value])
                    <td>{{ $label }} <strong><span @class(['wide' => $wide($value)])>{{ $value ?? '–' }}</span></strong></td>
                @endforeach
            </tr>
        @endforeach
    </table>
    <table class="items">
        <thead>
            <tr>
                <th style="width: 40%">Item Description</th>
                <th class="center" style="width: 12%">Quantity</th>
                <th class="center" style="width: 14%">Urgency</th>
                <th style="width: 34%">Remarks</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($request->items as $item)
                <tr>
                    <td><span @class(['wide' => $wide($item->name)])>{{ $item->name }}</span></td>
                    <td class="center">{{ $item->quantity }}</td>
                    <td class="center">{{ ucfirst((string) $item->urgency) }}</td>
                    <td><span @class(['wide' => $wide($item->remarks)])>{{ $item->remarks }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <table class="parts">
        <tbody>
            <tr>
                <td>
                    <h2>Approval Section</h2>
                    @if ($request->approval_code)
                        <div class="stamp">
                            <div class="by">Digitally approved by</div>
                            <div class="who"><span @class(['wide' => $wide($request->decider_name)])>{{ $request->decider_name }}</span></div>
                            @if ($request->decider_title)
                                <div><span @class(['wide' => $wide($request->decider_title)])>{{ $request->decider_title }}</span></div>
                            @endif
                            <div>{{ $time($request->decided_at) }} ({{ $zone }})</div>
                            <div class="code">Verification code: <strong>{{ $request->approval_code }}</strong></div>
                        </div>
                    @elseif ($request->decided_at)
                        <div>Declined by <strong><span @class(['wide' => $wide($request->decider_name)])>{{ $request->decider_name }}</span></strong></div>
                        <div>{{ $time($request->decided_at) }}</div>
                    @else
                        <div>No approval has been given.</div>
                    @endif
                    @if ($request->decision_note)
                        <div class="note"><span @class(['wide' => $wide($request->decision_note)])>{{ $request->decision_note }}</span></div>
                    @endif
                </td>
                <td>
                    <h2>For Admin Use Only</h2>
                    @include('supply-request-lines', ['lines' => $issue])
                </td>
            </tr>
            @if ($cashier)
                <tr>
                    <td colspan="2">
                        <h2>Cashier</h2>
                        @include('supply-request-lines', ['lines' => $money])
                    </td>
                </tr>
            @endif
        </tbody>
    </table>
</body>
</html>
