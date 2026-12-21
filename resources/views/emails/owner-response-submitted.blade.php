<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>A premises owner has responded</title>
</head>
{{-- To a colleague with an account, so this may safely count what was
     answered. Not the owner's words themselves: those are read on the
     review screen, behind a sign-in, where they can be acted on rather
     than only read. --}}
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
                The premises owner invited to respond to the inspection below has submitted
                their response. It is waiting for your review: you can accept or reject each
                answer, ask for clarification, and open the evidence they attached.
              </p>

              <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                     style="background:#f7f9fb;border:1px solid #e2e5ea;border-radius:5px;margin:0 0 22px;">
                <tr>
                  <td style="padding:16px 18px;">
                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;">
                      Premises
                    </div>
                    <div style="font-size:15px;color:#1d2330;font-weight:600;margin-top:3px;">
                      {{ $invitation->entity?->fullName() ?: 'Premises not named' }}
                    </div>

                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;margin-top:12px;">
                      Responded by
                    </div>
                    <div style="font-size:14px;color:#41485a;margin-top:2px;">
                      {{ $invitation->recipient_name ?: $invitation->email }}
                      @if($invitation->recipient_role)
                        ({{ $invitation->recipient_role }})
                      @endif
                    </div>

                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;margin-top:12px;">
                      What came back
                    </div>
                    <div style="font-size:14px;color:#41485a;margin-top:2px;line-height:1.6;">
                      {{ $answered }} {{ \Illuminate\Support\Str::plural('finding', $answered) }} answered{{ $files ? ',' : '.' }}
                      @if($files)
                        {{ $files }} {{ \Illuminate\Support\Str::plural('file', $files) }} attached.
                      @endif
                      @if($disputed)
                        <br><b style="color:#8A0A1E;">{{ $disputed }}
                        {{ \Illuminate\Support\Str::plural('finding', $disputed) }} disputed.</b>
                      @endif
                    </div>
                  </td>
                </tr>
              </table>

              <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
                <tr>
                  <td style="background:#00539F;border-radius:5px;">
                    <a href="{{ $reviewUrl }}"
                       style="display:inline-block;padding:12px 26px;color:#ffffff;font-size:14px;
                              font-weight:600;text-decoration:none;">
                      Review the response
                    </a>
                  </td>
                </tr>
              </table>

              <p style="margin:0;font-size:13px;line-height:1.6;color:#6b7280;">
                Reviewing a response does not change the inspection. Where the owner's evidence
                means the official finding should change, make that change on the inspection
                itself, in the usual way, so that the record carries the reason for it.
              </p>
            </td>
          </tr>

          <tr>
            <td style="background:#f7f9fb;border-top:1px solid #e2e5ea;padding:16px 28px;">
              <div style="font-size:12px;color:#8a92a6;line-height:1.6;">
                City of Kigali — Inspection Unit. You are receiving this because you issued the
                invitation or conducted the inspection.
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
