<h2>Time</h2>
<table class="lines">
    @foreach ($time as $label => $value)
        <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
    @endforeach
</table>
