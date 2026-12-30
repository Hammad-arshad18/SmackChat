<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:0;background:#f5f3ec;font-family:Arial,Helvetica,sans-serif;color:#26241f;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:32px 16px;">
        <tr><td align="center">
            <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #e3ded1;border-radius:18px;">
                <tr><td style="padding:28px 32px 0;">
                    <p style="margin:0 0 18px;font-size:12px;letter-spacing:2px;color:#0e7c66;font-weight:bold;text-transform:uppercase;">{{ $company }}</p>
                    @foreach ($lines as $line)
                        @if (trim($line) === '')
                            <div style="height:12px;line-height:12px;">&nbsp;</div>
                        @else
                            <p style="margin:0;font-size:15px;line-height:1.6;">{{ $line }}</p>
                        @endif
                    @endforeach
                </td></tr>
                @if ($details)
                    <tr><td style="padding:22px 32px 0;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f7f5ee;border:1px solid #e9e4d6;border-radius:14px;">
                            @foreach ($details as $detail)
                                <tr>
                                    <td style="padding:11px 16px;font-size:13px;color:#756d5d;width:38%;vertical-align:top;{{ $loop->last ? '' : 'border-bottom:1px solid #e9e4d6;' }}">{{ $detail['label'] }}</td>
                                    <td style="padding:11px 16px;font-size:14px;font-weight:bold;color:#26241f;vertical-align:top;{{ $loop->last ? '' : 'border-bottom:1px solid #e9e4d6;' }}">{{ $detail['value'] }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </td></tr>
                @endif
                @if ($actions)
                    <tr><td style="padding:24px 32px 0;">
                        <table role="presentation" cellpadding="0" cellspacing="0"><tr>
                            @foreach ($actions as $action)
                                <td style="padding:0 10px 8px 0;">
                                    <a href="{{ $action['url'] }}" style="display:inline-block;padding:12px 22px;border-radius:999px;font-size:14px;font-weight:bold;text-decoration:none;{{ empty($action['quiet']) ? 'background:#0e7c66;color:#ffffff;border:1px solid #0e7c66;' : 'background:#ffffff;color:#26241f;border:1px solid #cfc8b6;' }}">{{ $action['label'] }}</a>
                                </td>
                            @endforeach
                        </tr></table>
                        <p style="margin:6px 0 0;font-size:12px;line-height:1.6;color:#928875;">Each button opens a page where you confirm your answer. Nothing is decided by opening it. You can also reply to this email.</p>
                    </td></tr>
                @endif
                <tr><td style="padding:24px 32px 28px;">
                    <p style="margin:0;padding-top:16px;border-top:1px solid #eee9db;font-size:12px;line-height:1.6;color:#928875;">Sent by {{ $replyName }} at {{ $company }}. Replies to this email go to them.</p>
                </td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
