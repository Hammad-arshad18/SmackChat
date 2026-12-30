<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:0;background:#f5f3ec;font-family:Arial,sans-serif;color:#26241f;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:32px 16px;">
        <tr><td align="center">
            <table role="presentation" width="520" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border:1px solid #e3ded1;border-radius:18px;padding:32px;">
                <tr><td>
                    <p style="margin:0 0 16px;font-size:12px;letter-spacing:2px;color:#0e7c66;font-weight:bold;text-transform:uppercase;">{{ $company }}</p>
                    @foreach ($lines as $line)
                        @if (trim($line) === '')
                            <div style="height:12px;line-height:12px;">&nbsp;</div>
                        @else
                            <p style="margin:0;font-size:14px;line-height:1.6;">{{ $line }}</p>
                        @endif
                    @endforeach
                </td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
