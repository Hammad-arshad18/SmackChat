@php
    $about = $workspace->paperDetails();
    $reach = array_filter([...preg_split('/\R/', (string) $about['address']), $about['phone'], $about['email'], $about['website']], filled(...));
@endphp
<table class="lh">
    <tr>
        @if ($logo)
            <td>
                <img src="{{ $logo }}" alt="">
                <div class="reg"><span @class(['wide' => $wide($workspace->name.$about['registration'])])>{{ $workspace->name }}@if ($about['registration']), {{ $about['registration'] }}@endif</span></div>
            </td>
        @else
            <td class="sign-cell"><div class="mono"><span @class(['wide' => $wide(mb_substr($workspace->name, 0, 1))])>{{ mb_strtoupper(mb_substr($workspace->name, 0, 1)) }}</span></div></td>
            <td>
                <div class="co"><span @class(['wide' => $wide($workspace->name)])>{{ $workspace->name }}</span></div>
                @if ($about['registration'])
                    <div class="reg"><span @class(['wide' => $wide($about['registration'])])>{{ $about['registration'] }}</span></div>
                @endif
            </td>
        @endif
        <td class="reach">
            @foreach ($reach as $line)
                <div><span @class(['wide' => $wide($line)])>{{ $line }}</span></div>
            @endforeach
        </td>
    </tr>
</table>
<div class="rule"><div></div></div>
