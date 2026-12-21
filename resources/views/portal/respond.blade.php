{{--
  The owner's own walk-through of the inspection's checklist.

  Deliberately shaped like inspection/form.blade.php, which is the form an
  inspector fills in on a follow-up visit: the same Yes / No / N/A per
  requirement, the same sections, the same weights, and the inspector's
  answer from the visit carried in beside each one. An owner who has been
  served a report recognises the document they are answering, and an
  inspector reading the result recognises the form they use themselves.

  IT IS NOT A VISIT, AND THE PAGE SAYS SO MORE THAN ONCE. Nothing here
  creates an inspection. What the owner produces is a self-assessment: a
  claim about their own premises, which an inspector then goes and checks.
  The mark at the top is labelled that way everywhere it appears, and the
  City's own mark is shown beside it rather than replaced by it.

  WHAT IS READ-ONLY. Everything in the grey strip under each requirement
  is the City's record - what the inspector answered on the day, and the
  note they wrote. None of it is in a field. There is no disabled input to
  re-enable and nothing the form posts that names any of it: the server
  takes a status, a comment, and nothing else, against a key it checks
  against this inspection's own checklist.

  NO UPLOADS. Evidence of the state of a premises is the inspector's to
  record. The owner says what they have done; somebody comes and looks.

  THE MARK MOVES AS THEY WORK. It is recalculated on every save, not only
  on submission, because watching the figure climb is most of what makes a
  business work through seventy requirements at all.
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
  </div>

  {{-- ---------------------------------------------------------------
       The mark
       --------------------------------------------------------------- --}}
  @if($assessment)
    @include('portal.partials.mark', [
      'assessment'     => $assessment,
      'representative' => $representative,
      'submitted'      => $invitation->isSubmitted(),
    ])
  @endif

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

  <form method="POST" id="responseForm"
        action="{{ route('owner.portal.save', ['token' => $token]) }}">
    @csrf

    {{-- ---------------------------------------------------------------
         The checklist
         --------------------------------------------------------------- --}}
    @if($checklist->isNotEmpty())

      <div class="card">
        <h2>Your own check of the premises</h2>
        <p class="lead" style="margin-bottom:0">
          This is the same checklist the inspector used. Go through it as it stands
          <b>today</b> and answer each requirement for yourself. Where the inspector found
          something was not met, their note is shown underneath so you can see what was
          expected.
          @unless($readOnly)
            You have answered <b>{{ $progress['answered'] }}</b> of
            <b>{{ $progress['total'] }}</b>. Nothing reaches the Inspection Unit until you
            press <b>Submit my response</b> at the bottom.
          @endunless
        </p>
      </div>

      @foreach($checklist as $section)
        <div class="card" style="padding:0;overflow:hidden">
          <div style="background:#f0f3f7;border-bottom:1px solid var(--line);padding:13px 18px;
                      display:flex;justify-content:space-between;gap:10px;align-items:baseline">
            <div style="font-weight:700;font-size:14.5px">
              @if($section['number'])
                <span class="muted" style="font-weight:600">{{ $section['number'] }}.</span>
              @endif
              {{ $section['title'] }}
            </div>
            <div class="muted" style="font-size:12.5px">
              {{ $section['items']->count() }}
              {{ \Illuminate\Support\Str::plural('requirement', $section['items']->count()) }}
            </div>
          </div>

          @foreach($section['items'] as $item)
            @php
              $key      = $item['subject_type'] . ':' . $item['subject_id'];
              $response = $answers->get($key);
              /* Old input wins over what is stored, so a validation
                 failure does not throw away what the owner had typed. */
              $status   = old("answers.$key.status",      $response?->status);
              $comment  = old("answers.$key.explanation", $response?->explanation);
            @endphp

            <div style="padding:14px 18px;border-bottom:1px solid var(--line)">

              <div style="display:flex;gap:10px;justify-content:space-between;
                          align-items:flex-start;flex-wrap:wrap">
                <div style="flex:1 1 300px;min-width:0">
                  <div style="font-size:14.5px;font-weight:600">
                    @if($item['reference'])
                      <span class="muted" style="font-weight:600">{{ $item['reference'] }}</span>
                    @endif
                    {{ $item['requirement'] }}
                  </div>
                  @if($item['prohibition'])
                    <div class="muted" style="font-size:12.5px;margin-top:3px;color:#8A0A1E">
                      Prohibited &mdash; answer <b>No</b> to comply
                    </div>
                  @endif
                </div>
                @if($item['was_failure'])
                  <span class="pill weak">Not met at the inspection</span>
                @endif
              </div>

              {{-- The City's record of this requirement. Not a field. --}}
              @if($item['official_status'] || $item['official_note'])
                <div style="margin-top:9px;background:#f7f9fb;border-left:3px solid var(--line);
                            padding:8px 12px;font-size:13px;color:var(--muted)">
                  <b style="color:var(--ink)">At the inspection:</b>
                  {{ $item['official_verdict'] ?: 'not answered' }}@if($item['official_note']) &mdash;
                    {{ $item['official_note'] }}@endif
                </div>
              @endif

              {{-- The owner's answer. --}}
              @if($readOnly)
                <div style="margin-top:9px">
                  <span class="pill {{ $response?->verdictTone() ?? 'muted' }}">
                    Your answer: {{ $response?->verdict() ?? 'Not answered' }}
                  </span>
                  @if($comment)
                    <div style="margin-top:6px;font-size:14px">{{ $comment }}</div>
                  @endif
                  @if($response?->isDecided())
                    <div class="note {{ $response->decisionTone() === 'good' ? 'ok' : 'warn' }}"
                         style="margin:10px 0 0">
                      <b>The Inspection Unit has {{ strtolower($response->decisionLabel()) }}
                         this answer</b>
                      {{ $response->decision_note }}
                    </div>
                  @endif
                </div>
              @else
                <div style="margin-top:10px;display:flex;gap:7px;flex-wrap:wrap;align-items:center">
                  @foreach(['yes' => 'Yes', 'no' => 'No', 'na' => 'N/A'] as $value => $label)
                    <label class="sbtn {{ $status === $value ? 'on s-' . $value : '' }}">
                      <input type="radio" name="answers[{{ $key }}][status]" value="{{ $value }}"
                             {{ $status === $value ? 'checked' : '' }}>{{ $label }}
                    </label>
                  @endforeach
                </div>

                <input type="text" name="answers[{{ $key }}][explanation]" maxlength="4000"
                       value="{{ $comment }}" placeholder="Comment (optional)"
                       style="margin-top:9px;font-size:14px">
              @endif
            </div>
          @endforeach
        </div>
      @endforeach

    @endif

    {{-- ---------------------------------------------------------------
         Faults — answered differently, and scored not at all
         --------------------------------------------------------------- --}}
    @if($faults->isNotEmpty())
      <div class="card">
        <h2>Faults recorded against this premises</h2>
        <p class="lead">
          These are contraventions recorded at the visit, separate from the checklist above.
          They carry no mark. Say whether each has been dealt with, or that you disagree
          with it.
        </p>

        @foreach($faults as $fault)
          @php
            $key      = $fault['subject_type'] . ':' . $fault['subject_id'];
            $response = $answers->get($key);
            $claim    = old("answers.$key.compliance",  $response?->compliance);
            $words    = old("answers.$key.explanation", $response?->explanation);
            $byWhen   = old("answers.$key.expected_by", $response?->expected_by?->toDateString());
          @endphp

          <div style="border:1px solid var(--line);border-radius:8px;margin-bottom:14px;
                      overflow:hidden">
            <div style="background:#f7f9fb;border-bottom:1px solid var(--line);padding:13px 16px">
              <div class="muted" style="font-size:11.5px;text-transform:uppercase;
                                        letter-spacing:.06em;font-weight:700">
                Fault @if($fault['reference']) &middot; {{ $fault['reference'] }} @endif
              </div>
              <div style="font-size:14.5px;font-weight:600;margin-top:3px">
                {{ $fault['requirement'] }}
              </div>
              @if($fault['observation'])
                <div class="muted" style="font-size:13px;margin-top:5px">
                  {{ $fault['observation'] }}
                </div>
              @endif
              @if($fault['action'] || $fault['amount'])
                <div class="muted" style="font-size:13px;margin-top:5px">
                  @if($fault['action'])<b style="color:var(--ink)">Action required:</b>
                    {{ $fault['action'] }}@endif
                  @if($fault['amount'])
                    <span style="margin-left:8px"><b style="color:var(--ink)">Penalty:</b>
                    {{ $fault['amount'] }}</span>
                  @endif
                </div>
              @endif
            </div>

            <div style="padding:14px 16px">
              @if($readOnly)
                <span class="pill {{ $response?->claimTone() ?? 'muted' }}">
                  {{ $response?->claimLabel() ?? 'Not answered' }}
                </span>
                @if($words)<div style="margin-top:8px;font-size:14px">{{ $words }}</div>@endif
                @if($response?->expected_by)
                  <div class="muted" style="margin-top:5px">
                    Expected complete by {{ $response->expected_by->format('j F Y') }}.
                  </div>
                @endif
                @if($response?->isDecided())
                  <div class="note {{ $response->decisionTone() === 'good' ? 'ok' : 'warn' }}"
                       style="margin:12px 0 0">
                    <b>The Inspection Unit has {{ strtolower($response->decisionLabel()) }}
                       this answer</b>
                    {{ $response->decision_note }}
                  </div>
                @endif
              @else
                <label>What have you done about this?</label>
                <select name="answers[{{ $key }}][compliance]">
                  <option value="">— choose one —</option>
                  @foreach($claims as $value => $meta)
                    <option value="{{ $value }}" @selected($claim === $value)>{{ $meta['label'] }}</option>
                  @endforeach
                </select>

                <div style="margin-top:12px">
                  <label>Explain, in your own words</label>
                  <textarea name="answers[{{ $key }}][explanation]"
                            maxlength="4000">{{ $words }}</textarea>
                </div>

                <div style="margin-top:12px;max-width:250px">
                  <label>If it is still being put right, by when?</label>
                  <input type="date" name="answers[{{ $key }}][expected_by]" value="{{ $byWhen }}"
                         min="{{ \App\Support\Kigali::today()->toDateString() }}">
                </div>
              @endif
            </div>
          </div>
        @endforeach
      </div>
    @endif

    {{-- ---------------------------------------------------------------
         The covering statement, and the two buttons
         --------------------------------------------------------------- --}}
    <div class="card">
      <h2>Your covering statement</h2>
      <p class="lead">
        A short summary of your position on this inspection as a whole. This is read first
        by the officer reviewing your response.
      </p>

      @if($readOnly)
        <p style="font-size:14.5px;margin:0">
          {{ $overall?->explanation ?: 'No statement was recorded.' }}
        </p>
      @else
        <textarea name="overall_explanation" maxlength="8000"
                  placeholder="For example: we have been through the checklist ourselves and put right everything in sections 1 and 2. The drainage item in section 4 we believe does not apply to this building, for the reason given against it.">{{ old('overall_explanation', $overall?->explanation) }}</textarea>
        @error('overall_explanation')
          <div class="err">{{ $message }}</div>
        @enderror
      @endif
    </div>

    @unless($readOnly)
      <div class="card">
        <h2>Finish</h2>

        <div class="note warn">
          <b>Submitting is final.</b>
          Once you submit you cannot change your answers. Save a draft instead if you are
          not ready &mdash; you can come back to it until {{ $invitation->deadlineLabel() }}.
        </div>

        <div class="note info">
          <b>This is your own assessment, not a new inspection.</b>
          Submitting it does not record a visit and does not change the City&rsquo;s
          findings. An officer will read what you have said and may arrange to come and
          see for themselves.
        </div>

        <div style="display:flex;gap:10px;flex-wrap:wrap">
          <button type="submit" class="btn">Save as draft</button>

          {{-- Same form, different action. formaction rather than a second
               form, so Submit carries every answer on the page and not
               only what was last saved. --}}
          <button type="submit" class="btn solid"
                  formaction="{{ route('owner.portal.submit', ['token' => $token]) }}"
                  onclick="return confirm('Submit your response to the Inspection Unit? You will not be able to change it afterwards.')">
            Submit my response
          </button>
        </div>
      </div>
    @endunless
  </form>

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
