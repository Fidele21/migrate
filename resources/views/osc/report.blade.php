@extends('layouts.app')
@section('title', 'Report on a desk review')

@section('content')

{{--
  Reporting what the One Stop Center did about a file the Inspection Unit
  refused.

  The review is shown first and is read-only throughout: it is the Unit's
  finding, and this screen adds the Center's answer beside it rather than
  changing it. What the officer writes is required and has a length
  floor, because the whole point of the record is to answer "what became
  of the files we refused", and "done" is not an answer to that.

  The tick at the end is the one judgement this form asks for: does this
  close the matter. It is the officer's own, not a figure read off the
  review - a review stays incompliant for ever, and what changes is
  whether anything is still owed on it.
--}}

@php
  $upi      = $review->entity?->upiList()[0] ?? null;
  $decisions = collect($review->decisions())
      ->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])
      ->join(', ');
@endphp

<div class="page-head ph-tight">
  <div>
    <div class="crumb">One Stop Center &middot; Report</div>
    <h2>What did this office do?</h2>
    {{-- Built as one string rather than with a conditional in the
         middle of the sentence, which left a space before the full
         stop on every review that named a premises. --}}
    <p>{{ 'Against the desk review of ' . $review->inspection_date?->format('j M Y')
         . ($review->entity ? ' on ' . $review->entity->fullName() : '') . '.' }}</p>
  </div>
  <div class="head-actions">
    @if($upi)
      <a href="{{ route('osc.upi', ['upi' => $upi]) }}" class="btn btn-ghost">The parcel</a>
    @endif
    <a href="{{ route('osc.reviews', ['standing' => 'owed']) }}" class="btn btn-ghost">Back to the list</a>
  </div>
</div>

@if($errors->any())
  <div class="callout">
    <b>Not recorded yet</b>
    <p>{{ $errors->first() }}</p>
  </div>
@endif

{{-- ---------------------------------------------------------------
     The Unit's finding. Read-only, deliberately.
     --------------------------------------------------------------- --}}
<section class="dense rev">
  <div class="sec-head">
    <h3>The review</h3>
    <span class="pill {{ $review->hasDecision(\App\Models\Inspection::DECISION_INCOMPLIANT) ? 'poor' : 'good' }}">
      {{ $decisions ?: 'Not decided' }}
    </span>
  </div>

  <dl class="facts">
    <div><dt>Parcel</dt><dd>
      @if($upi)<a class="upi" href="{{ route('osc.upi', ['upi' => $upi]) }}">{{ $upi }}</a>@else — @endif
    </dd></div>
    <div><dt>Premises</dt><dd>{{ $review->entity?->fullName() ?: '—' }}</dd></div>
    <div><dt>Applicant / owner</dt><dd>{{ $review->entity?->owner ?: '—' }}</dd></div>
    <div><dt>Kind of application</dt><dd>{{ config('construction.desk_review_kinds.' . $review->stage, '—') }}</dd></div>
    <div><dt>Application number</dt><dd>{{ $review->application_number ?: '—' }}</dd></div>
    <div><dt>Permit the reviewer read</dt><dd>{{ $review->permit_number ?: '—' }}</dd></div>
    <div><dt>Reviewed on</dt><dd>{{ $review->reviewed_on?->format('j M Y') ?? $review->inspection_date?->format('j M Y') }}</dd></div>
    <div><dt>Reviewer</dt><dd>{{ $review->inspector?->name ?? $review->inspector_name ?: '—' }}</dd></div>
    <div><dt>Case reference</dt><dd>{{ $review->case_reference ?: '—' }}</dd></div>
  </dl>

  {{-- The register's own two words for these, and the same two the
       inspection form asks for them under - observations and
       recommendations. "What the reviewer found" and "What the reviewer
       required" were this screen's invention, and an office reading a
       finding should see it called what the record calls it. --}}
  @if($review->observations)
    <div class="rev-text">
      <b>Observation</b>
      <p>{{ $review->observations }}</p>
    </div>
  @endif

  @if($review->recommendations)
    <div class="rev-text">
      <b>Recommendation</b>
      <p>{{ $review->recommendations }}</p>
    </div>
  @endif

  @if($permit)
    <div class="note">
      <strong>In our register</strong>
      Permit {{ $permit->permit_number }} &mdash; {{ $permit->kindLabel() }}, given
      {{ $permit->issued_on?->format('j M Y') }}@if($permit->applicant) to {{ $permit->applicant }}@endif.
      @if($permit->hasFile())
        <a href="{{ route('osc.permit.file', $permit) }}" target="_blank">Open the copy on file</a>.
      @endif
    </div>
  @else
    <div class="note" style="border-left-color:var(--warning);background:#FFF8E5">
      <strong>Not in our register</strong>
      No permit for this parcel has been loaded, so this report will stand against
      the review alone.
      @can('osc.permit.load')
        <a href="{{ route('osc.permit.create', $upi ? ['upi' => $upi] : []) }}">Load the permit</a>.
      @endcan
    </div>
  @endif
