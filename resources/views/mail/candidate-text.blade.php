{!! implode("\n", $lines) !!}
@if ($details)

@foreach ($details as $detail)
{!! $detail['label'] !!}: {!! $detail['value'] !!}
@endforeach
@endif
@if ($actions)

@foreach ($actions as $action)
{!! $action['label'] !!}: {!! $action['url'] !!}
@endforeach
Each link opens a page where you confirm your answer. You can also reply to this email.
@endif

Sent by {!! $replyName !!} at {!! $company !!}. Replies to this email go to them.
