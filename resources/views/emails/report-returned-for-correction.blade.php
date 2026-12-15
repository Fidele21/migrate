<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Report returned for correction</title>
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
                The report below has been returned to the inspection team for correction by
                {{ $returnedBy }}, {{ $returnedRole }}. It is no longer awaiting signature:
                it can be edited again, and has to be submitted for signature afresh once the
                correction is made.
              </p>

              <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                     style="background:#f7f9fb;border:1px solid #e2e5ea;border-radius:5px;margin:0 0 22px;">
                <tr>
                  <td style="padding:16px 18px;">
                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;">
                      Report
                    </div>
                    <div style="font-size:15px;color:#1d2330;font-weight:600;margin-top:3px;">
                      {{ $premises }}
                    </div>

                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;margin-top:12px;">
                      What has to be corrected
                    </div>
                    <div style="font-size:14px;color:#41485a;margin-top:2px;line-height:1.6;">
                      {{ $reason }}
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
                      Open the report
                    </a>
                  </td>
                </tr>
              </table>

              <p style="margin:0;font-size:13px;line-height:1.6;color:#6b7280;">
                If you had already signed this report, your signature has been set aside — it
                covered the report as it then stood, and the content is about to change. You
                will be asked to sign again once the corrected report is submitted. Nothing
                you signed has been deleted; the record shows that you signed and that the
                signature was set aside when the report went back.
              </p>
            </td>
          </tr>

          <tr>
            <td style="background:#f7f9fb;border-top:1px solid #e2e5ea;padding:16px 28px;">
              <div style="font-size:12px;color:#8a92a6;">
                City of Kigali — Inspection Unit. This message was sent because you took part in
                the inspection named above, or had signed its report.
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
