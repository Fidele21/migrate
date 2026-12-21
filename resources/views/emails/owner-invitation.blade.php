<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Respond to an inspection of your premises</title>
</head>
{{-- Inline styles throughout: mail clients strip stylesheets.

     Nothing here says what the inspection found. No score, no decision,
     no checklist item, no amount. This message passes through mail
     servers the City does not run and may sit in a preview pane on a
     café table; what was found at a named business belongs behind the
     link, behind the code that follows it.

     It says in advance that a code will follow. An owner who clicks a
     link from a government address and is then unexpectedly asked for a
     code has every reason to suspect a fraud. --}}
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
                The City of Kigali Inspection Unit carried out an inspection of the premises
                named below. You are invited to respond to what was found: to say, finding by
                finding, what has been put right, what is being put right, and anything you
                believe is wrong about the findings themselves.
              </p>

              <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#41485a;">
                You do not need an account, and you will not be asked to create one.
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

                    @if($invitation->entity?->upi)
                      <div style="font-size:13px;color:#6b7280;margin-top:2px;">
                        Parcel {{ $invitation->entity->upi }}
                      </div>
                    @endif

                    @if($invitation->inspection?->inspection_date)
                      <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;margin-top:12px;">
                        Inspected on
                      </div>
                      <div style="font-size:14px;color:#41485a;margin-top:2px;">
                        {{ $invitation->inspection->inspection_date->format('j F Y') }}
                      </div>
                    @endif

                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;margin-top:12px;">
                      Please respond by
                    </div>
                    <div style="font-size:15px;color:#1d2330;font-weight:600;margin-top:2px;">
                      {{ $invitation->deadlineLabel() }}
                    </div>
                  </td>
                </tr>
              </table>

              <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 14px;">
                <tr>
                  <td style="background:#00539F;border-radius:5px;">
                    <a href="{{ $portalUrl }}"
                       style="display:inline-block;padding:12px 26px;color:#ffffff;font-size:14px;
                              font-weight:600;text-decoration:none;">
                      Open the response form
                    </a>
                  </td>
                </tr>
              </table>

              <p style="margin:0 0 22px;font-size:12.5px;line-height:1.6;color:#8a92a6;word-break:break-all;">
                If the button does not work, copy this address into your browser:<br>
                {{ $portalUrl }}
              </p>

              <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                     style="background:#fff8e6;border:1px solid #ebdca8;border-radius:5px;margin:0 0 22px;">
                <tr>
                  <td style="padding:14px 18px;font-size:13.5px;line-height:1.6;color:#6b5200;">
                    <b>You will be asked for a code.</b> When you open the link we will send a
                    six-digit code to this same address, {{ $invitation->email }}, and you will
                    need to type it in before the findings are shown. That is deliberate: it
                    makes sure that only the registered address, and not merely anyone who was
                    forwarded this email, can read what was found at your premises.
                  </td>
                </tr>
              </table>

              <p style="margin:0 0 8px;font-size:13px;line-height:1.6;color:#6b7280;">
                This link opens one inspection of one premises and nothing else. It stops
                working after {{ $invitation->deadlineLabel() }}. Please do not forward it:
                anyone who holds it can begin the process of reading your inspection.
              </p>

              <p style="margin:0;font-size:13px;line-height:1.6;color:#6b7280;">
                If you are not connected with this premises, or you believe this message reached
                you in error, please reply to this email and tell us, and do not open the link.
              </p>
            </td>
          </tr>

          <tr>
            <td style="background:#f7f9fb;border-top:1px solid #e2e5ea;padding:16px 28px;">
              <div style="font-size:12px;color:#8a92a6;line-height:1.6;">
                City of Kigali — Inspection Unit. Sent by {{ $issuedBy->name }}.
                Replies to this message reach that officer.
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
