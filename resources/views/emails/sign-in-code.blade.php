<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Your sign-in code</title>
</head>
{{-- The code, and almost nothing else.

     No link, no account detail beyond the name: a message carrying the
     code and a way in would hand an interceptor both halves at once,
     which is the reason there are two. Built on the same table skeleton
     as emails/owner-otp.blade.php, so the two codes this platform sends
     look like they came from the same office. --}}
<body style="margin:0;padding:0;background:#f4f5f7;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
               style="max-width:480px;background:#ffffff;border:1px solid #e2e5ea;border-radius:6px;overflow:hidden;font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;">

          <tr>
            <td style="background:#2E7D32;padding:20px 28px;">
              <div style="color:#ffffff;font-size:17px;font-weight:700;">City of Kigali</div>
              <div style="color:#d6e8d7;font-size:13px;">Inspection Data Management System</div>
            </td>
          </tr>

          <tr>
            <td style="padding:28px;text-align:center;">
              <p style="margin:0 0 6px;font-size:14px;line-height:1.6;color:#41485a;">
                Signing in as
              </p>
              <p style="margin:0 0 22px;font-size:14px;font-weight:600;color:#1d2330;">
                {{ $user->name }}
              </p>

              <div style="font-family:ui-monospace,Consolas,monospace;font-size:34px;font-weight:700;
                          letter-spacing:.22em;color:#2E7D32;background:#f7f9fb;border:1px solid #e2e5ea;
                          border-radius:6px;padding:18px 10px;margin:0 0 20px;">
                {{ $code }}
              </div>

              <p style="margin:0 0 18px;font-size:13.5px;line-height:1.6;color:#41485a;">
                It expires in {{ config('two_factor.email.ttl_minutes', 10) }} minutes and can
                only be used once.
              </p>

              <p style="margin:0;font-size:13px;line-height:1.6;color:#6b7280;text-align:left;">
                <b>Nobody from the City will ever ask you for this code</b> — not by telephone,
                not by email, not in person. If somebody does, they are not from the Inspection
                Unit. <b>If you were not signing in just now, somebody else knows your
                password.</b> Do not type this code anywhere, and tell the platform
                administrator so your password can be reset.
              </p>
            </td>
          </tr>

          <tr>
            <td style="background:#f7f9fb;border-top:1px solid #e2e5ea;padding:16px 28px;">
              <div style="font-size:12px;color:#8a92a6;">
                City of Kigali — Inspection Unit. This code was requested from the sign-in screen.
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
