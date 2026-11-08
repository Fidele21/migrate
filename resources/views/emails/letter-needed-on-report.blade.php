<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Report signed — its letter is needed</title>
</head>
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
                Dear {{ $recipient->name }},
              </p>

              <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#41485a;">
                Every officer who conducted the inspection below has now signed its
                report. The premises was found not compliant, so the report travels to
                the Director of Inspection with the letter stating what the owner must
                do — and the Director cannot seal it until that letter has been
                submitted. None has been drafted for it yet.
              </p>

              <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                     style="background:#f7f9fb;border:1px solid #e2e5ea;border-radius:5px;margin:0 0 22px;">
                <tr>
                  <td style="padding:16px 18px;">
                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;">
                      Premises
                    </div>
                    <div style="font-size:15px;color:#1d2330;font-weight:600;margin-top:3px;">
                      {{ $premises }}
                    </div>

                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;margin-top:12px;">
                      Compliance found
                    </div>
                    <div style="font-size:14px;color:#41485a;margin-top:2px;">
                      {{ rtrim(rtrim(number_format($compliance, 1), '0'), '.') }}%
                    </div>

                    @if($report->inspection?->inspection_date)
                      <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;margin-top:12px;">
                        Inspected
                      </div>
                      <div style="font-size:14px;color:#41485a;margin-top:2px;">
                        {{ $report->inspection->inspection_date->format('j F Y') }}
                      </div>
                    @endif
                  </td>
                </tr>
              </table>

              <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
                <tr>
                  <td style="background:#00539F;border-radius:5px;">
                    <a href="{{ $openUrl }}"
                       style="display:inline-block;padding:12px 26px;color:#ffffff;font-size:14px;
                              font-weight:600;text-decoration:none;">
                      Draft the letter
                    </a>
                  </td>
                </tr>
              </table>

              <p style="margin:0;font-size:13px;line-height:1.6;color:#6b7280;">
                If someone else on the team has already started this letter, open it from
                the inspection instead of beginning a second one. Only one letter stands
                against an inspection at a time.
              </p>
            </td>
          </tr>

          <tr>
            <td style="background:#f7f9fb;border-top:1px solid #e2e5ea;padding:16px 28px;">
              <div style="font-size:12px;color:#8a92a6;">
                City of Kigali — Inspection Unit. This message was sent because you took part in
                the inspection named above.
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
