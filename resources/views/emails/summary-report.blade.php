{{-- The Summary as it arrives in an inbox.

     The headline total of each table and nothing else. The sheet itself
     is attached: eleven columns broken down by district do not read in
     a mail client, and a body that tried would give nobody a reason to
     open the file. See App\Mail\SummaryReportTransmitted.

     Same chrome as every other mail this platform sends — the City's
     blue bar, one card, a plain foot saying why it arrived. --}}
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Inspection Summary — {{ $periodLabel }}</title>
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
                Dear Sir / Madam,
              </p>

              <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#41485a;">
                The Inspection Unit's summary for <strong>{{ $periodLabel }}</strong> is
                attached. It sets out every inspection activity on its own terms — each
                type read through its own findings and broken down by place — together
                with what the One Stop Center did with the desk reviews it covers.
              </p>

              <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                     style="background:#f7f9fb;border:1px solid #e2e5ea;border-radius:5px;margin:0 0 22px;">
                <tr>
                  <td style="padding:16px 18px;">
                    <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;">
                      Covering
                    </div>
                    <div style="font-size:15px;color:#1d2330;font-weight:600;margin-top:3px;">
                      {{ $scopeLine }}
                    </div>

                    @if($tables)
                      <div style="font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.06em;margin-top:14px;">
                        Inspections counted
                      </div>
                      <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                             style="margin-top:4px;">
                        @foreach($tables as $table)
                          <tr>
                            <td style="font-size:14px;color:#41485a;padding:3px 0;">
                              {{ $table['label'] }}
                            </td>
                            <td align="right"
                                style="font-size:14px;color:#1d2330;font-weight:600;padding:3px 0;">
                              {{ number_format($table['total']) }}
                            </td>
                          </tr>
                        @endforeach
                      </table>
                    @endif
                  </td>
                </tr>
              </table>

              {{-- ---- Back to the figures ----
                   The attachment says what the week came to; this opens
                   the sheet it was built from, under the same scope, with
                   the Summary panel already showing. Every figure on it
                   opens the inspections behind it, which is the whole
                   difference between a report somebody can act on and a
                   number they have to take on trust.

                   Shown only where there is one: a send from a context
                   with no public address configured carries no link, and
                   a button going nowhere is worse than none. --}}
              @if($summaryUrl !== '')
                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 20px;">
                  <tr>
                    <td style="background:#00539F;border-radius:5px;">
                      <a href="{{ $summaryUrl }}"
                         style="display:inline-block;padding:12px 26px;color:#ffffff;font-size:14px;
                                font-weight:600;text-decoration:none;">
                        Open the Summary
                      </a>
                    </td>
                  </tr>
                </table>

                <p style="margin:0 0 18px;font-size:13px;line-height:1.6;color:#6b7280;">
                  The link opens the live Summary for the same period and place. Signing in is
                  still required, and it shows what your own account is entitled to see.
                </p>
              @endif

              {{-- A quiet week is a finding and is said plainly, rather
                   than left for a reader to infer from an attachment of
                   zeroes. --}}
              @if(! collect($tables)->sum('total'))
                <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#41485a;">
                  No inspection was completed under this scope in the period covered.
                  The attached sheet carries the tables all the same, so the period is
                  on the record as having been asked.
                </p>
              @endif

              <p style="margin:0;font-size:13px;line-height:1.6;color:#6b7280;">
                @if($sentBy)
                  Sent by {{ $sentBy }} from the Inspection Unit's executive dashboard.
                @else
                  Sent automatically at the close of the week.
                @endif
                The figures are those held at the moment of sending; the Summary
                itself always shows the current position.
              </p>
            </td>
          </tr>

          <tr>
            <td style="background:#f7f9fb;border-top:1px solid #e2e5ea;padding:16px 28px;">
              <div style="font-size:12px;color:#8a92a6;">
                City of Kigali — Inspection Unit. This message was sent to the offices
                the City has named as recipients of the inspection summary.
              </div>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
