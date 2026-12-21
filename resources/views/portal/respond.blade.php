{{--
  The response form itself.

  One card per finding: what the inspection found, and underneath it the
  owner's answer. Side by side rather than two lists, because an owner
  scrolling between "finding 7" and "answer 7" will answer the wrong one.

  WHAT IS READ-ONLY, AND HOW THE PAGE SAYS SO. Everything in the grey
  block at the top of each card is the City's record: the requirement, the
  inspector's observation, the verdict, the fault's amount. None of it is
  in a field. There is no disabled input to re-enable, no hidden value to
  change, and nothing the form posts that names any of it - the server
  takes only a claim, an explanation and a date per finding, against a key
  it checks against this invitation's own findings. A page cannot save
  what it was never given, which is a stronger statement than a page that
  checks.

  THE DRAFT IS ONE FORM AND SO IS THE SUBMISSION. Same fields, two
  buttons, two actions. An owner who has filled in nine findings and
  presses Submit must not discover that only the ones they saved went -
  so Submit posts everything on the page, exactly as Save does, and the
  server writes the answers and marks it submitted in one transaction.

  UPLOADS ARE THEIR OWN FORMS. A file input inside the main form would
  mean the whole response was re-posted every time somebody attached a
  photograph, over a field connection, with the risk of losing typed text
  if it failed. Each attachment is a small form of its own that returns
  to this page.
--}}
@extends('portal.layout')
@section('title', 'Respond to the inspection')

