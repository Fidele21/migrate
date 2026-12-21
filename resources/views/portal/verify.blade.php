{{--
  The landing screen: confirm the address before any finding is shown.

  What this page deliberately does NOT show: the inspection's findings,
  its score, its decision, the inspector's name, or any amount. Anybody
  holding the link reaches this page, and a link can be forwarded. The
  premises name is here because the holder has to know the link is about
  them - and because an owner with three premises needs to know which.

  It is also, unavoidably, a page that asks somebody to type a code after
  following a link from a government email, which is the exact shape of a
  phishing attack. So it says what it is doing and why, and it says that
  the City will never ask for the code by telephone. Asking people to be
  careful and then behaving like the thing they should be careful of is
  how trust in a channel is lost.
--}}
@extends('portal.layout')
@section('title', 'Confirm your email address')

@section('content')

  @if(session('submitted'))
    <div class="note ok">
      <b>Your response has been submitted.</b>
      Thank you. It has gone to the Inspection Unit, and the officer handling this
      inspection has been notified. You do not need to do anything further.
      You can open this link again at any time before
      {{ $invitation->expires_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y') }}
      to read what you sent.
    </div>

    {{-- The mark the owner has just earned on their own answers, shown
         here because this is the screen a submission lands on and the
         Unit asked for the owner to see it at that moment. Null for a
         category that is not scored - a desk review or a construction
         inspection - and the panel is then simply absent. --}}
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

  <div class="card">
    <h2>The premises this concerns</h2>

    <h3 style="margin-bottom:4px">
      {{ $invitation->entity?->fullName() ?: 'Premises not named' }}
    </h3>
    <p class="muted" style="margin-bottom:16px">
      @if($invitation->entity?->upi)
        Parcel {{ $invitation->entity->upi }} &middot;
      @endif
      {{ collect([$invitation->entity?->cell, $invitation->entity?->sector,
                  $invitation->entity?->district])->filter()->implode(', ') ?: 'Location not recorded' }}
    </p>

    <p class="muted" style="margin:0">
      Inspected on
      <b>{{ $invitation->inspection?->inspection_date?->format('j F Y') ?: 'a date not recorded' }}</b>.
      You have been invited to respond to what was found, by
      <b>{{ $invitation->deadlineLabel() }}</b>.
    </p>
  </div>

  @unless($invitation->isRevoked() || $invitation->hasExpired())
    <div class="card">
      <h2>Confirm it is you</h2>
      <p class="lead">
        Before the findings are shown, we need to be sure that the registered email
        address for this premises is the one answering &mdash; and not simply whoever
        was forwarded this link.
      </p>

      @if($locked)

        <div class="note bad" style="margin-bottom:0">
          <b>This invitation is locked</b>
          Too many incorrect codes have been entered. For your protection no further
          codes can be tried. Please reply to the invitation email you received, and the
          Inspection Unit will issue a new invitation.
        </div>

      @else

        <div class="note info">
          A six-digit code will be sent to <b>{{ $maskedEmail }}</b>, which is the address
          the Inspection Unit holds for this premises. If that is not an address you can
          reach, reply to the invitation email and tell us &mdash; we cannot send the code
          anywhere else.
        </div>

        @if(! $codeSent)

          <form method="POST" action="{{ route('owner.portal.code', ['token' => $token]) }}">
            @csrf
            <button type="submit" class="btn solid">Send me the code</button>
          </form>

        @else

          <form method="POST" action="{{ route('owner.portal.verify', ['token' => $token]) }}"
                style="max-width:300px">
            @csrf

            <label for="code">The six-digit code from your email</label>
            {{-- inputmode numeric and autocomplete one-time-code: a phone
                 shows a number pad, and both iOS and Android will offer
                 the code straight from the message. Small things, and the
                 difference between a form people finish and one they
                 abandon on a bus. --}}
            <input type="text" id="code" name="code"
                   inputmode="numeric" autocomplete="one-time-code"
                   pattern="[0-9]*"
                   maxlength="{{ config('owner_portal.otp.length', 6) }}"
                   placeholder="000000" required autofocus
                   style="font-size:24px;letter-spacing:.3em;text-align:center;
                          font-family:ui-monospace,Consolas,monospace">

            @error('code')
              <div class="err">{{ $message }}</div>
            @enderror

            <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap">
              <button type="submit" class="btn solid">Continue</button>
            </div>
          </form>

          <form method="POST" action="{{ route('owner.portal.code', ['token' => $token]) }}"
                style="margin-top:14px">
            @csrf
            <button type="submit" class="btn quiet sm">Send a new code</button>
            <span class="muted" style="margin-left:8px">
              The code expires {{ config('owner_portal.otp.ttl_minutes', 10) }} minutes
              after it is sent.
            </span>
          </form>

        @endif

      @endif
    </div>

    <div class="card">
      <h2>Before you start</h2>
      <ul class="muted" style="margin:0;padding-left:20px;line-height:1.8">
        <li>You will not be asked to create an account or a password.</li>
        <li>
          You will be given the same checklist the inspector used, and asked to go through
          it yourself and answer each requirement as the premises stands today.
        </li>
        <li>
          You will see your own compliance mark as you work, calculated the same way an
          inspector&rsquo;s is. It is your assessment of yourself, not the City&rsquo;s
          mark, and submitting it does not record a new inspection.
        </li>
        <li>
          You can save your answers and come back to them. Nothing reaches the Inspection
          Unit until you press Submit.
        </li>
        <li>
          You cannot change the inspection findings themselves, and nothing is uploaded
          here. If you believe a finding is wrong, say so in the comment against it and an
          inspector will consider it.
        </li>
        <li>
          <b>Nobody from the City will telephone you to ask for the code.</b> If somebody
          does, they are not from the Inspection Unit.
        </li>
      </ul>
    </div>
  @endunless

@endsection
