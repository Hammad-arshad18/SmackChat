<div class="part whole">
    <h2>Paid by the company on top</h2>
    <table class="lines">
        @foreach ($employer as $line)
            <tr>
                <td><span @class(['wide' => $wide($line['label'])])>{{ $line['label'] }}</span>@if ($line['how'])<div class="how">{{ $line['how'] }}</div>@endif</td>
                <td class="num">{{ $amount($line['amount']) }}</td>
            </tr>
        @endforeach
    </table>
    <div class="how">This is not taken from the pay above.</div>
</div>
