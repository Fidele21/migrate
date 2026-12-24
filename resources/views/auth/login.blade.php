<!DOCTYPE html>
{{-- no-js until the script two lines into <head> says otherwise. The form
     is hidden behind a button, and hiding it with CSS that assumes
     JavaScript would lock out anybody whose JavaScript did not arrive -
     which on a government network is not a hypothetical. See .no-js
     below, where the sheet simply shows the form outright. --}}
<html lang="en" class="no-js">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script>document.documentElement.className = 'js';</script>
<title>Sign in &mdash; Inspection Data Management System</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' fill='%2334A8DB'/><text x='50' y='68' font-size='40' font-family='sans-serif' font-weight='800' fill='%23FFFFFF' text-anchor='middle'>CoK</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">

@php
  /* The City's own photographs, however many have been put in
     public/images/kigali - see App\Services\Branding::cityscapes().
     Nothing in this repository chooses a picture of Kigali on the
     City's behalf; until there is one the page draws its own artwork. */
  $shots  = \App\Services\Branding::cityscapes();
  $quotes = array_values(array_filter(config('branding.quotes', [])));
  $credit = config('branding.photo_credit');

  /* The second factor, asked over this page rather than on one of its
     own - see auth/partials/two-factor-dialog.blade.php. Set by
     App\Http\Controllers\TwoFactorChallengeController, which renders
     THIS view with it; null on an ordinary visit to the sign-in page,
     which is every other time. */
  $tf = $twoFactor ?? null;

  /* The form opens by itself when there is something in it to read -
     an error to correct, or a notice about a password just reset.
     Making somebody click Sign in to find out why their last attempt
     failed would be a riddle, not a landing page.

     Not while the dialog is up. The errors and the notice then belong
     to the dialog and are shown inside it; the sheet sliding open
     behind would repeat them in a second place, underneath something
     the officer cannot read them through. */
  $openAtOnce = ! $tf && ($errors->any() || session('status'));
@endphp

@if($shots)
  {{-- The first photograph is what the page is judged on before anything
       else has loaded, so it is fetched at high priority and the rest
       follow lazily as the rotation reaches them. --}}
  <link rel="preload" as="image" href="{{ $shots[0] }}" fetchpriority="high">
@endif

