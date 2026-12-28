{{-- What is not known yet is a line to fill in by hand. --}}
<table class="line">
    @foreach ($lines as [$label, $value])
        <tr>
            <td class="name">{{ $label }}</td>
            <td @class(['blank' => $value === null])><strong><span @class(['wide' => $wide($value)])>{{ $value }}</span></strong></td>
        </tr>
    @endforeach
</table>