</section>

{{-- ---------------------------------------------------------------
     What was already recorded
     --------------------------------------------------------------- --}}
@if($review->oscActions->count())
  <section class="dense">
    <h3>Already on record</h3>
    <div class="desc">Newest first. A new report is added to these, never over them.</div>

    <ol class="trail">
      @foreach($review->oscActions as $action)
        <li class="{{ $action->resolved ? 'closed' : '' }}">
          <div class="tr-head">
            <b>{{ $action->label() }}</b>
            @if($action->resolved)
              <span class="pill answered">Closes the matter</span>
            @else
              <span class="pill draft">Progress</span>
            @endif
            <time>{{ $action->acted_on?->format('j M Y') }}</time>
          </div>
          <p>{{ $action->detail }}</p>
          <small>{{ $action->actor?->name ?? '—' }} &middot; {{ $action->actor_role }}</small>
        </li>
      @endforeach
    </ol>
  </section>
@endif

{{-- ---------------------------------------------------------------
     The report itself
     --------------------------------------------------------------- --}}
<form method="post" action="{{ route('osc.action.store', $review) }}">
  @csrf

  <section>
    <h3>What was done</h3>
    <div class="desc">
      Choose what this office did, then say it in words. Both: the choice is
      what the register counts, the words are what somebody reads two years
      from now.
    </div>

    <div class="ra-choices">
      @foreach($actions as $code => $meta)
        <label class="ra-choice">
          <input type="radio" name="action" value="{{ $code }}" required
                 data-closes="{{ $meta['closes'] ? '1' : '0' }}"
                 @checked(old('action') === $code)>
          <span>
            <b>{{ $meta['label'] }}</b>
            <small>{{ $meta['note'] }}</small>
          </span>
        </label>
      @endforeach
    </div>
  </section>

  <section>
    <h3>The report</h3>

    <div class="ra-grid">
      <div class="ra-field ra-wide">
        <label for="detail">What was done, in words <span class="req">*</span></label>
        <textarea name="detail" id="detail" rows="5" required minlength="15" maxlength="4000"
                  placeholder="Who was told, what they were told, what they sent back, and where the file now stands.">{{ old('detail') }}</textarea>
        <div class="pf-note">At least a sentence. This is the record of it.</div>
      </div>

      <div class="ra-field">
        <label for="acted_on">Day it was done <span class="req">*</span></label>
        <input type="date" name="acted_on" id="acted_on" required max="{{ date('Y-m-d') }}"
               value="{{ old('acted_on', date('Y-m-d')) }}">
      </div>
    </div>

    {{-- The one judgement this form asks for. Seeded from the chosen
         action's own ordinary outcome and always the officer's to
         change: corrections can arrive and still leave a file short. --}}
    <label class="ra-close">
      <input type="checkbox" name="resolved" value="1" id="resolved" @checked(old('resolved'))>
      <span>
        <b>This closes the matter</b>
        <small>Tick where nothing further is owed on this review. Until somebody
               ticks it, the review stays on the office's worklist.</small>
      </span>
    </label>
  </section>

  <div class="pf-actions">
    <button type="submit" class="btn btn-primary">Record it</button>
    <a href="{{ route('osc.reviews', ['standing' => 'owed']) }}" class="btn btn-ghost">Cancel</a>
  </div>
</form>

@endsection

