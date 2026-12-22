{{--
  The owner's walk-through of the inspection's checklist.

  Rebuilt after the Unit reported three faults with the first version, all
  of them real:

    ANSWERING SHOWED NOTHING. The Yes / No / N-A control only ever got its
    selected styling from the server, so a tap changed the radio and not
    the page. See the `.seg` block below and portal.js - the state is now
    CSS-driven off :checked, with a class toggle behind it for browsers
    without :has().

    THERE WAS NO WAY TO KNOW WHERE YOU WERE. Seventy requirements in one
    unbroken column, no count, no sense of how much was left. Now: a
    sticky progress bar that follows you down the page, a per-section
    count on every section header, collapsible sections that open at the
    first one still unanswered, and a Next unanswered button.

    TOO MANY WORDS. The first version explained itself in paragraphs at
    every turn. Explanation now sits behind one "How this works" panel the
    reader can open once and never again; everything else is a label.

  AND IT FITS A PHONE. Mobile first: one column, 44px touch targets, a
  fixed action bar at the bottom so Save and Submit are always reachable,
  and the comment field folded away until it is wanted. Two columns from
  700px, and the sticky bar becomes inline on a large screen where there
  is room for it.
--}}
@extends('portal.layout')
@section('title', 'Respond to the inspection')

@push('styles')
<style>
  /* ==============================================================
     Sticky progress — where you are, always on screen
     ============================================================== */
  .track{position:sticky;top:0;z-index:30;background:var(--paper);
         border-bottom:1px solid var(--line);box-shadow:var(--sh-sm)}
  .track-in{max-width:1100px;margin:0 auto;padding:10px 18px;
            display:flex;align-items:center;gap:14px}
  @media (min-width:700px){ .track-in{padding:12px 24px;gap:18px} }

  .track-num{font-size:15px;font-weight:800;color:var(--ink);white-space:nowrap;
             font-variant-numeric:tabular-nums}
  .track-num small{display:block;font-size:11.5px;font-weight:600;color:var(--muted);
                   letter-spacing:.04em;text-transform:uppercase}
  .track-bar{flex:1;min-width:0}
  .track-mark{white-space:nowrap}

  /* ==============================================================
     Sections
     ============================================================== */
  .sec{background:var(--paper);border:1px solid var(--line);border-radius:var(--r-lg);
       box-shadow:var(--sh-sm);margin-bottom:14px;overflow:hidden;scroll-margin-top:84px}
  /* list-style and the webkit marker both have to go, or the browser
     draws its own triangle beside the caret this already has. */
  .sec-head{width:100%;display:flex;align-items:center;gap:12px;text-align:left;
            padding:16px 18px;background:var(--paper);border:0;cursor:pointer;
            font-family:var(--f);font-size:16px;font-weight:700;color:var(--ink);
            list-style:none}
  .sec-head::-webkit-details-marker{display:none}
  .sec-head::marker{content:''}
  .sec-head:hover{background:var(--canvas)}
  .sec-head:focus-visible{outline:3px solid var(--blue);outline-offset:-3px}
  @media (min-width:700px){ .sec-head{padding:17px 24px;font-size:17px} }
  .sec-no{width:28px;height:28px;flex:none;border-radius:50%;background:var(--blue-wash);
          color:var(--blue-deep);display:flex;align-items:center;justify-content:center;
          font-size:13px;font-weight:800}
  .sec-title{flex:1;min-width:0}
  .sec-caret{flex:none;transition:transform .2s ease;color:var(--muted);font-size:13px}
  .sec[open] .sec-caret{transform:rotate(180deg)}
  .sec-body{border-top:1px solid var(--line-soft)}

  /* ==============================================================
     One requirement
     ============================================================== */
  .q{padding:16px 18px;border-bottom:1px solid var(--line-soft)}
  .q:last-child{border-bottom:0}
  @media (min-width:700px){ .q{padding:18px 24px} }
  .q.is-done{background:linear-gradient(90deg,var(--green-wash) 0 3px,transparent 3px)}

  .q-top{display:flex;gap:10px;align-items:flex-start;justify-content:space-between;
         flex-wrap:wrap;margin-bottom:4px}
  .q-ref{font-size:12px;font-weight:700;color:var(--muted);letter-spacing:.04em}
  .q-ask{font-size:15.5px;font-weight:600;line-height:1.45;color:var(--ink);margin:0}
  @media (min-width:700px){ .q-ask{font-size:16px} }

  .q-was{margin-top:8px;font-size:13.5px;color:var(--body);
         background:var(--canvas);border-radius:var(--r-sm);padding:8px 11px}
  .q-was b{color:var(--ink);font-weight:700}

  /* ==============================================================
     The Yes / No / N-A control — the thing that was invisible
     ============================================================== */
  .seg{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:12px}
  @media (min-width:560px){ .seg{display:flex;gap:8px} .seg .seg-opt{min-width:92px} }

  .seg-opt{position:relative;display:flex;align-items:center;justify-content:center;
           min-height:46px;padding:0 14px;border:1.5px solid var(--line);
           border-radius:var(--r-sm);background:var(--paper);cursor:pointer;
           font-size:15px;font-weight:700;color:var(--body);
           transition:.15s ease;user-select:none;-webkit-tap-highlight-color:transparent}
  .seg-opt input{position:absolute;opacity:0;width:0;height:0}
  .seg-opt:hover{border-color:var(--blue);color:var(--blue-dark)}
  .seg-opt:focus-within{outline:3px solid var(--blue);outline-offset:2px}

  /* Selected. :has() where it is supported, and .on from portal.js where
     it is not - both set the same properties, so the two can never
     disagree about what "chosen" looks like. */
  .seg-opt.on,
  .seg-opt:has(input:checked){color:#fff;box-shadow:var(--sh-sm)}
  .seg-opt[data-v=yes].on,
  .seg-opt[data-v=yes]:has(input:checked){background:var(--green);border-color:var(--green)}
  .seg-opt[data-v=no].on,
  .seg-opt[data-v=no]:has(input:checked){background:var(--red);border-color:var(--red)}
  .seg-opt[data-v=na].on,
  .seg-opt[data-v=na]:has(input:checked){background:var(--muted);border-color:var(--muted)}

  /* ==============================================================
     A requirement that still needs an answer
     ============================================================== */
  .q.is-missing{background:var(--red-wash);
                box-shadow:inset 3px 0 0 var(--red)}
  .q.is-missing .q-ask{color:#8E2622}
  .q.is-missing .seg-opt{border-color:var(--red-line)}
  .sec.has-gap{border-color:var(--red-line)}
  .sec.has-gap .sec-no{background:var(--red-wash);color:#8E2622}

  /* The list of gaps. Jump links, because on a seventy-item checklist
     "you missed three" is useless without "and here they are". */
  .gaps{background:var(--red-wash);border:1.5px solid var(--red-line);
        border-radius:var(--r-lg);padding:16px 18px;margin-bottom:16px}
  .gaps[hidden]{display:none}
  .gaps-head{display:flex;gap:10px;align-items:center;margin-bottom:8px;
             font-size:15px;color:#8E2622}
  .gaps-list{margin:0;padding-left:22px;font-size:14.5px;line-height:1.5}
  .gaps-list li{margin-bottom:9px}
  .gaps-list li:last-child{margin-bottom:0}
  .gaps-list a{color:#8E2622;font-weight:600;text-decoration:none}
  .gaps-list a:hover{text-decoration:underline}
  .gaps-where{display:block;font-size:12px;font-weight:700;letter-spacing:.04em;
              text-transform:uppercase;color:var(--red);opacity:.85}

  /* ==============================================================
     The comment, folded away until wanted
     ============================================================== */
  .note-toggle{margin-top:10px;background:none;border:0;padding:4px 0;cursor:pointer;
               font-family:var(--f);font-size:13.5px;font-weight:600;color:var(--blue-dark)}
  .note-toggle:hover{text-decoration:underline}
  .note-toggle:focus-visible{outline:2px solid var(--blue);outline-offset:2px}
  .q-note{margin-top:10px}
  .q-note[hidden]{display:none}

  /* ==============================================================
     The action bar — Save and Submit, always reachable
     ============================================================== */
  .acts{position:fixed;left:0;right:0;bottom:0;z-index:40;background:var(--paper);
        border-top:1px solid var(--line);box-shadow:0 -4px 20px rgb(22 32 42 / 10%);
        padding:10px 14px calc(10px + env(safe-area-inset-bottom))}
  .acts-in{max-width:1100px;margin:0 auto;display:flex;gap:10px;align-items:center}
  .acts .btn{flex:1}
  .acts-hint{display:none}
  @media (min-width:700px){
    .acts{padding:12px 24px calc(12px + env(safe-area-inset-bottom))}
    .acts .btn{flex:none}
    .acts-hint{display:block;flex:1;font-size:13.5px;color:var(--muted);font-weight:500}
  }

  /* ==============================================================
     Faults
     ============================================================== */
  .fault{border:1px solid var(--line);border-radius:var(--r);margin-bottom:14px;
         overflow:hidden}
  .fault-head{background:var(--gold-wash);border-bottom:1px solid var(--gold-line);
              padding:14px 16px}
  .fault-body{padding:16px}

  /* How this works — opened once, then never again */
  .how summary{cursor:pointer;font-weight:700;font-size:15px;color:var(--blue-dark);
               padding:14px 18px;list-style:none;display:flex;align-items:center;gap:8px}
  .how summary::-webkit-details-marker{display:none}
  .how summary:focus-visible{outline:3px solid var(--blue);outline-offset:-3px}
  .how[open] summary{border-bottom:1px solid var(--line-soft)}
  .how ul{margin:0;padding:16px 18px 18px 36px;font-size:14.5px;color:var(--body);
          line-height:1.7}
  .how li{margin-bottom:7px}
  .how li:last-child{margin-bottom:0}
</style>
@endpush

@section('sticky')
  @unless($readOnly)
    @if($checklist->isNotEmpty())
      <div class="track">
        <div class="track-in">
          <div class="track-num">
            <span id="trackCount">{{ $progress['answered'] }} of {{ $progress['total'] }}</span>
            <small>Answered</small>
          </div>
          <div class="track-bar">
            <div class="bar"><i id="trackBar"
                 style="width:{{ $progress['total'] ? round(100 * $progress['answered'] / $progress['total']) : 0 }}%"></i></div>
          </div>
          @if($assessment)
            <div class="track-mark">
              <span class="chip info" id="trackMark">&mdash;</span>
            </div>
          @endif
        </div>
      </div>
    @endif
  @endunless
@endsection

@section('content')

  @if($closed)
    <div class="note {{ $invitation->isSubmitted() ? 'info' : 'bad' }}">
      <b>{{ $invitation->isSubmitted() ? 'Submitted' : 'This response period is closed' }}</b>
      {{ $closed }}
    </div>
  @endif

  {{-- ---------------------------------------------------------------
       The premises, in one line
       --------------------------------------------------------------- --}}
  <div class="card">
    <div class="card-pad">
      <h3>{{ $invitation->entity?->fullName() ?: 'Premises not named' }}</h3>
      <p class="muted" style="margin:0">
        @if($invitation->entity?->upi)Parcel {{ $invitation->entity->upi }} &middot; @endif
        {{ $invitation->inspection?->typeName() }} &middot;
        inspected {{ $invitation->inspection?->inspection_date?->format('j F Y') ?: '—' }}
      </p>
    </div>

    @unless($readOnly)
      <details class="how">
        <summary>How this works &mdash; read once</summary>
        <ul>
          <li>Answer <b>every</b> requirement, as your premises stands <b>today</b>.
              A response cannot be submitted with any left blank &mdash; if you miss one,
              you will be shown exactly where it is.</li>
          <li><b>Not applicable</b> is an answer. Use it where a requirement does not
              bear on this premises.</li>
          <li>Your answers are saved as a draft. Nothing reaches the Inspection Unit
              until you press <b>Submit</b>.</li>
          <li>Submitting is final, and it does <b>not</b> record a new inspection.
              It is your own account of the premises; an officer may come and verify it.</li>
          <li>You cannot change the inspection&rsquo;s findings. If you disagree with one,
              say so in its comment.</li>
          <li>No files are uploaded here.</li>
        </ul>
      </details>
    @endunless
  </div>

  @if($invitation->inspection?->observations)
    <div class="card">
      <div class="card-pad">
        <h2>What the inspection team observed</h2>
        <p style="margin:0;font-size:15px">
          {!! nl2br(e($invitation->inspection->observations)) !!}
        </p>
      </div>
    </div>
  @endif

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
      You asked for {{ $invitation->extension_days }} more days. Until it is answered the
      date of {{ $invitation->deadlineLabel() }} still applies.
    </div>
  @elseif($invitation->extension_outcome === 'granted')
    <div class="note ok">
      <b>You were given {{ $invitation->extension_days }} more days</b>
      Your response is now due by {{ $invitation->deadlineLabel() }}.
    </div>
  @elseif($invitation->extension_outcome === 'refused')
    <div class="note warn">
      <b>Your request for more time was refused</b>
      The date of {{ $invitation->deadlineLabel() }} stands.
    </div>
  @endif

  {{-- Where the gaps are. Rendered by the server on a refused
       submission, and rebuilt by portal.js when the reader tries to
       submit with gaps still open - so it says the same thing whether or
       not JavaScript is running. --}}
  <div class="gaps" id="gapPanel" @unless($missing->isNotEmpty()) hidden @endunless>
    <div class="gaps-head">
      <span class="chip bad" id="gapCount">{{ $missing->count() }}</span>
      <b>Every requirement has to be answered before you can submit</b>
    </div>
    <p class="tiny" style="margin:0 0 10px">
      Tap one to go straight to it.
    </p>
    <ol class="gaps-list" id="gapList">
      @foreach($checklist as $gi => $gsection)
        @foreach($gsection['items'] as $gitem)
          @php $gkey = $gitem['subject_type'] . ':' . $gitem['subject_id']; @endphp
          @if($missing->has($gkey))
            <li>
              <a href="#{{ \App\Services\OwnerFindings::anchorFor($gkey) }}">
                <span class="gaps-where">{{ $gsection['title'] }}</span>
                {{ \Illuminate\Support\Str::limit($gitem['requirement'], 90) }}
              </a>
            </li>
          @endif
        @endforeach
      @endforeach
    </ol>
  </div>

  <form method="POST" id="responseForm"
        action="{{ route('owner.portal.save', ['token' => $token]) }}">
    @csrf

    {{-- ---------------------------------------------------------------
         The checklist
         --------------------------------------------------------------- --}}
    @if($checklist->isNotEmpty())

      @foreach($checklist as $i => $section)
        @php
          $items    = $section['items'];
          $answered = $items->filter(fn ($it) =>
              ($answers->get($it['subject_type'] . ':' . $it['subject_id'])?->status) !== null
          )->count();
          /* Open the first section that still has something in it, so a
             returning owner lands where they stopped rather than at the
             top of a form they have half finished. */
          $open = ! $readOnly && $answered < $items->count()
                  && $checklist->take($i)->every(fn ($s) => $s['items']->every(
                      fn ($it) => ($answers->get($it['subject_type'] . ':' . $it['subject_id'])?->status) !== null
                  ));
        @endphp

        @php
          /* A section holding a requirement the server has just sent back
             opens regardless of where the reader had got to: the whole
             point of the trip back is to be shown the gap. */
          $hasGap = $items->contains(fn ($it) =>
              $missing->has($it['subject_type'] . ':' . $it['subject_id']));
        @endphp

        <details class="sec {{ $hasGap ? 'has-gap' : '' }}" id="sec{{ $i }}"
                 data-sec {{ $open || $readOnly || $hasGap ? 'open' : '' }}>
          <summary class="sec-head">
            <span class="sec-no">{{ $section['number'] ?: $i + 1 }}</span>
            <span class="sec-title">{{ $section['title'] }}</span>
            <span class="chip {{ $answered === $items->count() ? 'good' : 'flat' }}"
                  data-sec-count>{{ $answered }}/{{ $items->count() }}</span>
            <span class="sec-caret" aria-hidden="true">&#9660;</span>
          </summary>

          <div class="sec-body">
            @foreach($items as $item)
              @php
                $key      = $item['subject_type'] . ':' . $item['subject_id'];
                $response = $answers->get($key);
                $status   = old("answers.$key.status",      $response?->status);
                $comment  = old("answers.$key.explanation", $response?->explanation);
              @endphp

              <div class="q {{ $status ? 'is-done' : '' }} {{ $missing->has($key) ? 'is-missing' : '' }}"
                   id="{{ \App\Services\OwnerFindings::anchorFor($key) }}"
                   data-q data-key="{{ $key }}"
                   data-weight="{{ $item['weight'] }}"
                   data-prohibition="{{ $item['prohibition'] ? '1' : '0' }}">

                @php
                  /* The position earns its place only where the section
                     has more than one requirement - several templates
                     split into sections of one, and "1 of 1" eleven times
                     down a page is noise. The paper reference shows only
                     where the template carries a real one; see
                     OwnerFindings::readableReference(). */
                  $ref = collect([
                      $items->count() > 1 ? $item['position'] . ' of ' . $items->count() : null,
                      $item['reference'],
                  ])->filter()->implode(' · ');
                @endphp

                @if($ref || $item['was_failure'])
                  <div class="q-top">
                    <span class="q-ref">{{ $ref }}</span>
                    @if($item['was_failure'])
                      <span class="chip bad">Not met at the visit</span>
                    @endif
                  </div>
                @endif

                <p class="q-ask">{{ $item['requirement'] }}</p>

                @if($item['prohibition'])
                  <p class="tiny" style="margin:5px 0 0;color:#8E2622;font-weight:600">
                    Prohibited &mdash; answer No to comply
                  </p>
                @endif

                @if($item['official_status'] || $item['official_note'])
                  <div class="q-was">
                    <b>At the inspection:</b>
                    {{ $item['official_verdict'] ?: 'not answered' }}@if($item['official_note']) &mdash;
                      {{ $item['official_note'] }}@endif
                  </div>
                @endif

                @if($readOnly)
                  <div style="margin-top:12px">
                    <span class="chip {{ $response?->verdictTone() === 'good' ? 'good'
                                        : ($response?->verdictTone() === 'weak' ? 'bad' : 'flat') }}">
                      Your answer: {{ $response?->verdict() ?? 'Not answered' }}
                    </span>
                    @if($comment)
                      <p style="margin:8px 0 0;font-size:14.5px">{{ $comment }}</p>
                    @endif
                    @if($response?->isDecided())
                      <div class="note {{ $response->decisionTone() === 'good' ? 'ok' : 'warn' }}"
                           style="margin:12px 0 0">
                        <b>The Inspection Unit has {{ strtolower($response->decisionLabel()) }}
                           this answer</b>
                        {{ $response->decision_note }}
                      </div>
                    @endif
                  </div>
                @else
                  <div class="seg" role="radiogroup"
                       aria-label="{{ \Illuminate\Support\Str::limit($item['requirement'], 60) }}">
                    @foreach(['yes' => 'Yes', 'no' => 'No', 'na' => 'N/A'] as $value => $text)
                      <label class="seg-opt {{ $status === $value ? 'on' : '' }}"
                             data-v="{{ $value }}">
                        <input type="radio" name="answers[{{ $key }}][status]"
                               value="{{ $value }}" {{ $status === $value ? 'checked' : '' }}>
                        <span>{{ $text }}</span>
                      </label>
                    @endforeach
                  </div>

                  <button type="button" class="note-toggle" data-note-toggle>
                    {{ $comment ? 'Edit your comment' : '+ Add a comment' }}
                  </button>

                  <div class="q-note" data-note @unless($comment) hidden @endunless>
                    <input type="text" name="answers[{{ $key }}][explanation]"
                           maxlength="4000" value="{{ $comment }}"
                           placeholder="Optional — what you did, when, by whom">
                  </div>
                @endif
              </div>
            @endforeach
          </div>
        </details>
      @endforeach

    @endif

    {{-- ---------------------------------------------------------------
         Faults
         --------------------------------------------------------------- --}}
    @if($faults->isNotEmpty())
      <div class="card">
        <div class="card-head">
          <span class="h-sm">Faults recorded against this premises</span>
          <span class="chip warn">{{ $faults->count() }}</span>
        </div>
        <div class="card-pad">
          <p class="lead">
            These are contraventions recorded at the visit, separate from the checklist.
            They carry no mark.
          </p>

          @foreach($faults as $fault)
            @php
              $key      = $fault['subject_type'] . ':' . $fault['subject_id'];
              $response = $answers->get($key);
              $claim    = old("answers.$key.compliance",  $response?->compliance);
              $words    = old("answers.$key.explanation", $response?->explanation);
              $byWhen   = old("answers.$key.expected_by", $response?->expected_by?->toDateString());
            @endphp

            <div class="fault">
              <div class="fault-head">
                <div class="q-ref">Fault @if($fault['reference']) &middot; {{ $fault['reference'] }} @endif</div>
                <p class="q-ask" style="margin-top:3px">{{ $fault['requirement'] }}</p>
                @if($fault['observation'])
                  <p class="tiny" style="margin:6px 0 0">{{ $fault['observation'] }}</p>
                @endif
                @if($fault['action'] || $fault['amount'])
                  <p class="tiny" style="margin:4px 0 0">
                    @if($fault['action'])<b>Action required:</b> {{ $fault['action'] }}@endif
                    @if($fault['amount']) &middot; <b>Penalty:</b> {{ $fault['amount'] }}@endif
                  </p>
                @endif
              </div>

              <div class="fault-body">
                @if($readOnly)
                  <span class="chip {{ $response?->claimTone() === 'good' ? 'good'
                                      : ($response?->claimTone() === 'weak' ? 'bad' : 'flat') }}">
                    {{ $response?->claimLabel() ?? 'Not answered' }}
                  </span>
                  @if($words)<p style="margin:8px 0 0;font-size:14.5px">{{ $words }}</p>@endif
                  @if($response?->isDecided())
                    <div class="note {{ $response->decisionTone() === 'good' ? 'ok' : 'warn' }}"
                         style="margin:12px 0 0">
                      <b>The Inspection Unit has {{ strtolower($response->decisionLabel()) }}
                         this answer</b>
                      {{ $response->decision_note }}
                    </div>
                  @endif
                @else
                  <label class="fld">What have you done about this?</label>
                  <select name="answers[{{ $key }}][compliance]">
                    <option value="">&mdash; choose one &mdash;</option>
                    @foreach($claims as $value => $meta)
                      <option value="{{ $value }}" @selected($claim === $value)>{{ $meta['label'] }}</option>
                    @endforeach
                  </select>

                  <div style="margin-top:12px">
                    <label class="fld">Explain, in your own words</label>
                    <textarea name="answers[{{ $key }}][explanation]"
                              maxlength="4000">{{ $words }}</textarea>
                  </div>

                  <div style="margin-top:12px;max-width:260px">
                    <label class="fld">If still being put right, by when?</label>
                    <input type="date" name="answers[{{ $key }}][expected_by]" value="{{ $byWhen }}"
                           min="{{ \App\Support\Kigali::today()->toDateString() }}">
                  </div>
                @endif
              </div>
            </div>
          @endforeach
        </div>
      </div>
    @endif

    {{-- ---------------------------------------------------------------
         The covering statement
         --------------------------------------------------------------- --}}
    <div class="card">
      <div class="card-head">
        <span class="h-sm">Your covering statement</span>
        @unless($readOnly)<span class="chip bad">Required</span>@endunless
      </div>
      <div class="card-pad">
        @if($readOnly)
          <p style="margin:0;font-size:15px">
            {{ $overall?->explanation ?: 'No statement was recorded.' }}
          </p>
        @else
          <label class="fld" for="overall">
            A short summary of where this premises now stands. Read first by the officer
            reviewing your response.
          </label>
          <textarea name="overall_explanation" id="overall" maxlength="8000"
                    placeholder="For example: we have been through the checklist ourselves and put right everything in section 1. We believe the drainage item does not apply to this building, for the reason given against it.">{{ old('overall_explanation', $overall?->explanation) }}</textarea>
          @error('overall_explanation')
            <div class="err">{{ $message }}</div>
          @enderror
        @endif
      </div>
    </div>

    {{-- ---------------------------------------------------------------
         The action bar
         --------------------------------------------------------------- --}}
    @unless($readOnly)
      <div class="acts">
        <div class="acts-in">
          {{-- The server's own wording, which is what a reader with
               JavaScript off sees. portal.js replaces it with a live
               count once it loads. --}}
          <span class="acts-hint" id="actsHint">
            {{ $progress['total'] - $progress['answered'] }} still to answer &mdash;
            every requirement is required.
          </span>
          <button type="button" class="btn sm" id="nextUnanswered" hidden>Next unanswered</button>
          <button type="submit" class="btn">Save draft</button>
          <button type="submit" class="btn go"
                  formaction="{{ route('owner.portal.submit', ['token' => $token]) }}"
                  data-submit>Submit</button>
        </div>
      </div>
    @endunless
  </form>

  {{-- ---------------------------------------------------------------
       Asking for more time
       --------------------------------------------------------------- --}}
  @if($invitation->mayRequestExtension())
    <div class="card">
      <div class="card-head"><span class="h-sm">Need more time?</span></div>
      <div class="card-pad">
        <p class="lead">
          You can ask once. An officer decides, and the original date applies until they do.
        </p>

        <form method="POST" action="{{ route('owner.portal.extension', ['token' => $token]) }}">
          @csrf
          <div style="max-width:220px">
            <label class="fld" for="days">How many additional days?</label>
            <input type="number" name="days" id="days" min="1"
                   max="{{ config('owner_portal.extension.max_days', 30) }}" value="14" required>
          </div>
          <div style="margin-top:14px">
            <label class="fld" for="reason">Why?</label>
            <textarea name="reason" id="reason" maxlength="300" required
                      placeholder="For example: the contractor who must replace the tank cannot attend until the end of the month."></textarea>
          </div>
          <div style="margin-top:14px">
            <button type="submit" class="btn">Send this request</button>
          </div>
        </form>
      </div>
    </div>
  @endif

@endsection

@push('scripts')
<script src="{{ asset('js/owner-portal.js') }}" defer></script>
@endpush
