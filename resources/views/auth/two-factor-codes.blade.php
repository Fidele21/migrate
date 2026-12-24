@extends('layouts.auth-card')
@section('title', 'Your recovery codes')
@section('width', '620px')

@section('head')
<style>
  .codes{display:grid;grid-template-columns:repeat(2,1fr);gap:10px;
         border:1px solid var(--border);background:var(--canvas);padding:18px;margin-bottom:20px}
  .codes span{font-family:'Consolas','SF Mono',monospace;font-size:15px;font-weight:700;
              letter-spacing:.06em;text-align:center;color:var(--ink)}
  @media(max-width:460px){.codes{grid-template-columns:1fr}}
  .acts{display:flex;gap:10px;flex-wrap:wrap}
  @media(max-width:460px){.acts{flex-direction:column}.acts .btn{width:100%}}
  /* The page exists to be printed. Everything but the codes goes. */
  @media print{
    .topbar,.note,.hint,.acts,.foot,.desc{display:none!important}
    body{background:#fff}
    section{box-shadow:none;padding:0}
    .codes{border:1px solid #000}
  }
</style>
@endsection

@section('content')
  <div class="page-head">
    <div class="crumb">Account security</div>
    <h2>Your recovery codes</h2>
    <p>Your way back in if the phone is lost, replaced or wiped. Save them now.</p>
  </div>

  <div class="note warn">
    <strong>This is the only time these are shown</strong>
    This screen will not show them again, and neither will an administrator. If you lose
    them, the only way back is a fresh set &mdash; which cancels these.
  </div>

  <section>
    <h3>Eight codes, one use each</h3>
    <div class="desc">Each one signs you in once, in place of the six digits from your app.</div>

    <div class="codes">
      @foreach($codes as $code)<span>{{ $code }}</span>@endforeach
    </div>

    <div class="hint" style="margin-bottom:20px">
      Print this page, or copy the codes somewhere only you can reach. When you run out,
      an administrator has to reset the authenticator app on your account.
    </div>

    <div class="acts">
      <a href="{{ route('dashboard') }}" class="btn btn-success">I have saved them &mdash; continue</a>
      <button type="button" class="btn btn-ghost" onclick="window.print()">Print this page</button>
    </div>
  </section>
@endsection
