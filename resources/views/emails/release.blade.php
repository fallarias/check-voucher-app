<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{{ $t['headline'] }}</title>
</head>
<body style="margin:0;padding:0;background:#eef1f6;">
  <div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $t['headline'] }}</div>
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1f6;padding:24px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;overflow:hidden;font-family:'Segoe UI',Arial,Helvetica,sans-serif;">

        <tr><td style="background:#14274e;padding:26px 32px;border-bottom:3px solid #d4a53a;">
          <div style="color:#ffffff;font-size:20px;font-weight:700;">Voucher Tracker</div>
          <div style="color:#b9c4de;font-size:13px;margin-top:2px;">Check's Status Update</div>
        </td></tr>

        <tr><td style="padding:32px 32px 8px;">
          <span style="display:inline-block;padding:4px 14px;border-radius:999px;background:{{ $t['soft'] }};color:{{ $t['tone'] }};font-size:13px;font-weight:700;">{{ $t['badge'] }}</span>
          <h1 style="margin:14px 0 6px;font-size:22px;line-height:1.3;color:#1c2540;">{{ $t['headline'] }}</h1>
          <p style="margin:0;font-size:15px;line-height:1.6;color:#4a5573;">Good Day {{ $name }},</p>
          <p style="margin:10px 0 0;font-size:15px;line-height:1.6;color:#4a5573;">{{ $t['message'] }}</p>
        </td></tr>

        <tr><td style="padding:20px 32px 8px;">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e4e8f0;">
            @foreach ($rows as $label => $value)
            <tr>
                <td style="padding:11px 0;border-bottom:1px solid #e4e8f0;color:#6b7694;font-size:13px;width:120px;vertical-align:top;">{{ $label }}</td>
                <td style="padding:11px 0;border-bottom:1px solid #e4e8f0;color:#1c2540;font-size:14px;font-weight:600;line-height:1.5;">{{ $value }}</td>
            </tr>
            @endforeach
          </table>
        </td></tr>

        <tr><td style="padding:20px 32px 30px;">
          <p style="margin:0;font-size:13px;line-height:1.6;color:#6b7694;">This is an automated message from the voucher system. If you have questions about your voucher, please contact the office that handled it.</p>
        </td></tr>

      </table>
    </td></tr>
  </table>
</body>
</html>
