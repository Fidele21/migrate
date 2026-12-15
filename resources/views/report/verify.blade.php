{{--
  Verifying a sealed report, for whoever holds it.

  Stands alone: no layout, no navigation, no sign-in. The reader may be a
  business owner, a lawyer or a court clerk who has never seen this platform,
  so the page states what is true, what it does not prove, and how to check it
  without us. It must never overstate the claim - a page that says "valid"
  and means "our database agrees with itself" would be worse than nothing.
--}}
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Verify report — City of Kigali</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
  <style>
    /* The platform's own, carried rather than referenced: this page is
       opened by whoever was served the letter, from the QR code on it,
       and stands outside layouts/app. */
    :root{
      --ink:#141916; --muted:#5b645f; --line:#d7ddd9; --canvas:#eef0ee;
      --blue:#0033A0; --green:#00843D; --red:#C8102E; --amber:#B8860B;
    }
    *{box-sizing:border-box}
    body{margin:0;background:var(--canvas);color:var(--ink);
         font:14px/1.55 'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif}
    .wrap{max-width:820px;margin:0 auto;padding:28px 20px 60px}
    header{background:var(--blue);color:#fff;padding:26px 20px}
    header .inner{max-width:820px;margin:0 auto}
    header h1{margin:0;font-size:19px;letter-spacing:.01em}
    header p{margin:6px 0 0;font-size:13.5px;opacity:.85}

    .card{background:#fff;border:1px solid var(--line);border-radius:10px;
          padding:22px;margin-top:20px}
    h2{font-size:15px;margin:0 0 14px;letter-spacing:.02em;text-transform:uppercase;
       color:var(--muted)}

    .verdict{display:flex;gap:14px;align-items:flex-start;padding:18px 20px;border-radius:10px;
             margin-top:20px;border:1px solid transparent}
    .verdict .mark{font-size:26px;line-height:1}
    .verdict b{display:block;font-size:17px;margin-bottom:4px}
    .verdict p{margin:0;font-size:13.5px}
    .ok{background:#E9F5EE;border-color:#BFE0CC;color:#00552B}
    .bad{background:#FDECEE;border-color:#F5C2C9;color:#8A0A1E}
    .meh{background:#FFF8E6;border-color:#EBDCA8;color:#6B5200}

    table{width:100%;border-collapse:collapse;font-size:14px}
    th,td{text-align:left;padding:9px 10px;border-bottom:1px solid var(--line);vertical-align:top}
    th{width:38%;color:var(--muted);font-weight:600}
    td.mono,.mono{font-family:ui-monospace,Consolas,monospace;font-size:12.5px;word-break:break-all}

    .btn{display:inline-block;padding:11px 18px;border-radius:7px;text-decoration:none;
         font-size:14px;font-weight:600;border:1px solid var(--blue);color:var(--blue);
         background:#fff;margin:0 8px 8px 0}
    .btn.solid{background:var(--blue);color:#fff}

    pre{background:#12161C;color:#E6E9EF;padding:14px 16px;border-radius:8px;overflow-x:auto;
        font-size:12.5px;line-height:1.5;margin:10px 0}
    .note{font-size:13px;color:var(--muted);margin-top:12px}
    footer{margin-top:28px;font-size:12.5px;color:var(--muted);text-align:center}
    ul{margin:10px 0 0;padding-left:20px;font-size:13.5px}
    li{margin-bottom:6px}
  </style>
</head>
<body>

<header>
  <div class="inner">
    <h1>City of Kigali — IDMS (Inspection Data Management System)</h1>
    <p>Verification of a sealed inspection report</p>
  </div>
</header>

<div class="wrap">

  @php
    $signed    = $check['signature'] === true;
    $broken    = $check['signature'] === false;
    $unsigned  = $check['signature'] === null;
    $intact    = $check['stored'] && $check['unchanged'];
  @endphp

  {{-- The verdict first, because it is the only reason anyone opened this. --}}
  @if(! $check['stored'])
    <div class="verdict bad">
      <div class="mark">&#10007;</div>
      <div>
        <b>The sealed file for this report cannot be found</b>
        <p>The report is recorded as sealed, but the file itself is missing from storage,
           so nothing can be verified here. Contact the City of Kigali Inspection Unit
           and quote the reference below.</p>
      </div>
    </div>
  @elseif($broken)
    <div class="verdict bad">
      <div class="mark">&#10007;</div>
      <div>
        <b>This document does not match its signature</b>
        <p>The signature stored with this report does not verify against the file. Treat any
           copy you have been given as unreliable until the City of Kigali confirms it.
           A file altered in transit, or opened and re-saved by a word processor, fails in
           exactly this way — so this is not by itself proof of forgery.</p>
      </div>
    </div>
  @elseif($signed && $intact)
    <div class="verdict ok">
      <div class="mark">&#10003;</div>
      <div>
        <b>Signed and unaltered</b>
        <p>The holder of the certificate below signed exactly the bytes of this document,
           and not one byte has changed since. You can confirm this yourself, without
           relying on this website — see <em>Check it yourself</em> below.</p>
      </div>
    </div>
  @elseif($unsigned && $intact)
    <div class="verdict meh">
      <div class="mark">&#9888;</div>
      <div>
        <b>Sealed, but not digitally signed</b>
        <p>This document is fixed and matches the hash recorded when it was sealed. The
           officer who sealed it had no digital certificate registered, so the only
           assurance is this platform's own record. That shows the file is intact; it does
           not prove, independently of us, who signed it.</p>
      </div>
    </div>
  @else
    <div class="verdict bad">
      <div class="mark">&#10007;</div>
      <div>
        <b>This file has changed since it was sealed</b>
        <p>The stored document no longer matches the hash recorded when it was sealed.
           Contact the City of Kigali Inspection Unit before relying on it.</p>
      </div>
    </div>
  @endif

  <div class="card">
    <h2>The document</h2>
    <table>
      <tr><th>Reference</th>
          <td>{{ $report->reference_number ?: 'Document ' . $report->id }}</td></tr>
      @if($report->inspection?->entity)
        <tr><th>Premises</th>
            <td>{{ $report->inspection->entity->name }}
              @if($report->inspection->entity->upi)
                <div class="mono">{{ $report->inspection->entity->upi }}</div>
              @endif
            </td></tr>
        <tr><th>Inspected</th>
            <td>{{ $report->inspection->inspection_date?->format('j F Y') ?? '—' }}</td></tr>
      @endif
      <tr><th>Sealed</th><td>{{ $report->sealed_at?->format('j F Y \a\t H:i') ?? '—' }}</td></tr>
      {{-- The one thing a holder of this file cannot learn from the file:
           that the decision it states was later amended on appeal. The
           seal is not reopened for it - a report is the account of what
           was found on the day, and its signature covers these bytes -
           so the amendment is published here instead. The appeal itself
           is not linked: this page is reachable by anyone holding the
           document, and the appellant's own papers are not theirs. --}}
      @if($report->inspection?->decisionAmendedOnAppeal())
        <tr><th>Amended</th>
            <td>
              Decision amended on appeal after sealing. This report states
              {{ collect($report->inspection->originalDecisions())
                  ->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])
                  ->implode(', ') ?: 'no decision' }},
              which stands as the account of the visit. The decision now on
              record is
              {{ collect($report->inspection->decisions())
                  ->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])
                  ->implode(', ') ?: 'none' }}.
            </td></tr>
      @endif
      <tr><th>Sealed by</th><td>{{ $report->sealer?->name ?? '—' }}</td></tr>
      <tr><th>Size</th><td>{{ number_format((int) $report->sealed_bytes) }} bytes</td></tr>
      <tr><th>SHA-256 of the file</th><td class="mono">{{ $report->sealed_file_hash }}</td></tr>
    </table>
  </div>

  @if($report->signatures->count())
    <div class="card">
      <h2>Who signed it</h2>
      <table>
        <thead>
          <tr><th style="width:auto">Signatory</th><th style="width:auto">Role</th>
              <th style="width:auto">Signed</th></tr>
        </thead>
        <tbody>
          @foreach($report->signatures as $s)
            <tr>
              <td><strong>{{ $s->signer_name }}</strong>
                @if($s->stage)
                  <div style="font-size:12px;color:var(--muted)">
                    {{ ucfirst($s->stage) }}
                    @if($s->signature_method === 'certificate') &middot; with a certificate @endif
                  </div>
                @endif
              </td>
              <td>{{ $s->signer_role ?: '—' }}</td>
              <td>{{ $s->signed_at?->format('j M Y, H:i') ?? '—' }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
      <div class="note">Each officer signed the report's contents at the time shown. The
        file-level signature below is the one that closed the document.</div>
    </div>
  @endif

  @if($report->sealedCertificate)
    <div class="card">
      <h2>The certificate that signed the file</h2>
      <table>
        <tr><th>Issued to</th><td>{{ $report->sealedCertificate->subject_name }}</td></tr>
        <tr><th>Issued by</th><td>{{ $report->sealedCertificate->issuer_name }}</td></tr>
        <tr><th>Valid</th>
            <td>{{ $report->sealedCertificate->valid_from?->format('j M Y') ?? '—' }}
              to {{ $report->sealedCertificate->valid_to?->format('j M Y') ?? '—' }}</td></tr>
        <tr><th>Serial</th><td class="mono">{{ $report->sealedCertificate->serial_number }}</td></tr>
        <tr><th>Algorithm</th><td>{{ $report->sealed_algorithm ?: 'RSA-SHA256' }}</td></tr>
      </table>
      <div class="note">A signature is only worth the certificate behind it. Confirm this
        certificate with the authority that issued it if the matter is contested — only they
        can vouch for it.</div>
    </div>
  @endif

  <div class="card">
    <h2>Get the document</h2>
    <a class="btn solid" href="{{ route('report.verify.download', $report->verify_token) }}">
      Download the sealed report
    </a>
    @if($report->sealed_signature)
      <a class="btn" href="{{ route('report.verify.bundle', $report->verify_token) }}">
        Download the verification bundle
      </a>
    @endif
    <div class="note">
      The sealed report is the exact file that was signed. Opening it in a word processor and
      saving it changes the bytes and will break the signature — keep the original if you
      intend to verify it.
    </div>
  </div>

  @if($report->sealed_signature && $report->sealedCertificate)
    <div class="card">
      <h2>Check it yourself</h2>
      <p style="font-size:14px;margin-top:0">You do not have to take this page's word for
        anything. The verification bundle holds the report, its signature and the certificate.
        With <span class="mono">openssl</span> — already on macOS and Linux, and available for
        Windows — unpack it and run:</p>

<pre>openssl x509 -in certificate.pem -pubkey -noout &gt; pubkey.pem

openssl dgst -sha256 -verify pubkey.pem \
  -signature report-{{ $report->id }}.sig report-{{ $report->id }}.doc</pre>

      <p style="font-size:14px">A genuine, unaltered report prints <span class="mono">Verified
        OK</span>.</p>

      <ul>
        <li><strong>What that proves:</strong> the holder of the private key belonging to the
          certificate signed exactly those bytes, and nothing has changed since.</li>
        <li><strong>What it does not prove:</strong> that the certificate belongs to who it
          says. For that, check it with the issuing authority.</li>
        <li><strong>Why it does not depend on us:</strong> the check uses only the file, the
          signature and the certificate. It gives the same answer with this website
          unreachable.</li>
      </ul>
    </div>
  @endif

  <footer>
    City of Kigali &mdash; IDMS (Inspection Data Management System)<br>
    Checked {{ now()->format('j F Y \a\t H:i') }}. This page reports what the files show;
    it does not decide anything.
  </footer>

</div>

</body>
</html>
