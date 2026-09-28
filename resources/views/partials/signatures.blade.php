{{--
  The signatures on a document, and how far each can be trusted.

  Two different questions are shown side by side, because they are not the
  same strength of claim:

    Integrity  — does the document still match the hash taken at signing?
                 Useful, but the hash sits in this database, so someone able
                 to write here could keep the two in step.

    Certificate — did the holder of a private key sign exactly these bytes?
                 Checked against the public certificate alone, so it cannot
                 be forged from inside the database, and it can be checked
                 outside this application entirely.

  Expects: $signatures. Optionally $heading, since a letter carries one
  signature and a report carries several.
--}}
@if($signatures->count())
  <h3 style="margin-top:28px">{{ $heading ?? 'Signatures' }}</h3>
  <div class="tbl-wrap">
    <table>
      <thead>
        <tr><th>Signatory</th><th>Role</th><th>Signed</th><th>Integrity</th><th>Certificate</th></tr>
      </thead>
      <tbody>
        @foreach($signatures as $s)
          <tr>
            <td><strong>{{ $s->signer_name }}</strong></td>
            <td>{{ $s->signer_role }}</td>
            <td style="font-size:12.5px">{{ $s->signed_at->format('j M Y, H:i') }}</td>
            <td>
              @if($s->isIntact())
                <span class="pill good">Unaltered since signing</span>
              @else
                <span class="pill poor">Content has changed</span>
              @endif
            </td>
            <td>
              @php $verified = $s->isVerified(); @endphp

              @if($verified === true)
                <span class="pill good">Cryptographically verified</span>
                @if($s->certificate)
                  <div style="font-size:11px;color:var(--muted);margin-top:3px">
                    {{ $s->certificate->issuer_name }}
                  </div>
                @endif
              @elseif($verified === false)
                <span class="pill poor">Signature does not verify</span>
                <div style="font-size:11px;color:var(--red);margin-top:3px">
                  The document does not match what was signed.
                </div>
              @else
                {{-- No certificate behind it: say so plainly rather than
                     implying a failure. --}}
                <span class="pill na">Signed without a certificate</span>
              @endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
@endif
