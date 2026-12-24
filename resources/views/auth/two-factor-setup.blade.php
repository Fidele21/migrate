@extends('layouts.auth-card')
@section('title', 'Set up your authenticator')

@section('head')
<style>
  /* The three steps on the left, the code to scan on the right, read
     together. The form is not a block underneath them - it is step 3,
     which is where an officer looking for "what do I do now" is already
     looking. One column below 860px, where the square and a readable
     line of text stop fitting side by side. */
  .enrol{display:grid;grid-template-columns:1fr 272px;gap:34px;align-items:start}
  @media(max-width:860px){.enrol{grid-template-columns:1fr;gap:26px}
                          .enrol .aside{order:-1;max-width:300px}}

  /* ---- The steps ---- */
  .steps{list-style:none;counter-reset:s}
  .steps>li{counter-increment:s;position:relative;padding:0 0 22px 42px}
  .steps>li:last-child{padding-bottom:0}
  .steps>li::before{content:counter(s);position:absolute;left:0;top:0;
                    width:27px;height:27px;background:var(--primary);color:#fff;
                    font-family:var(--f-head);font-size:13px;font-weight:700;
                    display:flex;align-items:center;justify-content:center}
  /* The rule joining a step to the next, so they read as a sequence. */
  .steps>li:not(:last-child)::after{content:'';position:absolute;left:13px;top:33px;
                    bottom:4px;width:1px;background:var(--border)}
  .steps b{display:block;font-family:var(--f-head);font-size:var(--fs-md);font-weight:600;
           color:var(--ink);line-height:1.45;margin-bottom:4px}
  .steps p{font-size:var(--fs-base);color:var(--body-text);max-width:48ch}
  .steps .apps{margin-top:9px;display:flex;gap:6px;flex-wrap:wrap}
  .steps .apps em{font-style:normal;font-family:var(--f-head);font-size:var(--fs-micro);
                  font-weight:700;letter-spacing:.06em;text-transform:uppercase;
                  color:var(--muted);border:1px solid var(--border);padding:4px 9px}

  /* ---- Step 3 carries the form ---- */
  .entry{display:flex;gap:10px;align-items:stretch;margin-top:12px;max-width:430px}
  .entry .fi{width:170px;flex:0 0 170px}
  .entry .btn{flex:1 1 auto}
  @media(max-width:520px){.entry{flex-direction:column}
                          .entry .fi{width:100%;flex:none}}

  /* ---- The code to scan: one card, not two ---- */
  .aside{border:1px solid var(--border);background:var(--white)}
  .aside .qr{background:#fff;padding:18px 18px 12px;text-align:center;line-height:0}
  /* White behind the square whatever the theme - a QR inverted for dark
     mode is one most phone cameras will not read. */
  .aside .qr svg{display:block;width:100%;height:auto}
  .aside .cap{font-family:var(--f-head);font-size:var(--fs-micro);font-weight:700;
              letter-spacing:.08em;text-transform:uppercase;color:var(--muted);
              text-align:center;padding:0 14px 14px;background:#fff;line-height:1.4}
  .aside .key{border-top:1px solid var(--border);padding:14px}
  .aside .key .cap{padding:0 0 6px;background:none;text-align:left}
  .aside .key code{display:block;font-family:'Consolas','SF Mono',monospace;font-size:12.5px;
                   font-weight:700;letter-spacing:.1em;word-break:break-all;
                   color:var(--ink);line-height:1.75}
</style>
@endsection

@section('content')
  <div class="page-head">
    <div class="crumb">Account security</div>
    <h2>Set up your authenticator</h2>
    <p>Signing in will ask for a six-digit code from your phone as well as your password.
       Setting it up takes a minute, and you only do it once.</p>
  </div>

  @if($required)
    <div class="note">
      <strong>Required for your role</strong>
      You sign or approve enforcement documents, so a password on its own is not enough to
      reach them. Finish this to continue into the platform.
    </div>
  @endif

  @if($errors->any())
    <div class="errors">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</div>
  @endif

  <section>
    <div class="enrol">
      <ol class="steps">
        <li>
          <b>Install an authenticator app</b>
          <p>Skip this if you already have one. Free, from the Play Store or the App Store.</p>
          <div class="apps">
            <em>Google Authenticator</em><em>Microsoft Authenticator</em><em>Authy</em>
          </div>
        </li>

        <li>
          <b>Scan the code with it</b>
          <p>In the app, choose <strong>Add account</strong>, then <strong>Scan a QR code</strong>,
             and point your phone at the square.</p>
        </li>

        <li>
          <b>Enter the six digits it shows</b>
          <p>Your app now lists &ldquo;{{ config('two_factor.issuer') }}&rdquo; with a code that changes
             every 30 seconds. If one is refused, wait for the next.</p>

          <form method="post" action="{{ route('two-factor.confirm') }}" class="entry">
            @csrf
            <input class="fi code-in" id="code" name="code" type="text" inputmode="numeric"
                   autocomplete="one-time-code" autofocus required maxlength="10"
                   placeholder="000000" aria-label="Code from your authenticator app">
            <button type="submit" class="btn btn-success">Turn on</button>
          </form>
        </li>
      </ol>

      <div class="aside">
        {{-- Drawn by this server, not fetched from an image service with
             the secret in the URL. See App\Services\TwoFactor::qrSvg(). --}}
        <div class="qr">{!! $qr !!}</div>
        <div class="cap">Scan with your phone</div>
        <div class="key">
          <div class="cap">Or type this key instead</div>
          <code>{{ trim(chunk_split($secret, 4, ' ')) }}</code>
          <div class="hint">For a camera that will not focus, or an app on a computer.
            Choose &ldquo;time-based&rdquo; if asked.</div>
        </div>
      </div>
    </div>
  </section>
@endsection

@section('foot')
  @unless($required)
    <a href="{{ route('profile.edit') }}">Not now &mdash; back to My Account</a>
    <span class="sep">&middot;</span>
  @endunless
  Stuck? Ask your platform administrator to check your account.
@endsection
