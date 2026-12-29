<div @class(['part' => $stacked])>
    <h2>{{ $side['title'] }}</h2>
    <table class="lines">
        @forelse ($side['lines'] as $line)
            <tr>
                <td><span @class(['wide' => $wide($line['label'])])>{{ $line['label'] }}</span>@if ($how = $details($line))<div class="how"><span @class(['wide' => $wide($how)])>{{ $how }}</span></div>@endif</td>
                <td class="num">{{ $amount($line['amount']) }}</td>
            </tr>
        @empty
            <tr><td class="how" colspan="2">Nothing this time.</td></tr>
        @endforelse
        <tr class="total"><td>Total</td><td class="num">{{ $slip->currency }} {{ $amount($side['total']) }}</td></tr>
    </table>
</div>
