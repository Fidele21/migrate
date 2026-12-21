{{--
  The premises owner's portal.

  Stands alone: no layouts/app, no navigation, no sign-in. The reader is a
  business owner, a property manager or their representative, who has
  never seen this platform and has no account on it. Everything
  layouts/app provides - a sidebar of inspection screens, a My Box badge,
  an officer's name in the corner - would be noise at best and an invitation
  to go looking at worst.

  The styles are carried rather than referenced, for the same reason
  report/verify.blade.php carries its own: this page opens from an email,
  frequently on a phone with a poor connection, and a stylesheet that does
  not arrive would leave somebody trying to read inspection findings down
  an unstyled column.

  THE REMAINING PERIOD IS ON EVERY SCREEN, in the header, always. It is
  the one thing the owner has to know at every moment, and a deadline
  stated on only the first page is a deadline somebody misses.
--}}
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">

  {{-- Nothing about this page should reach a search engine, and nothing
       about it should be carried in a referrer to anywhere else: the URL
       itself is the credential, and a referrer header is how a credential
       in a URL leaks to every site the page ever links to. --}}
  <meta name="robots" content="noindex, nofollow, noarchive">
  <meta name="referrer" content="no-referrer">

  <title>@yield('title', 'Respond to an inspection') &mdash; City of Kigali</title>

  <style>
    :root{
      --ink:#141916; --muted:#5b645f; --line:#d7ddd9; --canvas:#eef0ee;
      --blue:#0033A0; --blue-dark:#00246f; --green:#00843D; --red:#C8102E;
      --amber:#B8860B; --white:#fff;
    }
    *{box-sizing:border-box}
    body{margin:0;background:var(--canvas);color:var(--ink);
         font:15px/1.6 'Segoe UI',Roboto,Helvetica,Arial,sans-serif}

    header.band{background:var(--blue);color:#fff;padding:22px 20px}
    header.band .inner{max-width:900px;margin:0 auto}
    header.band h1{margin:0;font-size:18px;letter-spacing:.01em}
    header.band p{margin:5px 0 0;font-size:13.5px;opacity:.86}

    /* The countdown strip. Amber inside three days, red once the period
       has closed - a state the owner can still reach, because the portal
       stays readable through the grace period. */
    .period{background:#E8EDF6;border-bottom:1px solid #c9d4e8;color:var(--blue-dark);
            font-size:14px;font-weight:600;padding:11px 20px}
    .period.urgent{background:#FFF8E6;border-bottom-color:#EBDCA8;color:#6B5200}
    .period.closed{background:#FDECEE;border-bottom-color:#F5C2C9;color:#8A0A1E}
    .period .inner{max-width:900px;margin:0 auto;display:flex;gap:12px;
                   align-items:center;flex-wrap:wrap;justify-content:space-between}

    .wrap{max-width:900px;margin:0 auto;padding:26px 20px 70px}

    .card{background:#fff;border:1px solid var(--line);border-radius:10px;
          padding:22px;margin-bottom:20px}
    .card h2{font-size:15px;margin:0 0 6px;letter-spacing:.02em;
             text-transform:uppercase;color:var(--muted)}
    .card .lead{font-size:14px;color:var(--muted);margin:0 0 18px}

    h3{font-size:16px;margin:0 0 10px}
    p{margin:0 0 12px}
    .muted{color:var(--muted);font-size:13.5px}

    .note{padding:14px 16px;border-radius:8px;font-size:14px;line-height:1.6;
          margin-bottom:18px;border:1px solid transparent}
    .note.ok{background:#E9F5EE;border-color:#BFE0CC;color:#00552B}
    .note.bad{background:#FDECEE;border-color:#F5C2C9;color:#8A0A1E}
    .note.warn{background:#FFF8E6;border-color:#EBDCA8;color:#6B5200}
    .note.info{background:#E8EDF6;border-color:#c9d4e8;color:var(--blue-dark)}
    .note b{display:block;margin-bottom:4px}

    label{display:block;font-size:13px;font-weight:600;color:var(--muted);
          margin-bottom:6px}
    input[type=text],input[type=email],input[type=number],input[type=date],
    textarea,select{
      width:100%;padding:11px 13px;border:1px solid var(--line);border-radius:7px;
      font:inherit;font-size:14.5px;background:#fff;color:var(--ink)}
    textarea{min-height:92px;resize:vertical}
    input:focus,textarea:focus,select:focus{outline:2px solid var(--blue);
      outline-offset:-1px;border-color:var(--blue)}

    .btn{display:inline-block;padding:11px 20px;border-radius:7px;text-decoration:none;
         font-size:14px;font-weight:600;border:1px solid var(--blue);color:var(--blue);
         background:#fff;cursor:pointer;font-family:inherit}
    .btn.solid{background:var(--blue);color:#fff}
    .btn.solid:hover{background:var(--blue-dark)}
    .btn.quiet{border-color:var(--line);color:var(--muted)}
    .btn.danger{border-color:var(--red);color:var(--red)}
    .btn.sm{padding:7px 13px;font-size:13px}
    .btn[disabled]{opacity:.5;cursor:not-allowed}

    .err{color:#8A0A1E;font-size:13.5px;margin-top:6px}

    /* Yes / No / N-A, as the inspector's own follow-up form shows them.
       The radio itself is hidden and the label is the button, so the
       control stays a real radio for a keyboard and for a screen reader
       while looking like the three-way switch an inspector uses. */
    .sbtn{display:inline-flex;align-items:center;justify-content:center;min-width:58px;
          padding:7px 13px;border:1px solid var(--line);border-radius:7px;cursor:pointer;
          font-size:13.5px;font-weight:600;color:var(--muted);background:#fff;
          user-select:none}
    .sbtn input{position:absolute;opacity:0;width:0;height:0}
    .sbtn:hover{border-color:var(--blue);color:var(--blue)}
    .sbtn:focus-within{outline:2px solid var(--blue);outline-offset:1px}
    .sbtn.on.s-yes{background:#E9F5EE;border-color:#2E7D32;color:#00552B}
    .sbtn.on.s-no{background:#FDECEE;border-color:#C8102E;color:#8A0A1E}
    .sbtn.on.s-na{background:var(--canvas);border-color:var(--muted);color:var(--ink)}

    .pill{display:inline-block;padding:3px 10px;border-radius:999px;font-size:11.5px;
          font-weight:700;letter-spacing:.04em;text-transform:uppercase}
    .pill.good{background:#E9F5EE;color:#00552B}
    .pill.fair{background:#FFF8E6;color:#6B5200}
    .pill.weak{background:#FDECEE;color:#8A0A1E}
    .pill.muted{background:var(--canvas);color:var(--muted)}

    footer.foot{max-width:900px;margin:0 auto;padding:0 20px 50px;
                font-size:12.5px;color:var(--muted);line-height:1.7}

    @media (max-width:560px){
      .wrap{padding:18px 14px 50px}
      .card{padding:16px;border-radius:8px}
    }
  </style>
  @stack('styles')
</head>
<body>

<header class="band">
  <div class="inner">
    <h1>City of Kigali &mdash; Inspection Unit</h1>
    <p>Premises owner response to an official inspection</p>
  </div>
</header>

@isset($invitation)
  @php
    $tone = match (true) {
        $invitation->isSubmitted()    => '',
        ! $invitation->mayAcceptWork() => 'closed',
        $invitation->isUrgent()        => 'urgent',
        default                        => '',
    };
  @endphp
  <div class="period {{ $tone }}">
    <div class="inner">
      <span>{{ $invitation->remainingLabel() }}</span>
      <span class="pill {{ $invitation->isSubmitted() ? 'good' : ($invitation->mayAcceptWork() ? 'fair' : 'weak') }}">
        {{ $invitation->isSubmitted() ? 'Submitted' : ($invitation->mayAcceptWork() ? 'Open' : 'Closed') }}
      </span>
    </div>
  </div>
@endisset

<div class="wrap">

  @if(session('status'))
    <div class="note ok">{{ session('status') }}</div>
  @endif

  @if($errors->any() && ! $errors->has('code'))
    <div class="note bad">
      <b>Something needs your attention</b>
      <ul style="margin:6px 0 0;padding-left:20px;">
        @foreach($errors->all() as $message)
          <li>{{ $message }}</li>
        @endforeach
      </ul>
    </div>
  @endif

  @yield('content')
</div>

<footer class="foot">
  City of Kigali, Inspection Unit. This page was opened from an invitation sent to the
  email address registered for this premises. It concerns one inspection of one premises
  and gives access to nothing else.
  <br>
  Nobody from the City will ever telephone you to ask for the verification code sent to
  your email.
</footer>

@stack('scripts')
</body>
</html>
