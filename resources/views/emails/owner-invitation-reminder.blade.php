<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Your response period is nearly over</title>
</head>
{{-- One reminder, a few days before the deadline. No link, because there
     is none to send: only a hash of the token is kept, by design. So this
     asks the owner to use the invitation they already have, and is worth
     nothing to anybody who intercepts it on its own. --}}
<body style="margin:0;padding:0;background:#f4f5f7;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
               style="max-width:560px;background:#ffffff;border:1px solid #e2e5ea;border-radius:6px;overflow:hidden;font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;">

          <tr>
            <td style="background:#00539F;padding:20px 28px;">
              <div style="color:#ffffff;font-size:17px;font-weight:700;">City of Kigali</div>
              <div style="color:#cfe0f2;font-size:13px;">Inspection Unit</div>
            </td>
          </tr>

          <tr>
            <td style="padding:28px;">
              <p style="margin:0 0 16px;font-size:15px;color:#1d2330;">
                Dear {{ $invitation->recipient_name ?: 'Sir or Madam' }},
              </p>

              <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#41485a;">
                We wrote to you on
                {{ $invitation->created_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y') }}
                inviting you to respond to the inspection of
                <b>{{ $invitation->entity?->fullName() ?: 'your premises' }}</b>.
                We have not yet received your response.
              </p>

              <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                     style="background:#fff8e6;border:1px solid #ebdca8;border-radius:5px;margin:0 0 22px;">
                <tr>
                  <td style="padding:16px 18px;">
                    <div style="font-size:16px;color:#6b5200;font-weight:700;">
                      {{ $invitation->remainingLabel() }}
                    </div>
                    @if($invitation->first_opened_at)
                      <div style="font-size:13px;color:#6b5200;margin-top:6px;">
                        The form has been opened, but nothing has been submitted. A draft is
                        not a response: it has to be submitted to reach the Inspection Unit.
                      </div>
                    @endif
                  </td>
                </tr>
              </table>

              <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#41485a;">
                Please open the response form using the link in that original email. For your
                security we cannot include it again here — we keep no copy of it.
              </p>

              <p style="margin:0 0 8px;font-size:13px;line-height:1.6;color:#6b7280;">
                If you cannot find that email, or you need more time than the date above allows,
                reply to this message and the officer handling this inspection will help. You
                can also ask for more time from inside the form itself.
              </p>

              <p style="margin:0;font-size:13px;line-height:1.6;color:#6b7280;">
                If you do not respond, the inspection findings stand as recorded and the
                Inspection Unit will proceed on that basis.
              </p>
            </td>
          </tr>

          <tr>
            <td style="background:#f7f9fb;border-top:1px solid #e2e5ea;padding:16px 28px;">
              <div style="font-size:12px;color:#8a92a6;line-height:1.6;">
                City of Kigali — Inspection Unit. This is the only reminder we will send about
                this inspection.
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
