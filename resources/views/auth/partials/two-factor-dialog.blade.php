{{--
  The second factor, asked over the sign-in page rather than on a page
  of its own.

  Rendered by auth/login.blade.php when
  App\Http\Controllers\TwoFactorChallengeController hands it a $tf
  array - so the City's photographs, the quote and the sign-in sheet
  are all still behind it, and an officer never leaves the screen they
  started on. What changed is that there is now a question on top of
  it.

  Server-rendered, with no JavaScript anywhere in it. The dialog is a
  real page at a real URL that happens to draw the sign-in page behind
  itself; nothing is fetched, nothing is toggled. A government network
  that strips scripts gets the same screen, which is the argument the
  host page already makes for its own no-js fallback.

  Classes are prefixed tf- throughout. The host page has its own
  .alert, .btn and .field, and a dialog that borrowed them would be
  restyled by any change to the sheet behind it.
--}}
<style>
  .tf-scrim{position:fixed;inset:0;z-index:900;display:flex;align-items:center;
            justify-content:center;padding:24px 16px;overflow-y:auto;
            background:rgb(6 22 10 / 62%);
            -webkit-backdrop-filter:blur(3px);backdrop-filter:blur(3px);
            animation:tf-fade .2s ease-out}
  @keyframes tf-fade{from{opacity:0}to{opacity:1}}

  .tf-modal{position:relative;width:100%;max-width:{{ $tf['screen'] === 'choose' ? '470px' : '430px' }};
            background:var(--white);margin:auto;
            box-shadow:0 26px 70px rgb(2 12 5 / 52%);
            animation:tf-rise .24s cubic-bezier(.2,.8,.25,1)}
  @keyframes tf-rise{from{opacity:0;transform:translateY(12px) scale(.985)}to{opacity:1;transform:none}}
  @media(prefers-reduced-motion:reduce){.tf-scrim,.tf-modal{animation:none}}

  .tf-head{padding:24px 26px 0}
  .tf-head h2{font-family:var(--f-head);font-size:23px;font-weight:700;
              color:var(--ink);line-height:1.25;letter-spacing:-.01em}
  .tf-head p{font-size:13.5px;color:var(--body-text);margin-top:8px;line-height:1.55}

  /* The blue strip: what is being asked, said once, above the options. */
  .tf-prompt{display:flex;gap:11px;align-items:flex-start;background:#0F5C8C;color:#fff;
             padding:13px 16px;margin:18px 26px 0;font-size:13.5px;line-height:1.5;font-weight:500}
  .tf-prompt svg{flex:0 0 18px;width:18px;height:18px;fill:#fff;margin-top:1px}

  .tf-body{padding:20px 26px 24px}
  .tf-foot{border-top:1px solid var(--border);padding:14px 26px;text-align:center}
  .tf-foot a{font-family:var(--f-head);font-size:12px;font-weight:700;letter-spacing:.09em;
             text-transform:uppercase;color:#0F5C8C;text-decoration:none;padding:4px 6px}
  .tf-foot a:hover{text-decoration:underline}
  .tf-foot .tf-sep{margin:0 5px;color:var(--border)}

  .tf-err{background:#FDECEA;border-left:4px solid var(--danger);padding:12px 15px;
          margin-bottom:17px;font-size:13px;color:#8E1F16;line-height:1.5}
  .tf-err li{list-style:none}
  .tf-note{background:#FFF6DF;border-left:4px solid var(--secondary);padding:13px 15px;
           font-size:12.8px;color:#6B5200;line-height:1.55}
  .tf-note strong{display:block;font-family:var(--f-head);margin-bottom:3px}

  /* ---- The list of ways in ---- */
  .tf-ways{border:1px solid var(--border)}
  .tf-ways form{margin:0}
  .tf-ways form+form{border-top:1px solid var(--border)}
  .tf-way{display:flex;align-items:center;gap:15px;width:100%;text-align:left;background:none;
          border:0;padding:16px 18px;cursor:pointer;font-family:var(--f-body);transition:background .18s}
  .tf-way:hover{background:#f3f6f3}
  .tf-way:focus-visible{outline:2px solid #0F5C8C;outline-offset:-2px}
  .tf-way .tf-ico{flex:0 0 40px;height:40px;display:flex;align-items:center;justify-content:center}
  .tf-way .tf-ico svg{width:19px;height:19px;fill:#fff}
  .tf-way .tf-ico.mail{background:#1B74C4}
  .tf-way .tf-ico.app{background:#D83A32}
  .tf-way .tf-txt{flex:1 1 auto;min-width:0}
  .tf-way .tf-txt b{display:block;font-family:var(--f-head);font-size:15px;font-weight:600;
                    color:var(--ink);line-height:1.4}
  .tf-way .tf-txt span{display:block;font-size:13.2px;color:var(--tertiary);
                       overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .tf-way .tf-go{flex:0 0 auto;color:var(--tertiary);font-size:19px;line-height:1}

  /* ---- The code field ---- */
  .tf-label{display:block;font-family:var(--f-head);font-size:11px;font-weight:800;
            letter-spacing:.08em;text-transform:uppercase;color:var(--tertiary);margin-bottom:7px}
  .tf-code{width:100%;padding:13px 13px 13px 24px;border:1px solid var(--border);
           font-family:var(--f-body);font-size:26px;font-weight:700;letter-spacing:.4em;
           text-align:center;color:var(--ink);background:var(--white)}
  .tf-code:focus{outline:none;border-color:var(--city-green);box-shadow:0 0 0 3px rgb(46 125 50 / 15%)}
  .tf-hint{font-size:11.5px;color:var(--tertiary);margin-top:7px;line-height:1.5}

  .tf-btn{width:100%;padding:13px;background:var(--city-green);color:#fff;border:0;
          font-family:var(--f-head);font-size:13px;font-weight:700;letter-spacing:1.2px;
          text-transform:uppercase;cursor:pointer;transition:background .18s}
  .tf-btn:hover{background:var(--city-greenDark)}
  .tf-btn.ghost{background:none;color:#0F5C8C;box-shadow:inset 0 0 0 1px #0F5C8C;
                padding:9px;font-size:11.5px;width:auto;min-width:180px}
  .tf-btn.ghost:hover{background:#0F5C8C;color:#fff}

  @media(max-width:520px){
    .tf-scrim{padding:0;align-items:stretch}
    .tf-modal{max-width:none;min-height:100%;display:flex;flex-direction:column}
    .tf-body{flex:1 1 auto}
  }
</style>

<div class="tf-scrim">
  {{-- role=dialog and aria-modal so it is announced as one. No focus
       trap: the sign-in sheet behind it is decoration at this point,
       and a trap written in JavaScript would stop working on exactly
       the browsers this page is careful about. --}}
  <div class="tf-modal" role="dialog" aria-modal="true" aria-labelledby="tf-title">

    @if($tf['screen'] === 'choose')

      <div class="tf-head"><h2 id="tf-title">Where to send your code</h2></div>

      <div class="tf-prompt">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm1 15h-2v-6h2Zm0-8h-2V7h2Z"/></svg>
        <span>Your password was accepted. Choose how to receive the code that completes your sign-in.</span>
      </div>

      <div class="tf-body">
        @if($errors->any())
          <div class="tf-err">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</div>
        @endif

        <div class="tf-ways">
          @if(isset($tf['methods']['email']))
            <form method="post" action="{{ route('two-factor.method') }}">
              @csrf
              <input type="hidden" name="method" value="email">
              <button type="submit" class="tf-way">
                <span class="tf-ico mail" aria-hidden="true">
                  <svg viewBox="0 0 24 24"><path d="M20 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2Zm0 4.2-8 4.8-8-4.8V6l8 4.8L20 6Z"/></svg>
                </span>
                <span class="tf-txt">
                  <b>Email</b>
                  <span>Send the code to {{ $tf['maskedEmail'] }}</span>
                </span>
                <span class="tf-go" aria-hidden="true">&rsaquo;</span>
              </button>
            </form>
          @endif

          @if(isset($tf['methods']['app']))
            <form method="post" action="{{ route('two-factor.method') }}">
              @csrf
              <input type="hidden" name="method" value="app">
              <button type="submit" class="tf-way">
                <span class="tf-ico app" aria-hidden="true">
                  <svg viewBox="0 0 24 24"><path d="M12 1 3 5v6c0 5.5 3.8 10.7 9 12 5.2-1.3 9-6.5 9-12V5l-9-4Zm0 10.5h7c-.5 4.1-3.2 7.9-7 9V11.5H5V6.3l7-3.1v8.3Z"/></svg>
                </span>
                <span class="tf-txt">
                  <b>Authenticator app</b>
                  <span>Use the code from your authenticator app</span>
                </span>
                <span class="tf-go" aria-hidden="true">&rsaquo;</span>
              </button>
            </form>
          @endif
        </div>
      </div>

      <div class="tf-foot"><a href="{{ route('login') }}">Cancel</a></div>

    @else

      <div class="tf-head">
        <h2 id="tf-title">Enter your code</h2>
        @if($tf['method'] === 'app')
          <p>Open your authenticator app and type the six digits showing for
             &ldquo;{{ config('two_factor.issuer') }}&rdquo;.</p>
        @elseif($tf['codeSent'])
          <p>We have emailed a code to <strong>{{ $tf['maskedEmail'] }}</strong>. It expires in
             {{ config('two_factor.email.ttl_minutes', 10) }} minutes.</p>
        @else
          <p>We will email a code to <strong>{{ $tf['maskedEmail'] }}</strong>.</p>
        @endif
      </div>

      <div class="tf-body">
        @if($errors->any())
          <div class="tf-err">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</div>
        @endif

        @if($tf['method'] === 'email' && ! $tf['codeSent'])
          {{-- No code outstanding - none asked for yet, or the last was
               used up by wrong guesses. Nothing is mailed by loading
               this page; the officer asks. --}}
          @if($tf['codeDead'])
            <div class="tf-note" style="margin-bottom:17px">
              <strong>That code has been used up</strong>
              Too many wrong attempts were made against it. Ask for a fresh one below.
            </div>
          @endif

          <form method="post" action="{{ route('two-factor.send') }}">
            @csrf
            <button type="submit" class="tf-btn">
              {{ $tf['codeDead'] ? 'Send me a new code' : 'Email my code' }}
            </button>
          </form>

        @else
          <form method="post" action="{{ route('two-factor.verify') }}">
            @csrf
            <label class="tf-label" for="tf-code">Six-digit code</label>
            {{-- inputmode numeric brings up the number pad on a phone, but
                 the field stays type=text: a recovery code is accepted
                 here too, and a number field would refuse its letters
                 and hyphen. --}}
            <input class="tf-code" id="tf-code" name="code" type="text" inputmode="numeric"
                   autocomplete="one-time-code" autofocus required maxlength="40"
                   placeholder="000000" aria-describedby="tf-code-hint">
            <div class="tf-hint" id="tf-code-hint">
              @if($tf['method'] === 'app')
                The code changes every 30 seconds. If one is refused, wait for the next.
              @else
                Check your inbox, and your junk folder. Only the most recent code works.
              @endif
            </div>
            <button type="submit" class="tf-btn" style="margin-top:17px">Sign in</button>
          </form>

          @if($tf['method'] === 'email')
            <form method="post" action="{{ route('two-factor.send') }}" style="margin-top:13px;text-align:center">
              @csrf
              @if($tf['resendIn'] > 0)
                <span class="tf-hint">Didn't arrive? You can ask for another in {{ $tf['resendIn'] }} second(s).</span>
              @else
                <button type="submit" class="tf-btn ghost">Send another code</button>
              @endif
            </form>
          @endif
        @endif

        @if($tf['method'] === 'app')
          <div class="tf-note" style="margin-top:20px">
            <strong>Phone lost or replaced?</strong>
            @if($tf['recoveryCodesLeft'] > 0)
              Type one of your recovery codes in the box above instead. You have
              {{ $tf['recoveryCodesLeft'] }} left, and each one works once.
            @else
              You have no recovery codes left &mdash; choose Email instead, or ask your
              administrator to reset the authenticator app on your account.
            @endif
          </div>
        @endif
      </div>

      <div class="tf-foot">
        @if($tf['otherMethods'])
          <a href="{{ route('two-factor.challenge') }}">Use a different method</a>
          <span class="tf-sep">|</span>
        @endif
        <a href="{{ route('login') }}">Cancel</a>
      </div>

    @endif

  </div>
</div>
