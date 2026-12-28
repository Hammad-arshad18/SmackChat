{{-- Tables and inline styles: Outlook and Gmail drop most of the rest. The pictures travel
     inside the email, so they show without "load images", and every one of them has words beside it. --}}
@php($font = "font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;")
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>Join {{ $workspaceName }} on SmackChat</title>
    <style>
        @media (max-width: 520px) {
            .pad { padding-left: 24px !important; padding-right: 24px !important; }
            .title { font-size: 25px !important; }
            .stack { display: block !important; width: 100% !important; padding-left: 0 !important; }
            .stack-qr { padding-bottom: 20px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#f5f3ec;color:#17181c;{{ $font }}">
    <div style="display:none;max-height:0;overflow:hidden;">{{ $inviterName }} invited you. The invitation is open until {{ $expires }}.</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f5f3ec">
        <tr><td align="center" style="padding:32px 12px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">
                <tr><td class="pad" style="padding:0 40px 18px;">
                    <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
                        <td style="padding-right:10px;"><img src="{{ $message->embed(public_path('brand/logo-mark-128.png')) }}" width="32" height="32" alt="" style="display:block;border:0;"></td>
                        <td style="{{ $font }}font-size:18px;font-weight:700;color:#17181c;">SmackChat</td>
                    </tr></table>
                </td></tr>

                <tr><td bgcolor="#ffffff" style="background-color:#ffffff;border:1px solid #e3ded1;border-radius:16px;">
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                        <tr><td class="pad" style="padding:40px 40px 36px;{{ $font }}">
                            <h1 class="title" style="margin:0 0 14px;font-size:29px;line-height:1.25;font-weight:700;letter-spacing:-0.4px;color:#17181c;">Join {{ $workspaceName }} on SmackChat</h1>
                            <p style="margin:0 0 28px;font-size:16px;line-height:1.6;color:#4d4a42;"><strong style="color:#17181c;">{{ $inviterName }}</strong> invited you to the team's place for chat, calls and working hours.</p>
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
                                <td bgcolor="#0e7c66" style="background-color:#0e7c66;border-radius:10px;">
                                    <a href="{{ $url }}" style="display:inline-block;padding:15px 30px;{{ $font }}font-size:16px;line-height:1.2;font-weight:700;color:#ffffff;text-decoration:none;">Accept invitation</a>
                                </td>
                            </tr></table>
                            <p style="margin:24px 0 0;font-size:14px;line-height:1.6;color:#6b6455;">For {{ $email }}, to join as {{ $role }}.<br>Works once, until {{ $expires }}.</p>
                        </td></tr>

                        @if ($playStoreUrl)
                            <tr><td class="pad" style="padding:32px 40px 36px;border-top:1px solid #e3ded1;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
                                    <td class="stack stack-qr" width="148" valign="top">
                                        <a href="{{ $playStoreUrl }}"><img src="{{ $message->embed(public_path('brand/play-store-qr.png')) }}" width="146" height="146" alt="QR code for SmackChat on Google Play" style="display:block;border:1px solid #e3ded1;border-radius:10px;"></a>
                                    </td>
                                    <td class="stack" valign="top" style="padding-left:28px;{{ $font }}">
                                        <h2 style="margin:0 0 8px;font-size:18px;line-height:1.35;font-weight:700;color:#17181c;">Get the Android app</h2>
                                        <p style="margin:0 0 10px;font-size:14px;line-height:1.6;color:#4d4a42;">Scan the code with your phone, or open <a href="{{ $playStoreUrl }}" style="color:#0a6356;font-weight:700;text-decoration:underline;">SmackChat on Google&nbsp;Play</a>.</p>
                                        <p style="margin:0;font-size:14px;line-height:1.6;color:#4d4a42;">After you accept, sign in there with this company address:<br><a href="{{ $address }}" style="color:#17181c;font-weight:700;text-decoration:none;word-break:break-all;">{{ $address }}</a></p>
                                    </td>
                                </tr></table>
                            </td></tr>
                        @endif
                    </table>
                </td></tr>

                <tr><td class="pad" style="padding:24px 40px 0;{{ $font }}font-size:13px;line-height:1.6;color:#6b6455;">
                    <p style="margin:0 0 14px;">Button not working? Open this link:<br><a href="{{ $url }}" style="color:#0a6356;word-break:break-all;">{{ $url }}</a></p>
                    <p style="margin:0;">You did not expect this? You can ignore this email. Do not forward it: the link lets whoever has it join as you.</p>
                </td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