@push('styles')
<style>
  .sec-head{display:flex;justify-content:space-between;align-items:baseline;
            gap:var(--gap);margin-bottom:var(--gap-tight);flex-wrap:wrap}
  .sec-head h3{margin-bottom:0}
  .req{color:var(--red)}
  .upi{font-family:var(--f-head);font-weight:700;color:var(--blue);
       font-variant-numeric:tabular-nums;white-space:nowrap;text-decoration:none}

  .rev{border-left:4px solid var(--blue)}

  .facts{display:grid;gap:var(--gap-tight);
         grid-template-columns:repeat(auto-fit,minmax(190px,1fr));margin-bottom:var(--gap)}
  .facts dt{font-family:var(--f-head);font-size:var(--fs-micro);font-weight:600;
            letter-spacing:.9px;text-transform:uppercase;color:var(--tertiary);margin-bottom:3px}
  .facts dd{font-family:var(--f-head);font-size:var(--fs-base);font-weight:600;color:var(--ink)}

  .rev-text{margin-bottom:var(--gap)}
  .rev-text b{display:block;font-family:var(--f-head);font-size:var(--fs-micro);
              font-weight:600;letter-spacing:.9px;text-transform:uppercase;
              color:var(--tertiary);margin-bottom:4px}
  .rev-text p{font-size:var(--fs-base);line-height:1.65;white-space:pre-line}

  /* ---------- Choosing what was done ----------
     The whole list on screen rather than a select: these nine are the
     vocabulary of the thing being recorded, and an officer choosing
     between them should be able to read them all at once. */
  .ra-choices{display:grid;gap:2px;grid-template-columns:repeat(auto-fit,minmax(260px,1fr))}
  .ra-choice{display:flex;gap:10px;align-items:flex-start;padding:12px var(--pad-tight);
             background:var(--canvas);cursor:pointer;text-transform:none;letter-spacing:0;
             font-family:var(--f-body);font-size:var(--fs-base);color:var(--body-text);
             margin:0}
  .ra-choice:hover{background:#E8F4FA}
  .ra-choice input{margin-top:3px;flex-shrink:0;width:auto}
  .ra-choice b{display:block;font-family:var(--f-head);font-size:var(--fs-base);
               font-weight:600;color:var(--ink)}
  .ra-choice small{display:block;font-size:var(--fs-cap);color:var(--tertiary);
                   line-height:1.5;margin-top:2px}
  .ra-choice:has(input:checked){background:#E8F4FA;box-shadow:inset 3px 0 0 var(--blue)}
  .ra-choice:focus-within{outline:2px solid var(--primary);outline-offset:-2px}

  .ra-grid{display:grid;gap:var(--gap);grid-template-columns:repeat(auto-fit,minmax(220px,1fr))}
  .ra-field.ra-wide{grid-column:1 / -1;max-width:620px}
  .pf-note{font-size:var(--fs-cap);color:var(--tertiary);margin-top:5px;line-height:1.5}

  .ra-close{display:flex;gap:10px;align-items:flex-start;margin:var(--gap) 0 0;
            padding:var(--pad-tight);background:#E9F5EE;border-left:3px solid var(--green);
            text-transform:none;letter-spacing:0;font-family:var(--f-body);
            font-size:var(--fs-base);color:var(--body-text);cursor:pointer}
  .ra-close input{margin-top:3px;width:auto;flex-shrink:0}
  .ra-close b{display:block;font-family:var(--f-head);font-size:var(--fs-base);
              font-weight:600;color:var(--ink)}
  .ra-close small{display:block;font-size:var(--fs-cap);color:var(--body-text);
                  line-height:1.55;margin-top:2px}

  .pf-actions{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:22px}

  /* Shared with the parcel page's own trail. */
  .trail{list-style:none;display:grid;gap:var(--gap-tight)}
  .trail li{padding:var(--pad-tight) var(--pad);background:var(--canvas);
            border-left:3px solid var(--border)}
  .trail li.closed{border-left-color:var(--green)}
  .tr-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px}
  .tr-head b{font-family:var(--f-head);font-size:var(--fs-base);font-weight:700;color:var(--ink)}
  .tr-head time{margin-left:auto;font-family:var(--f-head);font-size:var(--fs-cap);
                color:var(--tertiary);white-space:nowrap}
  .trail p{font-size:var(--fs-base);color:var(--body-text);line-height:1.6;white-space:pre-line}
  .trail small{display:block;margin-top:7px;font-family:var(--f-head);font-size:var(--fs-micro);
               letter-spacing:.4px;text-transform:uppercase;color:var(--tertiary)}
  .pill.answered{background:#E8F5E9;color:#2E7D32}
  .pill.draft{background:var(--canvas);color:var(--body-text)}
</style>
@endpush

@push('scripts')
<script>
/* The closing tick follows the chosen action, until the officer touches
   it themselves.

   Withholding a permit ordinarily closes the matter and telling the
   applicant ordinarily does not, so the tick starts where the action
   says - but it is a judgement, not a consequence, and once the officer
   has set it by hand nothing here moves it again. */
(function () {
  var close = document.getElementById('resolved');
  if (!close) return;

  var touched = false;
  close.addEventListener('change', function () { touched = true; });

  document.querySelectorAll('input[name=action]').forEach(function (radio) {
    radio.addEventListener('change', function () {
      if (touched) return;
      close.checked = radio.dataset.closes === '1';
    });
  });
})();
</script>
@endpush
