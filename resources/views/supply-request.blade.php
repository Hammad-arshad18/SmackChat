<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Supplies request {{ $request->number }}</title>
    <style>
        @page { margin: 16mm 17mm 22mm; }
        @include('paper.style')
        .cols td { width: 47%; }
        .cols .gutter { width: 6%; }
        .line td { padding-top: 2mm; vertical-align: bottom; }
        .line .name { width: 1%; padding-right: 3mm; white-space: nowrap; color: #4c5753; }
        .line .blank { height: 6mm; border-bottom: 0.2mm solid #8d9691; }
        .stamp { padding: 3mm 4mm; border-left: 1.2mm solid #1d7a4f; background: #eef7f2; }
        .stamp .who { font-size: 12.5pt; font-weight: bold; }
        .stamp .code { margin-top: 1mm; font-size: 8pt; }
        .note { margin-top: 2.5mm; }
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
            ['Items issued on', $request->issued_at ? $time($request->issued_at) : null],
            ['Issued by', $request->issuer_name],
            ['Received by', $request->receiver_name],
            ['Received on', $request->received_at ? $time($request->received_at) : null],
        ];
        $money = [
            ['Cashier', $request->cashier_name],
            ['Date', $request->released_at ? $time($request->released_at) : null],
            ['Amount released', $amount],
            ['Amount in words', $words],
        ];
    @endphp
    <div class="foot"><table><tr><td><span @class(['wide' => $wide($workspace->name.$request->number)])>{{ $workspace->name }}, supplies request {{ $request->number }}</span></td></tr></table></div>
    @include('paper.letterhead')
    <table class="doc">
        <tr>
            <td><h1>Office supplies request</h1></td>
            <td class="right"><span class="label">Request number</span><div class="no"><span @class(['wide' => $wide($request->number)])>{{ $request->number }}</span></div></td>
        </tr>
    </table>
    @if ($state)
        <div class="state">{{ $state }}</div>
    @endif
    <table class="facts">
        <tr>
            @foreach (['Requested by' => $request->requester_name, 'Department' => $request->department, 'Employee ID' => $request->employee_number, 'Date' => $day($request->requested_on)] as $label => $value)
                <td style="width: 25%"><span class="label">{{ $label }}</span><strong><span @class(['wide' => $wide($value)])>{{ $value ?? '–' }}</span></strong></td>
            @endforeach
        </tr>
    </table>
    <table class="items">
        <thead>
            <tr>
                <th style="width: 40%">Item</th>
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
    <table class="part cols">
        <tbody>
            <tr>
                <td>
                    <h2>Approval</h2>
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
                <td class="gutter"></td>
                <td>
                    <h2>For the office</h2>
                    @include('supply-request-lines', ['lines' => $issue])
                </td>
            </tr>
        </tbody>
    </table>
    @if ($cashier)
        <div class="part">
            <h2>Cashier</h2>
            @include('supply-request-lines', ['lines' => $money])
        </div>
    @endif
</body>
</html>
