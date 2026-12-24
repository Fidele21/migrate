@extends('layouts.auth-card')
@section('title', 'Enter your code')
@section('width', '520px')

@section('content')
  <div class="page-head">
    <div class="crumb">Signing in</div>
    <h2>Enter your code</h2>
    <p>Open your authenticator app and type the six digits showing for
       &ldquo;{{ config('app.name') }}&rdquo;.</p>
  </div>

  @if($errors->any())
    <div class="errors">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</div>
  @endif

  <section>
    <form method="post" action="{{ route('two-factor.challenge') }}">
      @csrf
      <label class="fl" for="code">Six-digit code</label>
      {{-- inputmode numeric brings up the number pad on a phone, but the
           field stays type=text: a recovery code is accepted here too,
           and a number field would refuse its letters and hyphen. --}}
      <input class="fi code-in" id="code" name="code" type="text" inputmode="numeric"
             autocomplete="one-time-code" autofocus required maxlength="40"
             placeholder="000000" aria-describedby="code-hint">
      <div class="hint" id="code-hint">
        The code changes every 30 seconds. If one is refused, wait for the next.
      </div>

      <button type="submit" class="btn btn-success btn-block" style="margin-top:20px">Sign in</button>
    </form>

    <div class="note warn" style="margin:24px 0 0">
      <strong>Phone lost or replaced?</strong>
      @if($recoveryCodesLeft > 0)
        Type one of your recovery codes in the box above instead. You have
        {{ $recoveryCodesLeft }} left, and each one works once.
      @else
        You have no recovery codes left. Ask your platform administrator to reset the
        authenticator app on your account.
      @endif
    </div>
  </section>
@endsection
