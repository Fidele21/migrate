<!DOCTYPE html>
{{--
  The shell for the two screens an officer meets after signing in but
  before the platform will let them past: enrolling an authenticator
  app, and the recovery codes that come with it.

  Not the sign-in challenge. That is asked as a dialog over the sign-in
  page itself - see auth/partials/two-factor-dialog.blade.php - because
  it belongs to the sign-in the officer is in the middle of. These two
  do not: they come after it.

  Deliberately NOT layouts/app, and deliberately not a login screen
  either.

  Not layouts/app, because there is nothing to navigate to. An officer
  who must enrol is redirected back here from every screen in the
  platform - see App\Http\Middleware\RequireTwoFactor - so a sidebar
  listing forty links that all bounce back is not navigation, it is a
  wall of dead ends.

  Not a login screen either, which is what these pages were first built
  as - a green gradient and a floating card, like auth/change-password.
  An officer reaching the enrolment has already signed in; a page that
  looks like the sign-in page again reads as having been thrown back
  out.

  So: the platform's own topbar, the platform's own canvas, the
  platform's own panel, written against the same tokens layouts/app
  defines - the same Inter, the same green header, the same type scale,
  the same dark mode. One road through, and a way out of it.
--}}
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
{{-- Before the stylesheet paints, so a saved dark preference does not
     flash light first. The same script layouts/app opens with, and it
     reads the same key: an officer who set the platform to dark meets
     these pages in dark too. --}}
