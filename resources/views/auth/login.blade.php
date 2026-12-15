<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in &mdash; Inspection Data Management System</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' fill='%2334A8DB'/><text x='50' y='68' font-size='40' font-family='sans-serif' font-weight='800' fill='%23FFFFFF' text-anchor='middle'>CoK</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  /* ==========================================================
     City of Kigali design system
     Sky blue primary, yellow and green accents.
     Inter throughout. Square corners.
     ========================================================== */
  :root{
    --primary:#34A8DB;
    --primary-dark:#2980B9;
    --primary-hover:#248FC2;
    --secondary:#FFEB3B;
    --success:#4CAF50;
    --warning:#F39C12;
    --danger:#E74C3C;
    --tertiary:#5b645f;
    --ink:#141916;
    --body-text:#3a423e;
    --canvas:#eef0ee;
    --white:#FFFFFF;
    --border:#d7ddd9;
    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --shadow:0.5084rem 1.1419rem 2.5rem 0 rgb(0 0 0 / 8%);
  }

  *{box-sizing:border-box;margin:0;padding:0}

  body{font-family:var(--f-body);font-size:14px;line-height:1.55;color:var(--body-text);
       background:var(--canvas);min-height:100vh;display:flex;flex-direction:column;
       -webkit-font-smoothing:antialiased}

  h1,h2,h3{font-family:var(--f-head);color:var(--ink)}

  /* ---------- Layout ---------- */
  .wrap{flex:1;display:grid;grid-template-columns:1fr 1fr;min-height:100vh}
  @media(max-width:900px){.wrap{grid-template-columns:1fr}}

  /* ---------- Left: identity ---------- */
  .side{background:var(--primary);color:#fff;padding:56px 60px;display:flex;
        flex-direction:column;justify-content:space-between;position:relative;overflow:hidden}
  @media(max-width:900px){.side{padding:34px 26px;min-height:auto}}

  .side::after{content:'';position:absolute;right:-140px;bottom:-140px;width:420px;height:420px;
               background:rgba(255,255,255,.06);transform:rotate(45deg)}

  .brand{display:flex;align-items:center;gap:16px;position:relative;z-index:2}
  .mark{width:56px;height:56px;background:var(--white);display:flex;align-items:center;
        justify-content:center;font-family:var(--f-head);font-weight:800;font-size:17px;
        color:var(--primary);flex-shrink:0}
  /* On white, so the mark reads on the dark identity panel as it does on the
     City's own stationery. */
  .mark-img{width:60px;height:60px;object-fit:contain;flex-shrink:0;display:block;
            background:var(--white);padding:4px;border-radius:2px}
  .brand .rep{font-family:var(--f-head);font-size:10px;font-weight:600;letter-spacing:2.4px;
              text-transform:uppercase;opacity:.85}
  .brand .city{font-family:var(--f-head);font-size:21px;font-weight:800;line-height:1.2}

  .side-mid{position:relative;z-index:2;padding:52px 0}
  .side-mid h1{font-family:var(--f-head);font-size:34px;font-weight:700;color:#fff;
               line-height:1.25;letter-spacing:-.5px;margin-bottom:14px}
  .side-mid p{font-size:15px;opacity:.94;max-width:400px;line-height:1.75}

  .points{list-style:none;margin-top:32px}
  .points li{display:flex;gap:13px;align-items:flex-start;margin-bottom:15px;
             font-size:14px;opacity:.95;max-width:400px}
  .points i{width:7px;height:7px;background:var(--secondary);flex-shrink:0;margin-top:8px}

  .side-foot{position:relative;z-index:2;font-family:var(--f-head);font-size:11px;
             letter-spacing:.8px;opacity:.8}

  /* ---------- Right: the form ---------- */
  .panel{display:flex;align-items:center;justify-content:center;padding:56px 40px}
  @media(max-width:900px){.panel{padding:40px 24px}}

  .form-box{width:100%;max-width:400px}

  .form-box h2{font-family:var(--f-head);font-size:27px;font-weight:700;margin-bottom:6px}
  .form-box .lead{font-size:14.5px;margin-bottom:34px}

  label{display:block;font-family:var(--f-head);font-size:12px;font-weight:600;
        letter-spacing:.5px;text-transform:uppercase;color:var(--body-text);margin-bottom:8px}

  input[type=email],input[type=password],input[type=text]{
    width:100%;font-family:var(--f-body);font-size:15px;padding:13px 15px;
    border:1px solid var(--border);background:var(--white);color:var(--ink);
    transition:border-color .2s,box-shadow .2s}
  input:focus{outline:none;border-color:var(--primary);
              box-shadow:0 0 0 3px rgba(52,168,219,.14)}

  .field{margin-bottom:22px}

  .pw-wrap{position:relative}
  .pw-toggle{position:absolute;right:0;top:0;bottom:0;padding:0 15px;border:0;background:none;
             cursor:pointer;font-family:var(--f-head);font-size:11px;font-weight:600;
             letter-spacing:.6px;text-transform:uppercase;color:var(--tertiary)}
  .pw-toggle:hover{color:var(--primary)}

  .forgot-link{font-family:var(--f-head);font-size:11.5px;font-weight:600;letter-spacing:.3px;
               color:var(--primary);text-decoration:none}
  .forgot-link:hover{text-decoration:underline}

  .remember{display:flex;align-items:center;gap:10px;margin-bottom:28px;cursor:pointer}
  .remember input{width:17px;height:17px;accent-color:var(--primary);cursor:pointer}
  .remember span{font-size:14px;color:var(--body-text);text-transform:none;
                 font-family:var(--f-body);letter-spacing:0}

  .btn{width:100%;font-family:var(--f-head);font-size:13px;font-weight:600;letter-spacing:1px;
       text-transform:uppercase;text-align:center;padding:15px 24px;border:0;cursor:pointer;
       background:var(--primary);color:#fff;transition:background .25s}
  .btn:hover{background:var(--primary-hover)}
  .btn:active{transform:translateY(1px)}
  .btn[disabled]{background:var(--tertiary);cursor:not-allowed}

  /* ---------- Messages ---------- */
  .alert{padding:15px 18px;margin-bottom:24px;font-size:14px;line-height:1.6;
         border-left:4px solid var(--danger);background:#FDECEA;color:#8B2A20}
  .alert strong{display:block;font-family:var(--f-head);font-size:12px;font-weight:600;
                letter-spacing:.8px;text-transform:uppercase;color:var(--danger);margin-bottom:4px}
  .alert.ok{border-left-color:var(--success);background:#E8F5E9;color:#1F5C23}
  .alert.ok strong{color:#2E7D32}

  .wa-help{margin-top:10px;padding-top:10px;border-top:1px solid rgba(139,42,32,.15);
           font-size:13px;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
  .wa-link{display:inline-flex;align-items:center;gap:6px;color:#fff;background:#25D366;
           font-weight:600;text-decoration:none;padding:5px 12px;border-radius:999px;
           font-size:12.5px;transition:background .2s}
  .wa-link:hover{background:#1EBE59}

  .help{margin-top:30px;padding-top:22px;border-top:1px solid var(--border);
        font-size:13px;line-height:1.7;color:var(--body-text)}
  .help strong{font-family:var(--f-head);font-size:11.5px;font-weight:600;letter-spacing:.7px;
               text-transform:uppercase;color:var(--tertiary);display:block;margin-bottom:5px}

  footer{padding:20px 40px;text-align:center;font-family:var(--f-head);font-size:11px;
         letter-spacing:.6px;color:var(--tertiary);background:var(--white);
         border-top:1px solid var(--border)}
  @media(max-width:900px){footer{padding:16px 20px}}
</style>
</head>
<body>

<div class="wrap">

  {{-- ---------- Identity ---------- --}}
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
      <h1>Inspection Data Management System</h1>
      <p>The Inspection Team records site visits, issues enforcement
         correspondence and keeps the City's inspection record in one place.</p>

      <ul class="points">
        <li><i></i><span>Inspections recorded on site, with photographs and coordinates</span></li>
        <li><i></i><span>Reports and letters generated from the findings themselves</span></li>
        <li><i></i><span>Every document signed, referenced and archived</span></li>
      </ul>
    </div>

    <div class="side-foot">CoK Inspection Unit &middot; {{ date('Y') }}</div>
  </aside>

  {{-- ---------- Form ---------- --}}
  <main class="panel">
    <div class="form-box">

      <h2>Sign in</h2>
      <p class="lead">Use the account issued to you by the administrator.</p>

      @if(session('status'))
        <div class="alert ok">
          <strong>Notice</strong>
          {{ session('status') }}
        </div>
      @endif

      @if($errors->any())
        <div class="alert">
          <strong>Could not sign in</strong>
          {{ $errors->first() }}
          {{-- Only once it looks like someone is genuinely stuck, not
               on the first ordinary typo - see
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
          <input type="email" name="email" id="email" required autofocus
                 autocomplete="username" value="{{ old('email') }}"
                 placeholder="name@kigalicity.gov.rw">
        </div>

        <div class="field">
          <div style="display:flex;justify-content:space-between;align-items:baseline">
            <label for="password" style="margin-bottom:8px">Password</label>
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

  document.getElementById('login-form').addEventListener('submit', function () {
    var b = document.getElementById('submit');
    b.disabled = true;
    b.textContent = 'Signing in…';
  });
})();
</script>

</body>
</html>