<style>
  /* ==========================================================
     City of Kigali design system
     Inter throughout. Square corners. The platform's green.
     ========================================================== */
  :root{
    --secondary:#FFEB3B;
    --danger:#E74C3C;
    --tertiary:#5b645f;
    --ink:#141916;
    --body-text:#3a423e;
    --white:#FFFFFF;
    --border:#d7ddd9;
    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;

    /* The green the platform's own header wears, so the first screen an
       officer sees is the colour of every screen after it. */
    --city-green:#2E7D32;
    --city-greenDark:#1B5E20;
  }

  *{box-sizing:border-box;margin:0;padding:0}

  html,body{height:100%}
  body{font-family:var(--f-body);font-size:14px;line-height:1.55;color:var(--body-text);
       background:#0A1A0E;-webkit-font-smoothing:antialiased;overflow:hidden}

  /* ══════════ The stage ══════════
     One screen, the city on all of it, and the business of signing in
     brought over the top of it when it is asked for. */
  .stage{position:relative;height:100%;display:flex;flex-direction:column;
         isolation:isolate;overflow:hidden}

  /* ---------- The photographs ----------
     All of them in the markup, one visible at a time, crossfading. They
     are stacked rather than swapped into one <img> because swapping a
     src shows a blank frame while the next file downloads - and the
     whole point of this page is that it is never caught looking
     unfinished.

     The slow drift is 24 seconds for a 6% scale: slow enough that the
     eye reads it as depth rather than as movement, which is the line
     between a photograph that is alive and one that is fidgeting. */
  .shot{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;
        z-index:-3;opacity:0;transition:opacity 1.4s ease-in-out}
  .shot.on{opacity:1;animation:drift 24s ease-out forwards}
  @keyframes drift{from{transform:scale(1)}to{transform:scale(1.06)}}

  .art{position:absolute;inset:0;width:100%;height:100%;z-index:-3;display:block}

  /* The scrim. A photograph's own brightness is not something a
     stylesheet can know, and white lettering laid over an unknown image
     is a gamble taken on every reader - dark at the foot where the
     words are, clear through the upper middle where the city is. */
  .stage::before{content:'';position:absolute;inset:0;z-index:-2;
    background:
      linear-gradient(180deg, rgb(8 22 12 / 76%) 0%, rgb(8 22 12 / 22%) 34%, rgb(6 18 10 / 92%) 100%),
      linear-gradient(90deg, rgb(6 18 10 / 55%) 0%, rgb(6 18 10 / 0%) 55%)}

  /* ---------- The header ---------- */
  .top{position:relative;display:flex;align-items:center;justify-content:space-between;
       gap:20px;padding:26px 46px;flex-wrap:wrap}
  @media(max-width:860px){.top{padding:20px 22px}}

  .brand{display:flex;align-items:center;gap:14px}
  .brand .mark-img{width:48px;height:48px;object-fit:contain;flex-shrink:0;display:block;
                   background:#fff;padding:5px}
  .brand .mark{width:48px;height:48px;background:#fff;display:flex;align-items:center;
               justify-content:center;font-family:var(--f-head);font-weight:800;font-size:15px;
               color:var(--city-green);flex-shrink:0}
  .brand .rep{font-family:var(--f-head);font-size:9px;font-weight:700;letter-spacing:2.2px;
              text-transform:uppercase;color:rgb(255 255 255 / 78%)}
  .brand .name{font-family:var(--f-head);font-size:18px;font-weight:800;line-height:1.15;
               letter-spacing:-.2px;color:#fff}

  .top-note{font-family:var(--f-head);font-size:10px;font-weight:600;letter-spacing:1.4px;
            text-transform:uppercase;color:rgb(255 255 255 / 62%)}
  @media(max-width:860px){.top-note{display:none}}

  /* ---------- What the page says while it waits ---------- */
  .middle{position:relative;flex:1;display:flex;align-items:flex-end;
          padding:0 46px 40px;min-height:0}
  @media(max-width:860px){.middle{padding:0 22px 26px}}

  .say{max-width:780px}

  .say h1{font-family:var(--f-head);font-size:clamp(30px,4.4vw,56px);font-weight:800;
          color:#fff;line-height:1.06;letter-spacing:-1.6px;margin-bottom:18px;
          text-wrap:balance}

  /* The quotes, one at a time, in the same place. position:absolute on
     every one of them so the block does not change height as a longer
     line comes round - a landing page that jumps as it reads is worse
     than one that says nothing. The wrapper holds the height of the
     tallest. */
  .quotes{position:relative;min-height:112px;max-width:620px}
  @media(max-width:860px){.quotes{min-height:132px}}
  .quote{position:absolute;inset:0;opacity:0;transform:translateY(8px);
         transition:opacity .9s ease,transform .9s ease;pointer-events:none}
  .quote.on{opacity:1;transform:none}
  .quote .line{font-family:var(--f-head);font-size:clamp(17px,1.7vw,21px);font-weight:600;
               color:#fff;line-height:1.38;letter-spacing:-.2px;margin-bottom:8px}
  /* The brand yellow, as a rule before the line rather than as quote
     marks: this is the City saying something about its own work, not a
     quotation from somebody. */
  .quote .line::before{content:'';display:block;width:34px;height:3px;
                       background:var(--secondary);margin-bottom:14px}
  .quote .note{font-size:14px;line-height:1.65;color:rgb(255 255 255 / 76%);max-width:56ch}

  /* ---------- The way in ---------- */
  .acts{position:relative;display:flex;align-items:center;gap:18px;flex-wrap:wrap;
        padding:0 46px 34px}
  @media(max-width:860px){.acts{padding:0 22px 26px}}

  .enter{display:inline-flex;align-items:center;gap:11px;border:0;cursor:pointer;
         background:var(--city-green);color:#fff;padding:16px 30px;
         font-family:var(--f-head);font-size:12.5px;font-weight:700;letter-spacing:1.6px;
         text-transform:uppercase;transition:background .18s,transform .18s}
  .enter:hover{background:var(--city-greenDark);transform:translateY(-1px)}
  .enter:focus-visible{outline:2px solid #fff;outline-offset:3px}
  .enter svg{width:15px;height:15px;fill:none;stroke:currentColor;stroke-width:2.4;
             stroke-linecap:round;stroke-linejoin:round}

  .acts .aside{font-family:var(--f-head);font-size:10.5px;font-weight:600;letter-spacing:1px;
               text-transform:uppercase;color:rgb(255 255 255 / 58%)}

  /* ---------- The foot of the picture ---------- */
  .stage-foot{position:relative;display:flex;justify-content:space-between;align-items:center;
              gap:18px;padding:0 46px 22px;font-family:var(--f-head);font-size:10px;
              letter-spacing:.9px;text-transform:uppercase;color:rgb(255 255 255 / 48%)}
  @media(max-width:860px){.stage-foot{padding:0 22px 18px;font-size:9px}}
  .stage-foot .credit{text-transform:none;letter-spacing:0;font-size:10px}

  /* The dots. Not only decoration: a reader who liked a photograph can
     go back to it, and they say how many there are. */
  .dots{display:flex;gap:7px;align-items:center}
  .dots button{width:22px;height:3px;padding:0;border:0;cursor:pointer;
               background:rgb(255 255 255 / 30%);transition:background .25s}
  .dots button[aria-current="true"]{background:var(--secondary)}
  .dots button:hover{background:rgb(255 255 255 / 60%)}
  .dots button:focus-visible{outline:2px solid #fff;outline-offset:3px}

  /* ══════════ Signing in ══════════
     A sheet over the city rather than a second page: the photograph is
     still there behind it, dimmed, so clicking Sign in reads as a step
     forward on the same screen and Escape reads as a step back. */
  .signin{position:fixed;inset:0;z-index:40;display:flex;justify-content:flex-end}
  .js .signin{visibility:hidden}
  .js body.open .signin,.js .signin.open{visibility:visible}

  .signin-veil{position:absolute;inset:0;background:rgb(4 14 8 / 55%);
               opacity:0;transition:opacity .32s ease;
               -webkit-backdrop-filter:blur(3px);backdrop-filter:blur(3px)}
  .signin.open .signin-veil{opacity:1}

  .sheet{position:relative;width:min(100%,468px);height:100%;background:var(--white);
         padding:44px 46px;overflow-y:auto;box-shadow:-18px 0 60px rgb(4 14 8 / 34%);
         transform:translateX(100%);transition:transform .34s cubic-bezier(.2,.8,.25,1)}
  .signin.open .sheet{transform:none}
  @media(max-width:560px){.sheet{padding:34px 24px 40px}}

  /* With no JavaScript the sheet is simply the page: no veil, no
     transform, nothing to click first. */
  .no-js .signin{position:static;display:block}
  .no-js .signin-veil{display:none}
  .no-js .sheet{width:100%;height:auto;transform:none;box-shadow:none;
                max-width:520px;margin:0 auto}
  .no-js .enter{display:none}

  .sheet-close{position:absolute;top:16px;right:16px;width:34px;height:34px;border:0;
               background:none;cursor:pointer;color:var(--tertiary);font-size:20px;
               line-height:1;display:flex;align-items:center;justify-content:center}
  .sheet-close:hover{color:var(--ink)}
  .sheet-close:focus-visible{outline:2px solid var(--city-green);outline-offset:2px}
  .no-js .sheet-close{display:none}

  .sheet h2{font-family:var(--f-head);font-size:25px;font-weight:700;color:var(--ink);
            margin-bottom:7px;letter-spacing:-.3px}
  .sheet .lead{font-size:14px;margin-bottom:28px;color:var(--body-text)}

  label{display:block;font-family:var(--f-head);font-size:11px;font-weight:700;
        letter-spacing:.9px;text-transform:uppercase;color:var(--tertiary);margin-bottom:7px}

  input[type=email],input[type=password],input[type=text]{
    width:100%;font-family:var(--f-body);font-size:15px;padding:12px 14px;
    border:1px solid var(--border);background:var(--white);color:var(--ink);
    transition:border-color .18s,box-shadow .18s}
  input::placeholder{color:#9aa39d}
  input:focus{outline:none;border-color:var(--city-green);
              box-shadow:0 0 0 3px rgb(46 125 50 / 15%)}

  .field{margin-bottom:20px}

  .forgot-link{font-family:var(--f-head);font-size:11px;font-weight:600;letter-spacing:.4px;
               color:var(--city-green);text-decoration:none}
  .forgot-link:hover{text-decoration:underline}

  .pw-wrap{position:relative}
  .pw-wrap input{padding-right:64px}
  .pw-toggle{position:absolute;right:0;top:0;height:100%;padding:0 14px;border:0;
             background:none;cursor:pointer;font-family:var(--f-head);font-size:10.5px;
             font-weight:700;letter-spacing:.8px;text-transform:uppercase;
             color:var(--tertiary)}
  .pw-toggle:hover{color:var(--city-green)}

  .remember{display:flex;align-items:center;gap:9px;margin-bottom:26px;
            font-family:var(--f-body);font-size:13.5px;font-weight:400;letter-spacing:0;
            text-transform:none;color:var(--body-text);cursor:pointer}
  .remember input{width:15px;height:15px;accent-color:var(--city-green);cursor:pointer}

  .btn{width:100%;padding:13px;border:0;cursor:pointer;background:var(--city-green);
       color:#fff;font-family:var(--f-head);font-size:12.5px;font-weight:700;
       letter-spacing:1.3px;text-transform:uppercase;transition:background .18s}
  .btn:hover{background:var(--city-greenDark)}
  .btn:focus-visible{outline:2px solid var(--city-green);outline-offset:2px}
  .btn:disabled{background:var(--tertiary);cursor:default}

  /* ---------- Notices ---------- */
  .alert{padding:13px 15px;margin-bottom:22px;font-size:13.5px;line-height:1.6;
         border-left:3px solid var(--danger);background:#FDECEA;color:#8B2A20}
  .alert strong{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:700;
                letter-spacing:.9px;text-transform:uppercase;margin-bottom:4px;
                color:var(--danger)}
  .alert.ok{border-left-color:var(--city-green);background:#E9F5EE;color:#1F5C23}
  .alert.ok strong{color:var(--city-greenDark)}

  .wa-help{margin-top:10px;padding-top:9px;border-top:1px solid rgb(139 42 32 / 18%);
           font-size:12.5px}
  .wa-link{display:inline-flex;align-items:center;gap:6px;margin-top:5px;
           font-family:var(--f-head);font-size:11.5px;font-weight:700;letter-spacing:.4px;
           color:#128C7E;text-decoration:none}
  .wa-link:hover{text-decoration:underline}

  .help{margin-top:28px;padding-top:20px;border-top:1px solid var(--border);
        font-size:13px;line-height:1.7;color:var(--body-text)}
  .help strong{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.9px;
               text-transform:uppercase;color:var(--tertiary);display:block;margin-bottom:5px}

  .sheet-foot{margin-top:24px;font-family:var(--f-head);font-size:10px;letter-spacing:.8px;
              text-transform:uppercase;color:var(--tertiary)}

  /* ---------- A short screen ----------
     A laptop at 1366x640 with the browser chrome taken off has about
     560px of height. The stage stops trying to be one screen there and
     scrolls, rather than squeezing the quote block into nothing. */
  @media(max-height:620px){
    body{overflow:auto}
    .stage{height:auto;min-height:100%}
    .middle{padding-top:40px}
    .quotes{min-height:0;margin-bottom:26px}
    .quote{position:relative;inset:auto}
    .quote:not(.on){display:none}
  }

  /* ---------- Asked for stillness ----------
     prefers-reduced-motion is a setting people turn on because movement
     makes them unwell. The page keeps all of its content and gives up
     every animation: no drift, no crossfade, no slide. The rotation
     itself is stopped in the script, not here. */
  @media(prefers-reduced-motion:reduce){
    .shot,.quote,.sheet,.signin-veil{transition:none}
    .shot.on{animation:none}
    .enter:hover{transform:none}
  }
</style>
</head>
<body class="{{ $openAtOnce ? 'open' : '' }}">

<div class="stage" id="stage">

  {{-- ---------- The city ---------- --}}
  @if($shots)
    @foreach($shots as $i => $shot)
      <img src="{{ $shot }}" alt="" aria-hidden="true"
           class="shot {{ $i === 0 ? 'on' : '' }}" data-shot="{{ $i }}"
           @if($i === 0) fetchpriority="high" @else loading="lazy" @endif>
    @endforeach
  @else
    {{-- Until there are photographs: this page's own artwork, not a
         photograph and not pretending to be one - hills, a skyline on
         them and a morning sky, drawn in the City's own green. Kigali is
         a city built across hills and that is what the drawing is of. It
         gives way the moment real photographs are dropped in. --}}
    <svg class="art" viewBox="0 0 1200 900" preserveAspectRatio="xMidYMax slice"
         aria-hidden="true" focusable="false">
      <defs>
        <linearGradient id="sky" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%"   stop-color="#0B3B5C"/>
          <stop offset="38%"  stop-color="#1E6E8C"/>
          <stop offset="70%"  stop-color="#4FA3B8"/>
          <stop offset="100%" stop-color="#F2C56B"/>
        </linearGradient>
        <linearGradient id="hillFar" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" stop-color="#2E7D32" stop-opacity=".55"/>
          <stop offset="100%" stop-color="#1B5E20" stop-opacity=".85"/>
        </linearGradient>
        <linearGradient id="hillMid" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" stop-color="#256B2A"/>
          <stop offset="100%" stop-color="#14451A"/>
        </linearGradient>
        <linearGradient id="hillNear" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" stop-color="#14451A"/>
          <stop offset="100%" stop-color="#0A2A10"/>
        </linearGradient>
      </defs>

      <rect width="1200" height="900" fill="url(#sky)"/>
      <circle cx="905" cy="470" r="58" fill="#FFEB3B" opacity=".92"/>
      <circle cx="905" cy="470" r="104" fill="#FFEB3B" opacity=".13"/>

      <path fill="url(#hillFar)"
            d="M0 468 L132 430 L268 462 L402 408 L545 452 L690 404 L832 448 L970 414 L1104 452 L1200 428 L1200 900 L0 900 Z"/>

      <g fill="#0E3A16" opacity=".92">
        <rect x="196" y="516" width="30" height="98"/>
        <rect x="234" y="488" width="22" height="126"/>
        <rect x="266" y="532" width="34" height="82"/>
        <rect x="318" y="500" width="26" height="114"/>
        <rect x="352" y="540" width="20" height="74"/>
        <rect x="392" y="474" width="34" height="140"/>
        <rect x="434" y="520" width="24" height="94"/>
        <rect x="468" y="546" width="30" height="68"/>
        <rect x="556" y="508" width="28" height="106"/>
        <rect x="592" y="536" width="22" height="78"/>
        <rect x="628" y="492" width="32" height="122"/>
        <path d="M700 614 a56 56 0 0 1 112 0 Z"/>
        <rect x="700" y="606" width="112" height="10"/>
        <rect x="836" y="524" width="26" height="90"/>
        <rect x="870" y="548" width="22" height="66"/>
        <rect x="912" y="512" width="30" height="102"/>
        <rect x="950" y="542" width="24" height="72"/>
        <rect x="1004" y="520" width="28" height="94"/>
        <rect x="1042" y="552" width="20" height="62"/>
      </g>

      <g fill="#FFEB3B" opacity=".55">
        <rect x="240" y="500" width="4" height="7"/><rect x="248" y="516" width="4" height="7"/>
        <rect x="398" y="488" width="4" height="7"/><rect x="408" y="506" width="4" height="7"/>
        <rect x="414" y="532" width="4" height="7"/><rect x="634" y="506" width="4" height="7"/>
        <rect x="644" y="528" width="4" height="7"/><rect x="918" y="526" width="4" height="7"/>
        <rect x="926" y="548" width="4" height="7"/><rect x="1010" y="534" width="4" height="7"/>
      </g>

      <path fill="url(#hillMid)"
            d="M0 614 L148 586 L300 616 L452 580 L612 618 L768 584 L920 614 L1076 588 L1200 612 L1200 900 L0 900 Z"/>
      <path fill="url(#hillNear)"
            d="M0 724 L170 686 L356 730 L540 684 L730 732 L910 690 L1080 730 L1200 706 L1200 900 L0 900 Z"/>
    </svg>
  @endif

  {{-- ---------- The header ---------- --}}
  <header class="top">
    <div class="brand">
      @if($cokLogo = \App\Services\Branding::url())
        <img src="{{ $cokLogo }}" alt="City of Kigali" class="mark-img">
      @else
        <div class="mark">CoK</div>
      @endif
      <div>
        <div class="rep">Republic of Rwanda</div>
        <div class="name">City of Kigali</div>
      </div>
    </div>
    <div class="top-note">Inspection Unit &middot; Authorised users only</div>
  </header>

  {{-- ---------- What the page says while it waits ---------- --}}
  <div class="middle">
    <div class="say">
      <h1>Inspection Data&nbsp;Management System</h1>

      @if($quotes)
        <div class="quotes" id="quotes" aria-live="off">
          @foreach($quotes as $i => $quote)
            <figure class="quote {{ $i === 0 ? 'on' : '' }}" data-quote="{{ $i }}">
              <div class="line">{{ $quote['line'] ?? '' }}</div>
              @if($quote['note'] ?? null)
                <figcaption class="note">{{ $quote['note'] }}</figcaption>
              @endif
            </figure>
          @endforeach
        </div>
      @endif
    </div>
  </div>

  {{-- ---------- The way in ---------- --}}
  <div class="acts">
    <button type="button" class="enter" id="enter"
            aria-expanded="{{ $openAtOnce ? 'true' : 'false' }}" aria-controls="signin">
      Sign in
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14m-6-7 7 7-7 7"/></svg>
    </button>
    <span class="aside">Accounts are issued by the administrator</span>
  </div>

  <div class="stage-foot">
    <span>CoK Inspection Unit &middot; {{ date('Y') }}</span>

    @if(count($shots) > 1)
      <div class="dots" id="dots" role="group" aria-label="Choose a photograph">
        @foreach($shots as $i => $shot)
          <button type="button" data-go="{{ $i }}"
                  aria-current="{{ $i === 0 ? 'true' : 'false' }}"
                  aria-label="Photograph {{ $i + 1 }} of {{ count($shots) }}"></button>
        @endforeach
      </div>
    @endif

    @if($shots && $credit)<span class="credit">{{ $credit }}</span>@endif
  </div>
</div>

{{-- ══════════ The sheet ══════════ --}}
<div class="signin {{ $openAtOnce ? 'open' : '' }}" id="signin"
     role="dialog" aria-modal="true" aria-label="Sign in">
  <div class="signin-veil" id="veil"></div>

  <div class="sheet">
    <button type="button" class="sheet-close" id="sheet-close"
            aria-label="Close">&times;</button>

    <h2>Sign in</h2>
    <p class="lead">Use the account issued to you by the administrator.</p>

    {{-- Silent while the dialog is up: those messages are the dialog's
         and are shown inside it. See $tf at the top of this file. --}}
    @if(! $tf && session('status'))
      <div class="alert ok">
        <strong>Notice</strong>
        {{ session('status') }}
      </div>
    @endif

    @if(! $tf && $errors->any())
      <div class="alert">
        <strong>Could not sign in</strong>
        {{ $errors->first() }}
        {{-- Only once it looks like someone is genuinely stuck, not on
             the first ordinary typo - see
             AuthController::countFailedAttempt(). --}}
        @if(session('login_fail_count', 0) > 2)
          <div class="wa-help">
            Still stuck?
            <a href="https://wa.me/250782253882" target="_blank" rel="noopener"
               class="wa-link" aria-label="Contact support on WhatsApp">
              <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true">
                <path d="M17.472 14.382c-.297-.149-1.758-.868-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.149-.15.3-.55.45-.75.15-.2.199-.351.3-.586.099-.235-.045-.399-.148-.598-.095-.185-.433-1.045-.666-1.608-.237-.56-.445-.466-.593-.47-.148-.004-.313-.004-.47-.004-.173 0-.447.05-.645.249-.198.198-.767.741-.767 1.78 0 1.04.754 2.045.86 2.192.106.148 1.439 2.197 3.479 3.012 1.65.66 2.295.72 3.14.606.496-.063 1.254-.516 1.431-1.01.173-.496.173-.916.123-1.01-.05-.093-.199-.148-.396-.248z"/>
                <path d="M12.004 2.003c-5.523 0-10 4.477-10 10 0 1.822.489 3.53 1.342 5.005l-1.423 4.153a.75.75 0 0 0 .943.953l4.223-1.376a9.953 9.953 0 0 0 4.915 1.265c5.523 0 10-4.477 10-10s-4.477-10-10-10zm0 18.198c-1.606 0-3.108-.44-4.396-1.207a.75.75 0 0 0-.598-.064l-2.973.969 1.003-2.927a.75.75 0 0 0-.08-.65 8.197 8.197 0 0 1-1.355-4.519c0-4.527 3.68-8.198 8.399-8.198 4.527 0 8.198 3.671 8.198 8.198 0 4.527-3.671 8.398-8.198 8.398z"/>
              </svg>
              Chat with support
            </a>
          </div>
        @endif
      </div>
    @endif

    <form method="post" action="{{ route('login') }}" id="login-form" novalidate>
      @csrf

      <div class="field">
        <label for="email">Email address</label>
        <input type="email" name="email" id="email" required
               autocomplete="username" value="{{ old('email') }}"
               placeholder="name@kigalicity.gov.rw">
      </div>

      <div class="field">
        <div style="display:flex;justify-content:space-between;align-items:baseline">
          <label for="password" style="margin-bottom:7px">Password</label>
          <a href="{{ route('password.request') }}" class="forgot-link">Forgot password?</a>
        </div>
        <div class="pw-wrap">
          <input type="password" name="password" id="password" required
                 autocomplete="current-password">
          <button type="button" class="pw-toggle" id="pw-toggle"
                  aria-label="Show password">Show</button>
        </div>
      </div>

      <label class="remember">
        <input type="checkbox" name="remember" value="1" {{ old('remember') ? 'checked' : '' }}>
        <span>Keep me signed in on this device</span>
      </label>

      <button type="submit" class="btn" id="submit">Sign in</button>
    </form>

    <div class="help">
      <strong>No account?</strong>
      Accounts are created by the platform administrator. There is no self-registration -
      contact the administrator to be issued one.
    </div>

    <div class="sheet-foot">Authorised users only</div>
  </div>
</div>

<script>
(function () {
  'use strict';

  var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---------- The sheet ----------
     Opening it moves focus to the first field, because somebody who
     clicked Sign in came to type. Closing it puts focus back on the
     button they came from, or a keyboard reader is left standing
     nowhere. */
  var sheet  = document.getElementById('signin');
  var enter  = document.getElementById('enter');
  var veil   = document.getElementById('veil');
  var shut   = document.getElementById('sheet-close');
  var email  = document.getElementById('email');

  function open() {
    sheet.classList.add('open');
    enter.setAttribute('aria-expanded', 'true');
    if (email) { setTimeout(function () { email.focus(); }, still ? 0 : 340); }
  }

  function close() {
    sheet.classList.remove('open');
    enter.setAttribute('aria-expanded', 'false');
    enter.focus();
  }

  enter.addEventListener('click', open);
  veil.addEventListener('click', close);
  shut.addEventListener('click', close);

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && sheet.classList.contains('open')) { close(); }
  });

  /* It may already be open - an error to correct, a notice to read -
     in which case the field is where the cursor belongs straight away. */
  if (sheet.classList.contains('open') && email) { email.focus(); }

  /* ---------- The photographs ----------
     Nothing to turn through with one picture, and nothing to turn
     through for a reader who asked for stillness. */
  var shots = [].slice.call(document.querySelectorAll('.shot'));
  var dots  = [].slice.call(document.querySelectorAll('.dots button'));
  var at    = 0;
  var timer = null;

  function show(n) {
    if (!shots.length) { return; }
    n = (n + shots.length) % shots.length;

    shots[at].classList.remove('on');
    dots[at] && dots[at].setAttribute('aria-current', 'false');

    at = n;

    /* The drift animation is restarted rather than left to run on from
       wherever it was: re-adding the class alone does not retrigger it. */
    shots[at].classList.remove('on');
    void shots[at].offsetWidth;
    shots[at].classList.add('on');
    dots[at] && dots[at].setAttribute('aria-current', 'true');
  }

  function start() {
    if (still || shots.length < 2) { return; }
    stop();
    timer = setInterval(function () { show(at + 1); }, 7000);
  }

  function stop() { if (timer) { clearInterval(timer); timer = null; } }

  dots.forEach(function (dot) {
    dot.addEventListener('click', function () {
      show(parseInt(dot.dataset.go, 10));
      start();
    });
  });

  /* A tab nobody is looking at should not be turning photographs, or
     working its way through the set while it sits behind another
     window. */
  document.addEventListener('visibilitychange', function () {
    document.hidden ? stop() : start();
  });

  start();

  /* ---------- The quotes ----------
     Turned on their own clock, a little slower than the photographs and
     deliberately not in step with them: the two landing together every
     time reads as a slideshow, and apart it reads as a page that is
     alive. */
  var quotes = [].slice.call(document.querySelectorAll('.quote'));
  var qAt = 0;

  if (quotes.length > 1 && !still) {
    setInterval(function () {
      if (document.hidden) { return; }
      quotes[qAt].classList.remove('on');
      qAt = (qAt + 1) % quotes.length;
      quotes[qAt].classList.add('on');
    }, 9000);
  }

  /* ---------- The form ---------- */
  var pw = document.getElementById('password');
  var tg = document.getElementById('pw-toggle');

  tg.addEventListener('click', function () {
    var showing = pw.type === 'text';
    pw.type = showing ? 'password' : 'text';
    tg.textContent = showing ? 'Show' : 'Hide';
    tg.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
    pw.focus();
  });

  document.getElementById('login-form').addEventListener('submit', function () {
    var b = document.getElementById('submit');
    b.disabled = true;
    b.textContent = 'Signing in…';
  });
})();
</script>

{{-- Last in the body so it paints over everything on the page, and so
     the sign-in page behind it is complete before it appears. --}}
@if($tf)
  @include('auth.partials.two-factor-dialog', ['tf' => $tf])
@endif

</body>
</html>
