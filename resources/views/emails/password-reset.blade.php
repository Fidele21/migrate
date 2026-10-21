<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Reset your password</title>
</head>
{{-- Inline styles throughout: mail clients strip stylesheets. --}}
<body style="margin:0;padding:0;background:#f4f5f7;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
               style="max-width:560px;background:#ffffff;border:1px solid #e2e5ea;border-radius:6px;overflow:hidden;font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;">

          <tr>
            <td style="background:#00539F;padding:20px 28px;">
              <div style="color:#ffffff;font-size:17px;font-weight:700;">City of Kigali</div>
              <div style="color:#cfe0f2;font-size:13px;">Inspection Data Management System</div>
            </td>
          </tr>

          <tr>
            <td style="padding:28px;">
              <p style="margin:0 0 16px;font-size:15px;color:#1d2330;">
                Dear {{ $user->name }},
              </p>

              <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#41485a;">
                Someone asked to reset the password for this account,
                {{ $user->email }}. If that was you, choose a new password
                using the button below. The link expires in
                {{ $expiresMinutes }} minutes and can only be used once.
              </p>

              <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
                <tr>
                  <td style="background:#00539F;border-radius:4px;">
                    <a href="{{ $resetUrl }}"
                       style="display:inline-block;padding:11px 24px;font-size:14px;font-weight:600;color:#ffffff;text-decoration:none;">
                      Reset password
                    </a>
                  </td>
                </tr>
              </table>

              <p style="margin:0 0 6px;font-size:13px;line-height:1.6;color:#6b7280;">
                If the button does not work, open
                <a href="{{ $resetUrl }}" style="color:#00539F;">{{ $resetUrl }}</a>
              </p>

              <p style="margin:18px 0 0;padding-top:16px;border-top:1px solid #eceef2;font-size:13px;line-height:1.6;color:#6b7280;">
                If you did not ask for this, no action is needed - your
                password has not been changed, and the link above will
                simply expire unused.
              </p>
            </td>
          </tr>

          <tr>
            <td style="background:#f7f9fc;border-top:1px solid #e2e5ea;padding:16px 28px;">
              <div style="font-size:12px;color:#8b93a3;">
                City of Kigali — Inspection Unit. This message was sent automatically; replies are not monitored.
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
