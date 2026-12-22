{{--
  The premises owner portal's shell.

  Stands alone: no layouts/app, no sidebar, no sign-in. The reader is a
  business owner or their representative, on a phone more often than not,
  who has never seen this platform and has no account on it.

  THE DESIGN SYSTEM IS HERE AND NOWHERE ELSE. Tokens, components, type
  scale and breakpoints all live in this file, and the pages that extend
  it use the classes rather than inventing their own inline styles. The
  first version of this portal styled everything inline and became
  impossible to keep consistent across three screens.

  THE PALETTE IS THE CITY'S OWN, taken from the coat of arms at the top of
  every page: the sky blue of the disc, the gold of the scroll, the green
  of the hills. Not invented, and not the darker navy the first version
  used - a page carrying the crest should agree with it.

  CARRIED, NOT REFERENCED. The styles are inline in this file rather than
  in a compiled bundle, as report/verify.blade.php does, because this page
  opens from an email on whatever connection the owner has. A stylesheet
  that fails to arrive would leave somebody reading inspection findings
  down an unstyled column. The font is the only external request, and it
  degrades to the system stack.
--}}
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <meta name="theme-color" content="#34A8DB">

  {{-- Nothing here reaches a search engine, and the URL is the
       credential, so it must not travel in a referrer to anywhere. --}}
  <meta name="robots" content="noindex, nofollow, noarchive">
  <meta name="referrer" content="no-referrer">

  <title>@yield('title', 'Respond to an inspection') &mdash; City of Kigali</title>

  <link rel="icon" href="{{ asset('images/cok-logo-sm.png') }}">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

  <style>
    /* ==============================================================
       Tokens
       ============================================================== */
    :root{
      /* The crest: the blue of the disc, the gold of the scroll, the
         green of the hills. */
      --blue:#34A8DB;  --blue-dark:#1C87B6; --blue-deep:#13607F;
      --blue-wash:#EAF6FC; --blue-line:#BFE3F3;
      --gold:#FFD200;  --gold-wash:#FFF8E1; --gold-line:#F3DFA0;
      --green:#00A651; --green-wash:#E8F7EF; --green-line:#A9DEC2;
      --red:#D64541;   --red-wash:#FDEDEC;   --red-line:#F3C6C4;

      --ink:#16202A; --body:#49565F; --muted:#78868F;
      --line:#DFE6EA; --line-soft:#EDF1F4;
      --paper:#FFFFFF; --canvas:#F4F7F9;

      --r-sm:8px; --r:12px; --r-lg:16px; --r-pill:999px;
      --sh-sm:0 1px 2px rgb(22 32 42 / 6%);
      --sh:0 2px 10px rgb(22 32 42 / 7%);
      --sh-lg:0 12px 32px rgb(22 32 42 / 12%);

      --f:'Inter','Segoe UI Variable','Segoe UI',system-ui,-apple-system,Helvetica,Arial,sans-serif;

      /* The sticky header's height, so anchored scrolling clears it. */
      --head-h:64px;
    }

    *,*::before,*::after{box-sizing:border-box}

    html{-webkit-text-size-adjust:100%;scroll-behavior:smooth}
    @media (prefers-reduced-motion:reduce){
      html{scroll-behavior:auto}
      *{animation-duration:.01ms!important;transition-duration:.01ms!important}
    }

    body{
      margin:0;background:var(--canvas);color:var(--ink);
      font-family:var(--f);font-size:16px;line-height:1.55;font-weight:400;
      -webkit-font-smoothing:antialiased;
    }

    /* ==============================================================
       Masthead — the crest, and who is writing
       ============================================================== */
    .mast{background:linear-gradient(135deg,var(--blue) 0%,var(--blue-dark) 100%);
          color:#fff;box-shadow:var(--sh)}
    .mast-in{max-width:1100px;margin:0 auto;padding:14px 18px;
             display:flex;align-items:center;gap:14px}
    .crest{width:46px;height:46px;flex:none;border-radius:50%;background:#fff;
           padding:3px;box-shadow:0 2px 8px rgb(0 0 0 / 18%)}
    .crest img{width:100%;height:100%;object-fit:contain;display:block}
    .mast-txt{min-width:0}
    .mast-txt h1{margin:0;font-size:16px;font-weight:800;letter-spacing:-.01em;
                 line-height:1.2;color:#fff}
    .mast-txt p{margin:2px 0 0;font-size:13px;color:rgb(255 255 255 / 88%);font-weight:500}

    @media (min-width:700px){
      .mast-in{padding:16px 24px;gap:16px}
      .crest{width:54px;height:54px}
      .mast-txt h1{font-size:18px}
    }

    /* ==============================================================
       Status strip — the deadline, on every screen, always
       ============================================================== */
    .strip{background:var(--blue-wash);border-bottom:1px solid var(--blue-line);
           color:var(--blue-deep)}
    .strip.is-urgent{background:var(--gold-wash);border-bottom-color:var(--gold-line);
                     color:#7A5B00}
    .strip.is-closed{background:var(--red-wash);border-bottom-color:var(--red-line);
                     color:#8E2622}
    .strip.is-done{background:var(--green-wash);border-bottom-color:var(--green-line);
                   color:#006633}
    .strip-in{max-width:1100px;margin:0 auto;padding:10px 18px;
              display:flex;gap:10px;align-items:center;justify-content:space-between;
              flex-wrap:wrap;font-size:14px;font-weight:600}
    @media (min-width:700px){ .strip-in{padding:11px 24px} }

    /* ==============================================================
       Page
       ============================================================== */
    .wrap{max-width:1100px;margin:0 auto;padding:20px 18px 120px}
    @media (min-width:700px){ .wrap{padding:26px 24px 140px} }
    @media (min-width:1200px){ .wrap{padding:32px 24px 140px} }

    .card{background:var(--paper);border:1px solid var(--line);border-radius:var(--r-lg);
          box-shadow:var(--sh-sm);margin-bottom:16px;overflow:hidden}
    .card-pad{padding:18px}
    @media (min-width:700px){ .card-pad{padding:22px 24px} }

    .card-head{padding:16px 18px;border-bottom:1px solid var(--line-soft);
               display:flex;gap:12px;align-items:center;justify-content:space-between}
    @media (min-width:700px){ .card-head{padding:17px 24px} }

    h2{font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;
       color:var(--muted);margin:0 0 10px}
    h3{font-size:19px;font-weight:700;letter-spacing:-.01em;margin:0 0 6px;color:var(--ink)}
    .h-sm{font-size:15px;font-weight:700;margin:0;color:var(--ink)}
    p{margin:0 0 12px}
    p:last-child{margin-bottom:0}
    .lead{font-size:15px;color:var(--body);margin:0 0 16px}
    .muted{color:var(--muted);font-size:14px}
    .tiny{font-size:13px;color:var(--muted)}

    /* ==============================================================
       Banners
       ============================================================== */
    .note{border-radius:var(--r);padding:14px 16px;margin-bottom:16px;font-size:14.5px;
          line-height:1.55;border:1px solid transparent}
    .note b{display:block;margin-bottom:3px;font-weight:700}
    .note.ok  {background:var(--green-wash);border-color:var(--green-line);color:#005C2E}
    .note.bad {background:var(--red-wash);  border-color:var(--red-line);  color:#8E2622}
    .note.warn{background:var(--gold-wash); border-color:var(--gold-line); color:#7A5B00}
    .note.info{background:var(--blue-wash); border-color:var(--blue-line); color:var(--blue-deep)}

    /* ==============================================================
       Buttons — 44px minimum, every one of them
       ============================================================== */
    .btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;
         min-height:44px;padding:0 20px;border-radius:var(--r-sm);
         font-family:var(--f);font-size:15px;font-weight:600;line-height:1;
         text-decoration:none;cursor:pointer;border:1.5px solid var(--line);
         background:var(--paper);color:var(--ink);transition:.15s ease}
    .btn:hover{border-color:var(--blue);color:var(--blue-dark)}
    .btn:focus-visible{outline:3px solid var(--blue);outline-offset:2px}
    .btn:active{transform:translateY(1px)}
    .btn.solid{background:var(--blue);border-color:var(--blue);color:#fff;
               box-shadow:0 2px 8px rgb(52 168 219 / 35%)}
    .btn.solid:hover{background:var(--blue-dark);border-color:var(--blue-dark);color:#fff}
    .btn.go{background:var(--green);border-color:var(--green);color:#fff;
            box-shadow:0 2px 8px rgb(0 166 81 / 32%)}
    .btn.go:hover{background:#008F45;border-color:#008F45;color:#fff}
    .btn.sm{min-height:38px;padding:0 14px;font-size:14px}
    .btn.wide{width:100%}
    .btn[disabled],.btn.is-off{opacity:.45;cursor:not-allowed;transform:none}

    /* ==============================================================
       Form controls
       ============================================================== */
    label.fld{display:block;font-size:13.5px;font-weight:600;color:var(--body);
              margin-bottom:6px}
    input[type=text],input[type=email],input[type=number],input[type=date],
    textarea,select{
      width:100%;min-height:46px;padding:11px 14px;font-family:var(--f);font-size:15.5px;
      color:var(--ink);background:var(--paper);
      border:1.5px solid var(--line);border-radius:var(--r-sm);transition:.15s ease}
    textarea{min-height:96px;resize:vertical;line-height:1.55}
    input:focus,textarea:focus,select:focus{outline:none;border-color:var(--blue);
      box-shadow:0 0 0 3px rgb(52 168 219 / 18%)}
    input::placeholder,textarea::placeholder{color:#A6B2BA}
    .err{color:#8E2622;font-size:13.5px;font-weight:600;margin-top:6px}

    /* ==============================================================
       Chips
       ============================================================== */
    .chip{display:inline-flex;align-items:center;gap:5px;padding:4px 11px;
          border-radius:var(--r-pill);font-size:12px;font-weight:700;
          letter-spacing:.02em;white-space:nowrap}
    .chip.good {background:var(--green-wash);color:#006B35;border:1px solid var(--green-line)}
    .chip.bad  {background:var(--red-wash);  color:#8E2622;border:1px solid var(--red-line)}
    .chip.warn {background:var(--gold-wash); color:#7A5B00;border:1px solid var(--gold-line)}
    .chip.info {background:var(--blue-wash); color:var(--blue-deep);border:1px solid var(--blue-line)}
    .chip.flat {background:var(--canvas);    color:var(--muted);border:1px solid var(--line)}

    /* ==============================================================
       Progress
       ============================================================== */
    .bar{height:8px;border-radius:var(--r-pill);background:var(--line-soft);overflow:hidden}
    .bar > i{display:block;height:100%;border-radius:var(--r-pill);
             background:linear-gradient(90deg,var(--blue),var(--green));
             width:0;transition:width .35s cubic-bezier(.4,0,.2,1)}

    /* ==============================================================
       Footer
       ============================================================== */
    .foot{max-width:1100px;margin:0 auto;padding:0 18px 48px;
          font-size:13px;color:var(--muted);line-height:1.65}
    .foot strong{color:var(--body)}
    @media (min-width:700px){ .foot{padding:0 24px 56px} }

    .sr{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;
        clip:rect(0,0,0,0);white-space:nowrap;border:0}
  </style>
  @stack('styles')
</head>
<body>

<header class="mast">
  <div class="mast-in">
    <div class="crest">
      <img src="{{ asset('images/cok-logo.png') }}"
           alt="Coat of arms of the City of Kigali">
    </div>
    <div class="mast-txt">
      <h1>Umujyi wa Kigali &mdash; City of Kigali</h1>
      <p>Inspection Unit &middot; Premises response</p>
    </div>
  </div>
</header>

@isset($invitation)
  @php
    $stripTone = match (true) {
        $invitation->isSubmitted()     => 'is-done',
        ! $invitation->mayAcceptWork() => 'is-closed',
        $invitation->isUrgent()        => 'is-urgent',
        default                        => '',
    };
  @endphp
  <div class="strip {{ $stripTone }}">
    <div class="strip-in">
      <span>{{ $invitation->remainingLabel() }}</span>
      <span class="chip {{ $invitation->isSubmitted() ? 'good'
                           : ($invitation->mayAcceptWork() ? 'info' : 'bad') }}">
        {{ $invitation->isSubmitted() ? 'Submitted' : ($invitation->mayAcceptWork() ? 'Open' : 'Closed') }}
      </span>
    </div>
  </div>
@endisset

@yield('sticky')

<main class="wrap">
  @if(session('status'))
    <div class="note ok">{{ session('status') }}</div>
  @endif

  @if($errors->any() && ! $errors->has('code'))
    <div class="note bad">
      <b>Please check the following</b>
      <ul style="margin:6px 0 0;padding-left:20px">
        @foreach($errors->all() as $message)
          <li>{{ $message }}</li>
        @endforeach
      </ul>
    </div>
  @endif

  @yield('content')
</main>

<footer class="foot">
  <strong>City of Kigali, Inspection Unit.</strong>
  This page was opened from an invitation sent to the email address registered for this
  premises. It concerns one inspection of one premises and gives access to nothing else.
  Nobody from the City will ever telephone you to ask for your verification code.
</footer>

@stack('scripts')
</body>
</html>
