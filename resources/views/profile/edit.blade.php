@extends('layouts.app')
@section('title', 'My Account')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">{{ $user->roles->pluck('name')->first() }}</div>
    <h2>My Account</h2>
    <p>Your details and the signature applied to reports you sign.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('mybox') }}" class="btn btn-ghost">My Box</a>
  </div>
</div>

@if($errors->any())
  <div class="callout"><b>Please correct the following</b>
    <p style="font-size:14px;font-weight:400">@foreach($errors->all() as $e){{ $e }}<br>@endforeach</p></div>
@endif

<div class="grid2">
  <section>
    <h3>Your details</h3>
    <div class="desc">Name and position appear on documents you sign</div>

    <form method="post" action="{{ route('profile.update') }}">
      @csrf @method('PUT')
      <div style="display:grid;gap:16px">
        <div><label>Full name</label>
          <input type="text" name="name" required value="{{ old('name', $user->name) }}"></div>

        <div><label>Position</label>
          <select name="position">
            <option value="">Not set</option>
            @foreach(config('positions') as $group => $list)
              <optgroup label="{{ $group }}">
                @foreach($list as $p)
                  <option value="{{ $p }}" @selected(old('position', $user->position) === $p)>{{ $p }}</option>
                @endforeach
              </optgroup>
            @endforeach
          </select></div>

        <div><label>Telephone</label>
          <input type="text" name="phone" value="{{ old('phone', $user->phone) }}"></div>

        <div><label>Employee number</label>
          <input type="text" name="employee_number" value="{{ old('employee_number', $user->employee_number) }}"></div>

        <table style="margin-top:4px">
          <tr><td class="k">Email</td><td>{{ $user->email }}</td></tr>
          <tr><td class="k">Role</td><td>{{ $user->roles->pluck('name')->first() }}</td></tr>
          <tr><td class="k">District</td><td>{{ $user->district?->name ?? 'All districts' }}</td></tr>
        </table>

        <div><button type="submit" class="btn btn-success">Save Details</button></div>
      </div>
    </form>
  </section>

  <section>
    <h3>Your signature</h3>
    <div class="desc">Registered by you alone. It is placed above your name on reports you sign.</div>

    @if($user->signature_path)
      <div class="sig-current">
        <img src="{{ Storage::disk('public')->url($user->signature_path) }}" alt="Your signature">
        <div class="sig-meta">
          Registered {{ $user->signature_registered_at?->format('j F Y') }}
          <form method="post" action="{{ route('profile.signature.destroy') }}"
                onsubmit="return confirm('Remove your signature?')">
            @csrf @method('DELETE')
            <button type="submit" class="btn btn-ghost btn-sm">Remove</button>
          </form>
        </div>
      </div>
    @endif

    <form method="post" action="{{ route('profile.signature') }}" enctype="multipart/form-data" id="sig-form">
      @csrf

      <div class="tabs-sm">
        <button type="button" class="tsm on" data-pane="draw">Draw it</button>
        <button type="button" class="tsm" data-pane="upload">Upload an image</button>
      </div>

      <div id="pane-draw">
        <div class="pad-wrap">
          <canvas id="pad" width="600" height="200"></canvas>
          <div class="pad-line"></div>
        </div>
        <div class="pad-tools">
          <button type="button" class="btn btn-ghost btn-sm" id="pad-clear">Clear</button>
          <span class="hint">Draw with a mouse, or with a finger on a tablet or phone.</span>
        </div>
        <input type="hidden" name="signature_data" id="signature_data">
      </div>

      <div id="pane-upload" style="display:none">
        <label>Signature image</label>
        <input type="file" name="signature_file" accept="image/png,image/jpeg">
        <div class="hint">A PNG with a transparent background sits best on a document.</div>
      </div>

      <div style="margin-top:18px">
        <button type="submit" class="btn btn-success">{{ $user->signature_path ? 'Replace Signature' : 'Register Signature' }}</button>
      </div>
    </form>
  </section>

  <section>
    <h3>Your signing certificate</h3>
    <div class="desc">Your digital certificate, so that a document you sign can be proved to
      have been signed by you and not altered since. Your certificate password is asked for
      each time you sign and is never stored.</div>

    @if($certificate)
      <div class="cert-card {{ $certificate->isUsable() ? '' : 'cert-bad' }}">
        <div class="cert-row"><span>Issued to</span><strong>{{ $certificate->subject_name }}</strong></div>
        <div class="cert-row"><span>Issued by</span><strong>{{ $certificate->issuer_name }}</strong></div>
        <div class="cert-row"><span>Serial</span><strong style="font-family:Consolas,monospace">{{ $certificate->serial_number }}</strong></div>
        <div class="cert-row"><span>Valid until</span>
          <strong>
            {{ $certificate->valid_to?->format('j F Y') ?? 'Not stated' }}
            @if($certificate->isUsable() && ($days = $certificate->daysUntilExpiry()) !== null && $days <= 30)
              <span class="pill weak">{{ $days }} day{{ $days === 1 ? '' : 's' }} left</span>
            @endif
          </strong>
        </div>
        <div class="cert-row"><span>Fingerprint</span>
          <strong style="font-family:Consolas,monospace;font-size:11px;word-break:break-all">{{ $certificate->fingerprint }}</strong>
        </div>
        <div class="cert-row"><span>Registered</span><strong>{{ $certificate->registered_at?->format('j F Y') }}</strong></div>

        @if(! $certificate->isUsable())
          <div class="note" style="border-left-color:var(--red);margin-top:12px">
            <strong style="color:var(--red)">Cannot be used</strong>{{ $certificate->unusableReason() }}
          </div>
        @endif

        <form method="post" action="{{ route('profile.certificate.destroy') }}" style="margin-top:14px"
              onsubmit="return confirm('Withdraw this certificate? You will not be able to sign with it until you register one again. Signatures you have already made stay valid.')">
          @csrf @method('DELETE')
          <button type="submit" class="btn btn-ghost btn-sm">Withdraw certificate</button>
        </form>
      </div>
    @endif

    @unless($certificate)
      {{-- Said here because this is where it can be acted on, and because an
           officer who discovers it at the moment of signing has already done
           the work. --}}
      <div class="note" style="border-left-color:var(--red)">
        <strong>You cannot sign until you register a certificate</strong>
        Signing a report now requires your own digital certificate. A signature
        has to be something the person receiving the document can check for
        themselves, and an account password is not — it proves nothing to anyone outside
        this platform. Register the certificate issued to you below.
      </div>
    @endunless

    @unless($legacyFiles)
      <div class="note" style="border-left-color:var(--amber)">
        <strong>Older certificate files cannot be read on this server</strong>
        A certificate encrypted the older way — which is what most certificate authorities
        issue — will be refused here however correct the password is, and this server cannot
        convert it either. It is not your password or your certificate. Show this to whoever
        maintains the platform: the OpenSSL legacy provider needs enabling, or the openssl
        command needs to be reachable from the web server.
      </div>
    @endunless

    <form method="post" action="{{ route('profile.certificate.store') }}" enctype="multipart/form-data">
      @csrf

      <div style="display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
        <div>
          <label class="fl">Certificate file <span style="color:var(--red)">*</span></label>
          <input class="fi" type="file" name="certificate_file" accept=".p12,.pfx" required>
          <div class="hint">The .p12 or .pfx file issued to you.</div>
        </div>
        <div>
          <label class="fl">Certificate password <span style="color:var(--red)">*</span></label>
          <input class="fi" type="password" name="certificate_password" required autocomplete="off">
          <div class="hint">Used once here to check the file. It is not saved.</div>
        </div>
      </div>

      <div style="margin-top:18px">
        <button type="submit" class="btn btn-success">
          {{ $certificate ? 'Replace Certificate' : 'Register Certificate' }}
        </button>
      </div>
    </form>
  </section>

  <section>
    <h3>Sign-in from your phone</h3>
    <div class="desc">A code from an authenticator app, asked after your password. It means a
      stolen password is not enough to sign in as you.</div>

    @if($user->twoFactorEnabled())
      <div class="cert-card">
        <div class="cert-row"><span>Status</span>
          <strong><span class="pill good">On</span></strong>
        </div>
        <div class="cert-row"><span>Set up</span>
          <strong>{{ $user->two_factor_confirmed_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y') }}</strong>
        </div>
        <div class="cert-row"><span>Recovery codes left</span>
          <strong>
            {{ $codesLeft }} of {{ \App\Services\TwoFactor::RECOVERY_CODE_COUNT }}
            @if($codesLeft === 0)
              <span class="pill poor">none left</span>
            @elseif($codesLeft <= 2)
              <span class="pill weak">running out</span>
            @endif
          </strong>
        </div>

        @if($codesLeft <= 2)
          <div class="note" style="border-left-color:var(--red);margin-top:12px">
            <strong>{{ $codesLeft === 0 ? 'You have no way back in without your phone' : 'Almost out of recovery codes' }}</strong>
            Recovery codes are what sign you in when the phone is lost, replaced or wiped.
            Generate a fresh set below and keep them somewhere only you can reach.
          </div>
        @endif
      </div>

      {{-- Both actions ask for the account password again, like the
           certificate above: a session left open on a shared desk is not
           the account holder. --}}
      <form method="post" action="{{ route('two-factor.regenerate') }}" style="margin-top:4px">
        @csrf
        <div style="display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
          <div>
            <label class="fl">Your account password <span style="color:var(--red)">*</span></label>
            <input class="fi" type="password" name="current_password" required autocomplete="current-password">
            <div class="hint">Asked again before anything here changes.</div>
          </div>
        </div>

        <div style="margin-top:16px">
          <button type="submit" class="btn btn-ghost btn-sm"
                  onclick="return confirm('Generate eight new recovery codes? The ones you have now will stop working.')">
            New recovery codes
          </button>
        </div>
      </form>

      @if($user->mustUseTwoFactor())
        <div class="hint" style="margin-top:12px">
          Your role requires this, so it cannot be switched off. If you have lost the phone,
          ask an administrator to reset it for you.
        </div>
      @else
        {{-- Its own form, with its own password field. One form cannot
             serve both: this route is a DELETE and the one above a POST,
             and a button that rewrote the method would not work for
             anybody whose JavaScript did not arrive - which on a
             government network is not a hypothetical, as the sign-in
             page says at more length. --}}
        <form method="post" action="{{ route('two-factor.destroy') }}" style="margin-top:18px;
              border-top:1px solid var(--border);padding-top:16px"
              onsubmit="return confirm('Switch off sign-in codes? Your password alone will then sign you in.')">
          @csrf @method('DELETE')
          <div style="display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
            <div>
              <label class="fl">Your account password <span style="color:var(--red)">*</span></label>
              <input class="fi" type="password" name="current_password" required autocomplete="current-password">
              <div class="hint">To switch sign-in codes off entirely.</div>
            </div>
          </div>
          <div style="margin-top:16px">
            <button type="submit" class="btn btn-ghost btn-sm">Switch off</button>
          </div>
        </form>
      @endif
    @else
      @if($user->mustUseTwoFactor())
        <div class="note" style="border-left-color:var(--red)">
          <strong>Your role requires an authenticator app</strong>
          You sign or approve enforcement documents, so this platform asks for a code from
          your phone as well as your password. You will be asked to set this up before you
          can go any further.
        </div>
      @else
        <div class="note">
          <strong>Not set up</strong>
          Your password alone signs you in. Adding a code from your phone takes about a
          minute and is strongly recommended.
        </div>
      @endif

      <a href="{{ route('two-factor.setup') }}" class="btn btn-success">Set up authenticator app</a>
    @endif
  </section>
</div>



<script>
(function () {
  /* ---- tabs ---- */
  document.querySelectorAll('.tsm').forEach(function (t) {
    t.addEventListener('click', function () {
      document.querySelectorAll('.tsm').forEach(function (x) { x.classList.remove('on'); });
      t.classList.add('on');
      document.getElementById('pane-draw').style.display   = t.dataset.pane === 'draw'   ? '' : 'none';
      document.getElementById('pane-upload').style.display = t.dataset.pane === 'upload' ? '' : 'none';
    });
  });

  /* ---- signature pad ---- */
  var canvas = document.getElementById('pad');
  var ctx = canvas.getContext('2d');
  var drawing = false, dirty = false, last = null;

  function resize() {
    var ratio = window.devicePixelRatio || 1;
    var rect = canvas.getBoundingClientRect();
    var data = dirty ? canvas.toDataURL() : null;

    canvas.width  = rect.width * ratio;
    canvas.height = rect.height * ratio;
    ctx.scale(ratio, ratio);
    ctx.lineWidth = 2.2;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#12161D';

    if (data) {
      var img = new Image();
      img.onload = function () { ctx.drawImage(img, 0, 0, rect.width, rect.height); };
      img.src = data;
    }
  }

  function point(e) {
    var rect = canvas.getBoundingClientRect();
    var t = e.touches ? e.touches[0] : e;
    return { x: t.clientX - rect.left, y: t.clientY - rect.top };
  }

  function start(e) { e.preventDefault(); drawing = true; last = point(e); }

  function move(e) {
    if (!drawing) return;
    e.preventDefault();
    var p = point(e);
    ctx.beginPath();
    ctx.moveTo(last.x, last.y);
    ctx.lineTo(p.x, p.y);
    ctx.stroke();
    last = p;
    dirty = true;
  }

  function end() { drawing = false; }

  canvas.addEventListener('mousedown', start);
  canvas.addEventListener('mousemove', move);
  window.addEventListener('mouseup', end);
  canvas.addEventListener('touchstart', start, { passive: false });
  canvas.addEventListener('touchmove', move, { passive: false });
  canvas.addEventListener('touchend', end);

  document.getElementById('pad-clear').addEventListener('click', function () {
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    dirty = false;
  });

  document.getElementById('sig-form').addEventListener('submit', function () {
    if (dirty && document.getElementById('pane-draw').style.display !== 'none') {
      document.getElementById('signature_data').value = canvas.toDataURL('image/png');
    }
  });

  window.addEventListener('resize', resize);
  resize();
})();
</script>

@endsection

@push('styles')
<style>
  .cert-card{background:var(--canvas);border:1px solid #D3D8E0;border-radius:7px;
             padding:18px;margin-bottom:22px}
  .cert-card.cert-bad{border-left:3px solid var(--red)}
  .cert-row{display:flex;gap:14px;padding:5px 0;font-size:13.5px;align-items:baseline}
  .cert-row span{color:var(--muted);min-width:110px;font-size:11px;font-weight:800;
                 letter-spacing:.06em;text-transform:uppercase}
  td.k{color:var(--tertiary);width:34%;font-family:var(--f-head);font-size:11.5px;
       text-transform:uppercase;letter-spacing:.5px}
  .sig-current{background:var(--canvas);padding:18px;margin-bottom:22px;text-align:center}
  .sig-current img{max-width:100%;max-height:110px;background:#fff;padding:8px}
  .sig-meta{display:flex;justify-content:space-between;align-items:center;gap:12px;
            margin-top:12px;font-size:12px;color:var(--tertiary);flex-wrap:wrap}
  .tabs-sm{display:flex;margin-bottom:16px;border-bottom:2px solid var(--border)}
  .tsm{font-family:var(--f-head);font-size:11.5px;font-weight:600;letter-spacing:.7px;
       text-transform:uppercase;padding:10px 16px;border:0;background:transparent;
       color:var(--tertiary);cursor:pointer;border-bottom:3px solid transparent;margin-bottom:-2px}
  .tsm.on{color:var(--primary);border-bottom-color:var(--primary)}
  .pad-wrap{position:relative;background:#fff;border:1px solid var(--border)}
  #pad{display:block;width:100%;height:200px;touch-action:none;cursor:crosshair}
  .pad-line{position:absolute;left:8%;right:8%;bottom:44px;border-bottom:1px dashed #c9ced6;pointer-events:none}
  .pad-tools{display:flex;align-items:center;gap:14px;margin-top:10px;flex-wrap:wrap}
  .hint{font-size:12px;color:var(--tertiary)}
</style>
@endpush