@section('content')

  @if($closed)
    <div class="note {{ $invitation->isSubmitted() ? 'info' : 'bad' }}">
      <b>{{ $invitation->isSubmitted() ? 'Submitted' : 'This response period is closed' }}</b>
      {{ $closed }}
    </div>
  @endif

  {{-- ---------------------------------------------------------------
       What was inspected
       --------------------------------------------------------------- --}}
  <div class="card">
    <h2>The inspection you are responding to</h2>

    <h3 style="margin-bottom:4px">
      {{ $invitation->entity?->fullName() ?: 'Premises not named' }}
    </h3>
    <p class="muted" style="margin-bottom:14px">
      @if($invitation->entity?->upi)Parcel {{ $invitation->entity->upi }} &middot; @endif
      Inspected {{ $invitation->inspection?->inspection_date?->format('j F Y') ?: '—' }}
      &middot; {{ $invitation->inspection?->typeName() }}
    </p>

    @if($invitation->inspection?->observations)
      <div style="background:#f7f9fb;border:1px solid var(--line);border-radius:8px;padding:14px 16px">
        <div class="muted" style="font-size:12px;text-transform:uppercase;letter-spacing:.06em;
                                  font-weight:700;margin-bottom:5px">
          What the inspection team observed
        </div>
        <div style="font-size:14px">{!! nl2br(e($invitation->inspection->observations)) !!}</div>
      </div>
    @endif

    @unless($readOnly)
      <p class="muted" style="margin:16px 0 0">
        You have answered <b>{{ $progress['answered'] }}</b> of
        <b>{{ $progress['total'] }}</b> findings. Nothing is sent to the Inspection Unit
        until you press <b>Submit my response</b> at the bottom of this page.
      </p>
    @endunless
  </div>

  {{-- ---------------------------------------------------------------
       More time
       --------------------------------------------------------------- --}}
  @if($invitation->hasOpenExtensionRequest())
    <div class="note warn">
      <b>Your request for more time is with the Inspection Unit</b>
      You asked for {{ $invitation->extension_days }} more days on
      {{ $invitation->extension_requested_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y') }}.
      Until it is answered the original date of {{ $invitation->deadlineLabel() }} still
      applies, so please carry on with your response in the meantime.
    </div>
  @elseif($invitation->extension_outcome === 'granted')
    <div class="note ok">
      <b>You were given more time</b>
      The Inspection Unit granted {{ $invitation->extension_days }} additional days.
      Your response is now due by {{ $invitation->deadlineLabel() }}.
    </div>
  @elseif($invitation->extension_outcome === 'refused')
    <div class="note warn">
      <b>Your request for more time was refused</b>
      The original date of {{ $invitation->deadlineLabel() }} stands.
    </div>
  @endif

  {{-- ---------------------------------------------------------------
       The findings
       --------------------------------------------------------------- --}}
  @if($findings->isEmpty())

    <div class="card">
      <h2>Findings</h2>
      <div class="note info" style="margin-bottom:0">
        This inspection recorded no failed requirements and no faults. There is nothing
        itemised for you to answer. You may still write a statement below and submit it.
      </div>
    </div>

  @else

    <form method="POST" id="responseForm"
          action="{{ route('owner.portal.save', ['token' => $token]) }}">
      @csrf

      @php $group = null; @endphp

      @foreach($findings as $finding)
        @php
          $key      = $finding['subject_type'] . ':' . $finding['subject_id'];
          $response = $finding['response'];
          /* Old input wins over what is stored, so a validation failure
             does not throw away what the owner had just typed. */
          $claim    = old("answers.$key.compliance",  $response?->compliance);
          $words    = old("answers.$key.explanation", $response?->explanation);
          $byWhen   = old("answers.$key.expected_by", $response?->expected_by?->toDateString());
        @endphp

        @if($finding['group'] !== $group)
          @php $group = $finding['group']; @endphp
          <h3 style="margin:26px 0 12px;font-size:14px;text-transform:uppercase;
                     letter-spacing:.06em;color:var(--muted)">{{ $group }}</h3>
        @endif

        <div class="card" style="padding:0;overflow:hidden">

          {{-- The City's record. Not a field, not editable, not posted. --}}
          <div style="background:#f7f9fb;border-bottom:1px solid var(--line);padding:16px 20px">
            <div style="display:flex;gap:10px;align-items:flex-start;justify-content:space-between;
                        flex-wrap:wrap">
              <div style="flex:1 1 320px">
                <div class="muted" style="font-size:12px;text-transform:uppercase;
                                          letter-spacing:.06em;font-weight:700;margin-bottom:4px">
                  {{ $finding['kind'] === 'fault' ? 'Fault recorded' : 'Requirement not met' }}
                  @if($finding['reference']) &middot; {{ $finding['reference'] }} @endif
                </div>
                <div style="font-size:15px;font-weight:600">{{ $finding['requirement'] }}</div>
              </div>
              <span class="pill weak">{{ $finding['verdict'] }}</span>
            </div>

            @if($finding['observation'])
              <div style="margin-top:10px;font-size:14px;color:var(--muted)">
                <b style="color:var(--ink)">Inspector&rsquo;s note:</b>
                {{ $finding['observation'] }}
              </div>
            @endif

            @if($finding['action'] || $finding['amount'])
              <div style="margin-top:10px;font-size:13.5px;color:var(--muted)">
                @if($finding['action'])
                  <b style="color:var(--ink)">Action required:</b> {{ $finding['action'] }}
                @endif
                @if($finding['amount'])
                  <span style="margin-left:10px"><b style="color:var(--ink)">Penalty set by
                  the schedule:</b> {{ $finding['amount'] }}</span>
                @endif
              </div>
            @endif
          </div>

          {{-- The owner's answer. --}}
          <div style="padding:18px 20px">

            @if($readOnly)

              <div class="muted" style="font-size:12px;text-transform:uppercase;
                                        letter-spacing:.06em;font-weight:700;margin-bottom:6px">
                Your answer
              </div>
              @if($response?->compliance)
                <span class="pill {{ $response->claimTone() }}">{{ $response->claimLabel() }}</span>
              @else
                <span class="pill muted">Not answered</span>
              @endif
              @if($response?->explanation)
                <p style="margin:10px 0 0;font-size:14.5px">{{ $response->explanation }}</p>
              @endif
              @if($response?->expected_by)
                <p class="muted" style="margin:6px 0 0">
                  Expected to be completed by {{ $response->expected_by->format('j F Y') }}.
                </p>
              @endif

              @if($response?->isDecided())
                <div class="note {{ $response->decisionTone() === 'good' ? 'ok' : 'warn' }}"
                     style="margin:14px 0 0">
                  <b>The Inspection Unit has {{ strtolower($response->decisionLabel()) }} this
                     answer</b>
                  {{ $response->decision_note }}
                </div>
              @endif

            @else

              <label for="c-{{ $loop->index }}">What have you done about this?</label>
              <select name="answers[{{ $key }}][compliance]" id="c-{{ $loop->index }}"
>
                <option value="">— choose one —</option>
                @foreach($claims as $value => $meta)
                  <option value="{{ $value }}" @selected($claim === $value)>
                    {{ $meta['label'] }}
                  </option>
                @endforeach
              </select>

              <div style="margin-top:14px">
                <label for="e-{{ $loop->index }}">
                  Explain, in your own words
                  <span style="font-weight:400">(what was done, when, by whom)</span>
                </label>
                <textarea name="answers[{{ $key }}][explanation]" id="e-{{ $loop->index }}"
                          maxlength="4000"
                          placeholder="For example: the fire extinguisher was replaced on 3 March by Safety Rwanda Ltd; the service certificate is attached.">{{ $words }}</textarea>
              </div>

              {{-- Only meaningful against work in progress. Shown always
                   rather than toggled by script: a field that appears and
                   disappears is a field people distrust, and the server
                   discards it on any other claim anyway. --}}
              <div style="margin-top:14px;max-width:260px">
                <label for="d-{{ $loop->index }}">
                  If it is still being put right, by when?
                </label>
                <input type="date" name="answers[{{ $key }}][expected_by]"
                       id="d-{{ $loop->index }}" value="{{ $byWhen }}"
                       min="{{ \App\Support\Kigali::today()->toDateString() }}">
              </div>

              {{-- Evidence against this finding. A separate form, posted
                   on its own - see the file docblock. --}}
              @if($response?->evidence?->count())
                <div style="margin-top:16px">
                  <div class="muted" style="font-size:12px;text-transform:uppercase;
                                            letter-spacing:.06em;font-weight:700;margin-bottom:6px">
                    Attached to this finding
                  </div>
                  @foreach($response->evidence as $file)
                    @include('portal.partials.evidence-row', ['file' => $file, 'token' => $token])
                  @endforeach
                </div>
              @endif

            @endif
          </div>

          @unless($readOnly)
            <div style="border-top:1px solid var(--line);background:#fcfdfd;padding:12px 20px">
              @include('portal.partials.upload-form', [
                'token' => $token, 'responseKey' => $key, 'label' => 'Attach evidence for this finding',
              ])
            </div>
          @endunless
        </div>
      @endforeach

      {{-- ---------------------------------------------------------------
           The covering statement, and the two buttons
           --------------------------------------------------------------- --}}
      <div class="card">
        <h2>Your covering statement</h2>
        <p class="lead">
          A short summary of your position on this inspection as a whole. This is read
          first by the officer reviewing your response.
        </p>

        @if($readOnly)
          <p style="font-size:14.5px;margin:0">
            {{ $overall?->explanation ?: 'No statement was recorded.' }}
          </p>
        @else
          <textarea name="overall_explanation" maxlength="8000"
                    placeholder="For example: we accept most of the findings and have dealt with them as set out above. We disagree with the finding about the drainage channel, for the reason given against it.">{{ old('overall_explanation', $overall?->explanation) }}</textarea>
          @error('overall_explanation')
            <div class="err">{{ $message }}</div>
          @enderror
        @endif
      </div>

      @unless($readOnly)
        <div class="card">
          <h2>General attachments</h2>
          <p class="lead">
            Anything that supports your response as a whole rather than one finding.
          </p>

          @foreach($general as $file)
            @include('portal.partials.evidence-row', ['file' => $file, 'token' => $token])
          @endforeach

          @include('portal.partials.upload-form', [
            'token' => $token, 'responseKey' => null, 'label' => 'Attach a file',
          ])

          <p class="muted" style="margin:14px 0 0">
            Photographs ({{ implode(', ', config('owner_portal.uploads.images.extensions')) }})
            and PDF documents, up to
            {{ round(config('owner_portal.uploads.max_file_kb', 8192) / 1024, 1) }} MB each,
            {{ config('owner_portal.uploads.max_files', 10) }} files in total.
          </p>
        </div>

        <div class="card">
          <h2>Finish</h2>

          <div class="note warn">
            <b>Submitting is final.</b>
            Once you submit, you cannot change your answers or remove an attachment. Save a
            draft instead if you are not ready &mdash; you can come back to it until
            {{ $invitation->deadlineLabel() }}.
          </div>

          <div style="display:flex;gap:10px;flex-wrap:wrap">
            <button type="submit" class="btn">Save as draft</button>

            {{-- Same form, different action. formaction rather than a
                 second form, so Submit carries every answer on the page
                 and not only what was last saved. --}}
            <button type="submit" class="btn solid"
                    formaction="{{ route('owner.portal.submit', ['token' => $token]) }}"
                    onclick="return confirm('Submit your response to the Inspection Unit? You will not be able to change it afterwards.')">
              Submit my response
            </button>
          </div>
        </div>
      @endunless
    </form>

  @endif

  {{-- ---------------------------------------------------------------
       Asking for more time
       --------------------------------------------------------------- --}}
  @if($invitation->mayRequestExtension())
    <div class="card">
      <h2>Need more time?</h2>
      <p class="lead">
        You can ask once. An officer of the Inspection Unit decides, and the original date
        applies until they do.
      </p>

      <form method="POST" action="{{ route('owner.portal.extension', ['token' => $token]) }}">
        @csrf
        <div style="max-width:200px">
          <label for="days">How many additional days?</label>
          <input type="number" name="days" id="days" min="1"
                 max="{{ config('owner_portal.extension.max_days', 30) }}" value="14" required>
        </div>
        <div style="margin-top:14px">
          <label for="reason">Why?</label>
          <textarea name="reason" id="reason" maxlength="300" required
                    placeholder="For example: the contractor who must replace the tank cannot attend until the end of the month."></textarea>
        </div>
        <div style="margin-top:14px">
          <button type="submit" class="btn">Send this request</button>
        </div>
      </form>
    </div>
  @endif

@endsection
