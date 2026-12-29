@php($name = '<span'.($wide($workspace->name) ? ' class="wide"' : '').'>'.e($workspace->name).'</span>')
@if ($logo)
    <table class="logo"><tr><td class="mark"><div @class(['plate' => ! $framed])><img src="{{ $logo }}" alt=""></div></td><td><strong>{!! $name !!}</strong></td></tr></table>
@else
    <strong>{!! $name !!}</strong>
@endif
