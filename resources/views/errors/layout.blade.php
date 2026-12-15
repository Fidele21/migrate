{{--
  What an officer sees when something goes wrong.

  Laravel's own page says "Server Error" on a white background, or - with
  debug left on - prints the stack trace, the environment and the database
  credentials to whoever is looking. Neither is acceptable on a government
  platform: the first tells an inspector nothing they can act on, and the
  second tells a stranger a great deal they should not have.

  So each page says three things: what happened, in plain words; what the
  person can do about it; and, where it would help somebody fix it, a
  reference they can quote. Nothing about the inside of the application.

  Expects: $code, $title, $fallback. Optionally $advice.
--}}
@php
  /* A message written by an abort() beats a generic one: "The Director signs
     last. Still to sign: NDAYISENGA Jean Bosco" tells an officer what to do,
     where "Forbidden" tells them nothing.

     But only such a message. Anything carrying a class name, a SQL state or
     PHP's own wording is the inside of the application talking, and belongs
     in the log rather than on an officer's screen - or a stranger's. */
  $given = trim((string) ($exception?->getMessage() ?? ''));

  $ours = $given !== ''
      && mb_strlen($given) < 300
      && ! str_contains($given, '\\')
      && ! str_contains($given, '::')
      && ! preg_match('/SQLSTATE|Call to |Undefined |not found|Trying to|syntax error/i', $given);

  $message = $ours ? $given : $fallback;
@endphp
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ $title }} — City of Kigali</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
  <style>
    /* The platform's own ink, ground and hairline. This page stands
       outside layouts/app - an error is served when the application
       itself may be what failed - so it carries its own copy of them
       rather than a var() reaching for a file that is not there. The
       values are the layout's. */
    :root {
      --ink:#141916; --muted:#5b645f; --line:#d7ddd9; --canvas:#eef0ee;
      --blue:#00539F; --cyan:#34A8DB; --white:#FFFFFF;
    }
    * { box-sizing: border-box; }
    body {
      margin:0; min-height:100vh; background:var(--canvas); color:var(--ink);
      font-family:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
      display:flex; align-items:center; justify-content:center; padding:24px;
    }
    .card {
      background:var(--white); max-width:560px; width:100%;
      border:1px solid var(--line); border-radius:8px; overflow:hidden;
      box-shadow:0 1px 3px rgba(20,24,31,.06);
    }
    .head { background:var(--blue); padding:20px 28px; display:flex; align-items:center; gap:14px; }
    .head img { width:40px; height:40px; object-fit:contain; background:var(--white);
                padding:3px; border-radius:3px; flex-shrink:0; }
    .head .name { color:var(--white); font-size:16px; font-weight:700; line-height:1.25; }
    .head .unit { color:#CFE0F2; font-size:12px; }
    .body { padding:30px 28px; }
    .code { font-size:12px; font-weight:700; letter-spacing:.14em; text-transform:uppercase;
            color:var(--cyan); margin-bottom:10px; }
    h1 { font-size:21px; line-height:1.3; margin:0 0 12px; }
    p { font-size:14.5px; line-height:1.6; color:#41485A; margin:0 0 14px; }
    p:last-of-type { margin-bottom:0; }
    .ref { margin-top:20px; padding:12px 14px; background:var(--canvas);
           border:1px solid var(--line); border-radius:6px;
           font-family:Consolas,monospace; font-size:12px; color:var(--muted);
           word-break:break-all; }
    .acts { margin-top:24px; display:flex; gap:10px; flex-wrap:wrap; }
    .btn { display:inline-block; padding:10px 20px; border-radius:6px; font-size:14px;
           font-weight:600; text-decoration:none; border:1px solid var(--blue); }
    .btn-solid { background:var(--blue); color:var(--white); }
    .btn-ghost { background:var(--white); color:var(--blue); }
    .foot { padding:14px 28px; background:var(--canvas); border-top:1px solid var(--line);
            font-size:12px; color:var(--muted); }
  </style>
</head>
<body>
  <div class="card">
    <div class="head">
      @if($logo = \App\Services\Branding::url())
        <img src="{{ $logo }}" alt="City of Kigali">
      @endif
      <div>
        <div class="name">City of Kigali</div>
        <div class="unit">Inspection Data Management System</div>
      </div>
    </div>

    <div class="body">
      <div class="code">{{ $code }}</div>
      <h1>{{ $title }}</h1>

      <p>{{ $message }}</p>

      @isset($advice)
        <p>{{ $advice }}</p>
      @endisset

      @isset($reference)
        <div class="ref">
          Quote this if you report it: <strong>{{ $reference }}</strong>
        </div>
      @endisset

      <div class="acts">
        <a href="{{ url('/') }}" class="btn btn-solid">Go to the dashboard</a>
        <a href="javascript:history.back()" class="btn btn-ghost">Back</a>
      </div>
    </div>

    <div class="foot">
      City of Kigali &mdash; Inspection Unit. If this keeps happening, tell whoever
      maintains the platform what you were doing when it did.
    </div>
  </div>
</body>
</html>
