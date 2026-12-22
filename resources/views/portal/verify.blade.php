{{--
  The landing screen: confirm the address before any finding is shown.

  What this page deliberately does NOT show: the inspection's findings,
  its mark, its decision, the inspector's name, or any amount. Anybody
  holding the link reaches this page, and a link can be forwarded. The
  premises is named because the holder has to know which link this is.

  It is also, unavoidably, a page that asks somebody to type a code after
  following a link from a government email - the exact shape of a phishing
  attack. So it says what it is doing, and says the City will never ask
  for the code by telephone. Asking people to be careful and then
  behaving like the thing they should be careful of is how trust in a
  channel is lost.

  The step numbers are the navigation. The first version of this screen
  explained itself in prose and left the reader unsure whether anything
  had happened; now there are two numbered steps and the second only
  appears once the first is done.
--}}
@extends('portal.layout')
@section('title', 'Confirm your email address')

@push('styles')
<style>
  .step{display:flex;gap:14px;align-items:flex-start}
  .step-no{width:30px;height:30px;flex:none;border-radius:50%;
           background:var(--blue);color:#fff;display:flex;align-items:center;
           justify-content:center;font-size:14px;font-weight:800}
  .step-no.done{background:var(--green)}
  .step-body{flex:1;min-width:0}

  .code-in{font-size:30px;font-weight:800;letter-spacing:.42em;text-align:center;
           text-indent:.42em;font-variant-numeric:tabular-nums;
           font-family:ui-monospace,'SF Mono',Consolas,monospace;
           max-width:280px;min-height:62px}

  .facts{display:grid;gap:10px;grid-template-columns:1fr;margin:0}
  @media (min-width:560px){ .facts{grid-template-columns:1fr 1fr} }
  .fact dt{font-size:11.5px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;
           color:var(--muted)}
  .fact dd{margin:3px 0 0;font-size:15.5px;font-weight:600;color:var(--ink)}
</style>
@endpush

@section('content')

  @if(session('submitted'))
    <div class="note ok">
      <b>Your response has been submitted</b>
      Thank you. It is with the Inspection Unit and the officer handling this inspection
      has been notified. You can open this link again until
      {{ $invitation->expires_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y') }}
      to read what you sent.
    </div>

    {{-- The mark the owner has just earned, shown here because this is
         the screen a submission lands on. Null for a category that is not
         scored, and the panel is then simply absent. --}}
    @if($assessment)
      @include('portal.partials.mark', [
        'assessment'     => $assessment,
        'representative' => $representative,
        'submitted'      => true,
      ])
    @endif
  @endif

  @if($closed = $invitation->closedReason())
    <div class="note {{ $invitation->isSubmitted() ? 'info' : 'bad' }}">
      <b>{{ $invitation->isSubmitted() ? 'Already submitted' : 'This invitation is closed' }}</b>
      {{ $closed }}
    </div>
  @endif

  {{-- ---------------------------------------------------------------
       Which premises
       --------------------------------------------------------------- --}}
  <div class="card">
    <div class="card-pad">
      <h3>{{ $invitation->entity?->fullName() ?: 'Premises not named' }}</h3>
      <p class="muted" style="margin:0 0 16px">
        @if($invitation->entity?->upi)Parcel {{ $invitation->entity->upi }} &middot; @endif
        {{ collect([$invitation->entity?->cell, $invitation->entity?->sector,
                    $invitation->entity?->district])->filter()->implode(', ')
           ?: 'Location not recorded' }}
      </p>

      <dl class="facts">
        <div class="fact">
          <dt>Inspected on</dt>
          <dd>{{ $invitation->inspection?->inspection_date?->format('j F Y') ?: 'Not recorded' }}</dd>
        </div>
        <div class="fact">
          <dt>Respond by</dt>
          <dd>{{ $invitation->deadlineLabel() }}</dd>
        </div>
      </dl>
    </div>
  </div>

  {{-- ---------------------------------------------------------------
       Getting in
       --------------------------------------------------------------- --}}
  @unless($invitation->isRevoked() || $invitation->hasExpired())
    <div class="card">
      <div class="card-head"><span class="h-sm">Confirm it is you</span></div>

      <div class="card-pad">
        @if($locked)

          <div class="note bad" style="margin:0">
            <b>This invitation is locked</b>
            Too many incorrect codes have been entered. Please reply to the invitation
            email and the Inspection Unit will issue a new one.
          </div>

        @else

          {{-- Step 1 — send the code --}}
          <div class="step" style="margin-bottom:22px">
            <div class="step-no {{ $codeSent ? 'done' : '' }}">{{ $codeSent ? '✓' : '1' }}</div>
            <div class="step-body">
              <p class="h-sm" style="margin-bottom:4px">Get your code</p>
              <p class="muted" style="margin-bottom:12px">
                A six-digit code goes to <b>{{ $maskedEmail }}</b> &mdash; the address the
                Unit holds for this premises. We cannot send it anywhere else.
              </p>

              <form method="POST" action="{{ route('owner.portal.code', ['token' => $token]) }}">
                @csrf
                <button type="submit" class="btn {{ $codeSent ? '' : 'solid' }}">
                  {{ $codeSent ? 'Send a new code' : 'Send me the code' }}
                </button>
              </form>
            </div>
          </div>

          {{-- Step 2 — type it --}}
          <div class="step">
            <div class="step-no">2</div>
            <div class="step-body">
              <p class="h-sm" style="margin-bottom:4px">Type it in</p>

              @if(! $codeSent)
                <p class="muted" style="margin:0">
                  This step opens once you have asked for a code.
                </p>
              @else
                <p class="muted" style="margin-bottom:12px">
                  It expires in {{ config('owner_portal.otp.ttl_minutes', 10) }} minutes
                  and works once.
                </p>

                <form method="POST"
                      action="{{ route('owner.portal.verify', ['token' => $token]) }}">
                  @csrf
                  <label class="sr" for="code">Six-digit code</label>
                  {{-- inputmode numeric and autocomplete one-time-code: a
                       phone shows a number pad, and both iOS and Android
                       offer the code straight from the message. Small
                       things, and the difference between a form people
                       finish and one they abandon on a bus. --}}
                  <input type="text" id="code" name="code" class="code-in"
                         inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*"
                         maxlength="{{ config('owner_portal.otp.length', 6) }}"
                         placeholder="000000" required autofocus>

                  @error('code')
                    <div class="err">{{ $message }}</div>
                  @enderror

                  <div style="margin-top:16px">
                    <button type="submit" class="btn solid">Continue</button>
                  </div>
                </form>
              @endif
            </div>
          </div>

        @endif
      </div>
    </div>

    {{-- ---------------------------------------------------------------
         What to expect, once
         --------------------------------------------------------------- --}}
    <div class="card">
      <div class="card-head"><span class="h-sm">What you will be asked to do</span></div>
      <div class="card-pad">
        <ul style="margin:0;padding-left:20px;font-size:14.5px;color:var(--body);line-height:1.75">
          <li>Go through the same checklist the inspector used, and answer each
              requirement as the premises stands today.</li>
          <li>You will see your own compliance mark as you work.</li>
          <li>Save and come back as often as you like. Nothing is sent until you submit.</li>
          <li>No account, no password, and no files to upload.</li>
          <li><b>Nobody from the City will telephone you to ask for your code.</b></li>
        </ul>
      </div>
    </div>
  @endunless

@endsection
