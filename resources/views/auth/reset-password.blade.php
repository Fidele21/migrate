<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Choose a new password &mdash; Inspection Data Management System</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' fill='%2334A8DB'/><text x='50' y='68' font-size='40' font-family='sans-serif' font-weight='800' fill='%23FFFFFF' text-anchor='middle'>CoK</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  :root{
    --primary:#34A8DB; --primary-dark:#2980B9; --primary-hover:#248FC2;
    --secondary:#FFEB3B; --success:#4CAF50; --warning:#F39C12; --danger:#E74C3C;
    --tertiary:#5b645f; --ink:#141916; --body-text:#3a423e; --canvas:#eef0ee;
    --white:#FFFFFF; --border:#d7ddd9; --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif; --shadow:0.5084rem 1.1419rem 2.5rem 0 rgb(0 0 0 / 8%);
  }
  *{box-sizing:border-box;margin:0;padding:0}
  body{font-family:var(--f-body);font-size:14px;line-height:1.55;color:var(--body-text);
       background:var(--canvas);min-height:100vh;display:flex;flex-direction:column;
       -webkit-font-smoothing:antialiased}
  h1,h2,h3{font-family:var(--f-head);color:var(--ink)}
  .wrap{flex:1;display:grid;grid-template-columns:1fr 1fr;min-height:100vh}
  @media(max-width:900px){.wrap{grid-template-columns:1fr}}
  .side{background:var(--primary);color:#fff;padding:56px 60px;display:flex;
        flex-direction:column;justify-content:space-between;position:relative;overflow:hidden}
  @media(max-width:900px){.side{padding:34px 26px;min-height:auto}}
  .side::after{content:'';position:absolute;right:-140px;bottom:-140px;width:420px;height:420px;
               background:rgba(255,255,255,.06);transform:rotate(45deg)}
  .brand{display:flex;align-items:center;gap:16px;position:relative;z-index:2}
  .mark{width:56px;height:56px;background:var(--white);display:flex;align-items:center;
        justify-content:center;font-family:var(--f-head);font-weight:800;font-size:17px;
        color:var(--primary);flex-shrink:0}
  .mark-img{width:60px;height:60px;object-fit:contain;flex-shrink:0;display:block;
            background:var(--white);padding:4px;border-radius:2px}
  .brand .rep{font-family:var(--f-head);font-size:10px;font-weight:600;letter-spacing:2.4px;
              text-transform:uppercase;opacity:.85}
  .brand .city{font-family:var(--f-head);font-size:21px;font-weight:800;line-height:1.2}
  .side-mid{position:relative;z-index:2;padding:52px 0}
  .side-mid h1{font-family:var(--f-head);font-size:34px;font-weight:700;color:#fff;
               line-height:1.25;letter-spacing:-.5px;margin-bottom:14px}
  .side-mid p{font-size:15px;opacity:.94;max-width:400px;line-height:1.75}
  .side-foot{position:relative;z-index:2;font-family:var(--f-head);font-size:11px;
             letter-spacing:.8px;opacity:.8}
  .panel{display:flex;align-items:center;justify-content:center;padding:56px 40px}
  @media(max-width:900px){.panel{padding:40px 24px}}
  .form-box{width:100%;max-width:400px}
  .form-box h2{font-family:var(--f-head);font-size:27px;font-weight:700;margin-bottom:6px}
  .form-box .lead{font-size:14.5px;margin-bottom:34px}
  label{display:block;font-family:var(--f-head);font-size:12px;font-weight:600;
        letter-spacing:.5px;text-transform:uppercase;color:var(--body-text);margin-bottom:8px}
  input[type=email],input[type=password]{
    width:100%;font-family:var(--f-body);font-size:15px;padding:13px 15px;
    border:1px solid var(--border);background:var(--white);color:var(--ink);
    transition:border-color .2s,box-shadow .2s}
  input[readonly]{background:var(--canvas);color:var(--body-text)}
  input:focus{outline:none;border-color:var(--primary);box-shadow:0 0 0 3px rgba(52,168,219,.14)}
  .field{margin-bottom:22px}
  .pw-wrap{position:relative}
  .pw-toggle{position:absolute;right:0;top:0;bottom:0;padding:0 15px;border:0;background:none;
             cursor:pointer;font-family:var(--f-head);font-size:11px;font-weight:600;
             letter-spacing:.6px;text-transform:uppercase;color:var(--tertiary)}
  .pw-toggle:hover{color:var(--primary)}
  .hint{font-size:12px;color:var(--tertiary);margin-top:6px}
  .btn{width:100%;font-family:var(--f-head);font-size:13px;font-weight:600;letter-spacing:1px;
       text-transform:uppercase;text-align:center;padding:15px 24px;border:0;cursor:pointer;
       background:var(--primary);color:#fff;transition:background .25s}
  .btn:hover{background:var(--primary-hover)}
  .btn:active{transform:translateY(1px)}
  .btn[disabled]{background:var(--tertiary);cursor:not-allowed}
  .alert{padding:15px 18px;margin-bottom:24px;font-size:14px;line-height:1.6;
         border-left:4px solid var(--danger);background:#FDECEA;color:#8B2A20}
  .alert strong{display:block;font-family:var(--f-head);font-size:12px;font-weight:600;
                letter-spacing:.8px;text-transform:uppercase;color:var(--danger);margin-bottom:4px}
  .help{margin-top:30px;padding-top:22px;border-top:1px solid var(--border);
        font-size:13px;line-height:1.7;color:var(--body-text)}
  .help a{color:var(--primary);font-weight:600;text-decoration:none}
  .help a:hover{text-decoration:underline}
  footer{padding:20px 40px;text-align:center;font-family:var(--f-head);font-size:11px;
         letter-spacing:.6px;color:var(--tertiary);background:var(--white);
         border-top:1px solid var(--border)}
  @media(max-width:900px){footer{padding:16px 20px}}
</style>
</head>
<body>

<div class="wrap">

  <aside class="side">
    <div class="brand">
      @if($cokLogo = \App\Services\Branding::url())
        <img src="{{ $cokLogo }}" alt="City of Kigali" class="mark-img">
      @else
        <div class="mark">CoK</div>
      @endif
      <div>
        <div class="rep">Republic of Rwanda</div>
        <div class="city">Kigali City</div>
      </div>
    </div>

    <div class="side-mid">
      <h1>Choose a new password</h1>
      <p>Pick something you have not used on this account before. Once
         it is set, every other device signed in to this account is
         signed out.</p>
    </div>

    <div class="side-foot">CoK Inspection Unit &middot; {{ date('Y') }}</div>
  </aside>

  <main class="panel">
    <div class="form-box">

      <h2>New password</h2>
      <p class="lead">For {{ $email }}</p>

      @if($errors->any())
        <div class="alert">
          <strong>Could not reset your password</strong>
          {{ $errors->first() }}
        </div>
      @endif

      <form method="post" action="{{ route('password.store') }}" id="reset-form" novalidate>
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <div class="field">
          <label for="email">Email address</label>
          <input type="email" name="email" id="email" required readonly
                 autocomplete="username" value="{{ old('email', $email) }}">
        </div>

        <div class="field">
          <label for="password">New password</label>
          <div class="pw-wrap">
            <input type="password" name="password" id="password" required minlength="8"
                   autocomplete="new-password">
            <button type="button" class="pw-toggle" id="pw-toggle" aria-label="Show password">Show</button>
          </div>
          <div class="hint">At least 8 characters.</div>
        </div>

        <div class="field">
          <label for="password_confirmation">Confirm new password</label>
          <input type="password" name="password_confirmation" id="password_confirmation" required minlength="8"
                 autocomplete="new-password">
        </div>

        <button type="submit" class="btn" id="submit">Reset password</button>
      </form>

      <div class="help">
        <a href="{{ route('login') }}">&larr; Back to sign in</a>
      </div>

    </div>
  </main>

</div>

<footer>
  Kigali City &mdash; Inspection Data Management System &middot; Authorised users only
</footer>

<script>
(function () {
  var pw = document.getElementById('password');
  var tg = document.getElementById('pw-toggle');

  tg.addEventListener('click', function () {
    var showing = pw.type === 'text';
    pw.type = showing ? 'password' : 'text';
    tg.textContent = showing ? 'Show' : 'Hide';
    tg.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
    pw.focus();
  });

  document.getElementById('reset-form').addEventListener('submit', function () {
    var b = document.getElementById('submit');
    b.disabled = true;
    b.textContent = 'Resetting…';
  });
})();
</script>

</body>
</html>