<script>
(function(){
  try{
    var t=localStorage.getItem('theme');
    if(!t){t=matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';}
    document.documentElement.setAttribute('data-theme',t);
  }catch(e){}
})();
</script>
<title>@yield('title') &mdash; CoK Inspection Data Management System</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' fill='%2334A8DB'/><text x='50' y='68' font-size='40' font-family='sans-serif' font-weight='800' fill='%23FFFFFF' text-anchor='middle'>CoK</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  /* ==========================================================
     The platform's tokens, carried rather than referenced.

     Values copied from layouts/app, which is the definition. These
     pages cannot extend it (see the note at the top of this file), and
     an invented palette here would be a fourth skin of the kind that
     layout's own comments describe spending a release undoing.
     ========================================================== */
  :root{
    --primary:#34A8DB;
    --primary-hover:#248FC2;
    --success:#4CAF50;
    --success-hover:#388E3C;
    --blue:#0F5C8C;
    --red:#C0362C;
    --green:#00843D;
    --amber:#8A6D00;

    --ink:#141916;
    --body-text:#3a423e;
    --canvas:#eef0ee;
    --white:#FFFFFF;
    --border:#d7ddd9;
    --line:#d7ddd9;
    --muted:#5b645f;
    --tertiary:#5b645f;

    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;

    --fs-micro:10.5px;
    --fs-cap:11.5px;
    --fs-base:13.5px;
    --fs-md:15px;
    --fs-lg:17px;

    --pad:18px;
    --gap:14px;

    --shadow-sm:0 2px 8px rgb(0 0 0 / 6%);
    --topbar-h:48px;
    --topbar-bg:#2E7D32;
  }

  :root[data-theme="dark"]{
    --ink:#E8E8E8;
    --body-text:#C7C7C7;
    --canvas:#14181D;
    --white:#1E242B;
    --border:#333B44;
    --line:#333B44;
    --muted:#D9B36C;
    --tertiary:#D9B36C;
    --shadow-sm:0 2px 8px rgb(0 0 0 / 30%);
  }

  *{box-sizing:border-box;margin:0;padding:0}
  body{font-family:var(--f-body);font-size:14px;line-height:1.6;color:var(--body-text);
       background:var(--canvas);font-variant-numeric:tabular-nums;min-height:100vh}

  /* ---- The platform's header, brand and exit only ---- */
  .topbar{background:var(--topbar-bg);height:var(--topbar-h);padding:0 14px;display:flex;
          align-items:center;justify-content:space-between;gap:14px;position:sticky;top:0;z-index:200}
  .brand{display:flex;align-items:center;gap:12px;text-decoration:none}
  .brand>div{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
  .mark{width:26px;height:26px;background:rgb(255 255 255 / 20%);display:flex;
        align-items:center;justify-content:center;font-family:var(--f-head);font-weight:800;
        font-size:10px;color:#fff;flex-shrink:0}
  .mark-img{width:28px;height:28px;object-fit:contain;flex-shrink:0;display:block}
  .brand h1{font-family:var(--f-head);font-size:16px;font-weight:700;color:#fff;line-height:1.2}
  .brand p{font-family:var(--f-head);font-size:11.5px;color:rgb(255 255 255 / 88%);
           text-transform:uppercase;letter-spacing:.6px;font-weight:600}
  @media(max-width:620px){.brand h1{font-size:13.5px}.brand p{display:none}}

  .tb-out{background:transparent;border:1px solid rgb(255 255 255 / 55%);color:#fff;
          padding:6px 12px;cursor:pointer;font-family:var(--f-head);font-size:11px;
          font-weight:600;letter-spacing:1px;text-transform:uppercase;transition:all .2s}
  .tb-out:hover{background:rgb(255 255 255 / 18%)}

  /* ---- The page ---- */
  .wrap{max-width:@yield('width', '860px');margin:0 auto;padding:26px 20px 56px}
  @media(max-width:620px){.wrap{padding:18px 14px 40px}}

  .page-head{margin-bottom:22px}
  .crumb{font-family:var(--f-head);font-size:11px;font-weight:600;letter-spacing:1px;
         text-transform:uppercase;color:var(--muted);margin-bottom:6px}
  .page-head h2{font-family:var(--f-head);font-size:28px;font-weight:700;color:var(--ink);
                line-height:1.2;margin-bottom:6px}
  .page-head p{font-size:var(--fs-md);color:var(--body-text);max-width:660px}
  @media(max-width:620px){.page-head h2{font-size:22px}}

  section{background:var(--white);padding:26px 28px;margin-bottom:22px;box-shadow:var(--shadow-sm)}
  section h3{font-family:var(--f-head);font-size:var(--fs-lg);font-weight:700;
             color:var(--ink);margin-bottom:4px}
  .desc{font-size:var(--fs-base);color:var(--body-text);margin-bottom:20px}
  @media(max-width:620px){section{padding:var(--pad)}}

  .note{background:#E8F4FA;border-left:4px solid var(--primary);padding:18px 22px;
        margin-bottom:22px;font-size:14px;line-height:1.65;color:var(--body-text)}
  .note strong{display:block;font-family:var(--f-head);color:var(--primary);
               margin-bottom:5px;font-weight:600}
  .note.warn{background:#FFF6DF;border-left-color:var(--amber)}
  .note.warn strong{color:var(--amber)}
  :root[data-theme="dark"] .note{background:rgb(52 168 219 / 12%)}
  :root[data-theme="dark"] .note.warn{background:rgb(138 109 0 / 18%)}

  .errors{background:#FDECEA;border-left:4px solid var(--red);padding:14px 18px;
          margin-bottom:20px;font-size:var(--fs-base);color:var(--red)}
  .errors li{list-style:none}
  :root[data-theme="dark"] .errors{background:rgb(192 54 44 / 15%)}

  /* ---- Buttons, exactly as the platform draws them ---- */
  .btn{font-family:var(--f-head);font-size:12px;font-weight:600;letter-spacing:1px;
       text-transform:uppercase;text-align:center;text-decoration:none;display:inline-flex;
       align-items:center;justify-content:center;gap:8px;cursor:pointer;border:0;
       padding:.75rem 1.4rem;transition:all .25s;white-space:nowrap}
  .btn:active{transform:translateY(1px)}
  .btn-success{background:var(--success);color:#fff}
  .btn-success:hover{background:var(--success-hover)}
  .btn-ghost{background:transparent;color:var(--primary);border:1px solid var(--primary)}
  .btn-ghost:hover{background:var(--primary);color:#fff}
  .btn-sm{padding:.5rem .9rem;font-size:11px;letter-spacing:.6px}
  .btn-block{width:100%}

  /* ---- Fields ---- */
  .fl{display:block;font-family:var(--f-head);font-size:var(--fs-cap);font-weight:700;
      letter-spacing:.07em;text-transform:uppercase;color:var(--muted);margin-bottom:7px}
  .fi{width:100%;padding:11px 13px;border:1px solid var(--border);background:var(--white);
      color:var(--ink);font-size:var(--fs-md);font-family:inherit}
  .fi:focus{outline:none;border-color:var(--primary);box-shadow:0 0 0 3px rgb(52 168 219 / 18%)}
  .hint{font-size:var(--fs-cap);color:var(--muted);margin-top:6px;line-height:1.5}

  /* The six digits, read off a phone and typed once. */
  .code-in{font-size:26px;letter-spacing:.4em;text-align:center;font-weight:700;
           padding:13px 13px 13px 24px}

  .foot{text-align:center;font-size:var(--fs-cap);color:var(--muted)}
  .foot a,.foot button{color:var(--muted);font:600 var(--fs-cap) var(--f-head);
                       background:none;border:0;padding:0;cursor:pointer;text-decoration:underline}
  .foot form{display:inline}
  .foot .sep{margin:0 8px;opacity:.5}
</style>
@yield('head')
</head>
<body>

<header class="topbar">
  <a href="{{ \Illuminate\Support\Facades\Auth::check() ? route('profile.edit') : route('login') }}" class="brand">
    {{-- The City's own mark where the artwork is installed, the lettered
         square where it is not - the same fallback layouts/app uses, so
         an installation without it still has a brand rather than a gap. --}}
    @if($cokLogo = \App\Services\Branding::url())
      <img src="{{ $cokLogo }}" alt="City of Kigali" class="mark-img">
    @else
      <div class="mark">CoK</div>
    @endif
    <div><h1>Inspection Data Management System</h1><p>City of Kigali</p></div>
  </a>

  {{-- The way out. Somebody sitting at the wrong account must always be
       able to leave it - and the signed-out form of this is kept for a
       session that has lapsed while one of these pages sat open. --}}
  @auth
    <form method="post" action="{{ route('logout') }}">
      @csrf<button type="submit" class="tb-out">Sign out</button>
    </form>
  @else
    <a href="{{ route('login') }}" class="tb-out" style="text-decoration:none">Back to sign in</a>
  @endauth
</header>

<div class="wrap">
  @yield('content')

  @hasSection('foot')
    <div class="foot">@yield('foot')</div>
  @endif
</div>

@yield('script')
</body>
</html>
