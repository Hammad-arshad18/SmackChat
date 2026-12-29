<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:0;background:#f5f3ec;font-family:Arial,sans-serif;color:#26241f;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:32px 16px;">
        <tr><td align="center">
            <table role="presentation" width="480" cellpadding="0" cellspacing="0" style="max-width:480px;background:#ffffff;border:1px solid #e3ded1;border-radius:18px;padding:32px;">
                <tr><td>
                    <p style="margin:0 0 8px;font-size:12px;letter-spacing:2px;color:#0e7c66;font-weight:bold;">SMACKCHAT</p>
                    <h1 style="margin:0 0 12px;font-size:24px;letter-spacing:-0.5px;">Choose a new password</h1>
                    <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#756d5d;">{{ $workspaceName }} reset your SmackChat password. {{ $signedOut ? 'Your old password no longer works, and you were signed out on every device.' : 'Your old password works until you choose a new one.' }}</p>
                    <p style="margin:0 0 20px;"><a href="{{ $url }}" style="display:inline-block;padding:13px 22px;background:#0e7c66;border-radius:12px;color:#ffffff;font-size:15px;font-weight:bold;text-decoration:none;">Choose a new password</a></p>
                    <p style="margin:0;font-size:12px;line-height:1.6;color:#928875;">The link works once, for {{ $validMinutes }} minutes. If it has run out, choose "Forgot password" on the sign-in page to get another. Do not forward this email: the link lets whoever has it set your password.</p>
                </td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
