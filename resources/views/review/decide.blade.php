@extends('layouts.app')
@section('title', 'Decide a Desk Review')

@section('content')

{{--
  One desk review, and the one act this screen is for: saying whether
  the submission complies.

  Nothing else on the review is editable here. The observations, the
  recommendations and the score are what the officer recorded on the day
  and they stay as recorded - the inspection form is where those are
  changed, by somebody who was there. What this screen adds is a
  decision and the reasoning for it, and the reasoning is appended to
  the recommendations with its date rather than replacing them.

  The seal is never reopened. A report is an account of what was found
  on a date, not a running balance, and its signature covers bytes that
  re-rendering would invalidate - so what the sealed report states is
  kept on the row and printed beside every fresh rendering of it. See
  Inspection::recordReviewerDecision() and decisionAmendmentNote(),
  which is the same machinery an appeal's outcome uses.
--}}

@php
  $upi     = $review->entity?->upiList()[0] ?? null;
  $actions = \App\Http\Controllers\DeskReviewDecisionController::centerActions($review);
  $stated  = $review->decisions();
@endphp

<div class="page-head ph-tight">
  <div>
    <div class="crumb">Inspection Unit &rsaquo; Desk Reviews to Decide</div>
    <h2>{{ $review->entity?->fullName() ?: 'Desk review' }}</h2>
    <p>{{ config('construction.desk_review_kinds.' . $review->stage, 'Desk review') }}
      @if($review->application_number) &middot; application {{ $review->application_number }} @endif
    </p>
  </div>
  <div class="head-actions">
    <a href="{{ route('review.decisions') }}" class="btn btn-ghost">Back to the queue</a>
  </div>
</div>

<section class="card">
  <dl class="facts">
    <div><dt>Parcel</dt><dd>
      @if($upi)<a class="upi" href="{{ route('parcel.show', ['upi' => $upi]) }}">{{ $upi }}</a>@else — @endif
    </dd></div>
    <div><dt>Applicant / owner</dt><dd>{{ $review->entity?->owner ?: '—' }}</dd></div>
    <div><dt>Permit the reviewer read</dt><dd>{{ $review->permit_number ?: '—' }}</dd></div>
    <div><dt>Building category</dt><dd>{{ $review->building_category ?: '—' }}</dd></div>
    <div><dt>Reviewed on</dt><dd>
      {{ ($review->reviewed_on ?? $review->inspection_date)?->format('j M Y') ?: '—' }}
    </dd></div>
    <div><dt>What the record states now</dt><dd>
      @if($stated)
        {{ collect($stated)->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])->join(', ') }}
      @else
        <span class="sub">No finding recorded</span>
      @endif
    </dd></div>
  </dl>

  @if($note = $review->decisionAmendmentNote())
    <p class="amend">{{ $note }}</p>
  @endif

  @if($review->observations)
    <div class="rev-text"><b>Observation</b><p>{{ $review->observations }}</p></div>
  @endif

  @if($review->recommendations)
    <div class="rev-text"><b>Recommendation</b><p>{{ $review->recommendations }}</p></div>
  @endif
</section>

{{-- What the One Stop Center did about this file, which is the half of
     the story the Unit cannot see from its own screens. The office is
     named and the officer is not: which officer at the Center acted is
     the Center's own record. --}}
@if($actions->count())
  <section class="card">
    <h3>What the One Stop Center did</h3>
    @foreach($actions as $action)
      <article class="act">
        <header>
          <b>{{ $action['label'] }}</b>
          <span class="sub">{{ $action['on']?->format('j M Y') }}
            @if($action['office']) &middot; {{ $action['office'] }} @endif
            @if($action['closed']) &middot; recorded as closing the matter @endif
          </span>
        </header>
        <p>{{ $action['detail'] }}</p>
      </article>
    @endforeach
  </section>
@endif

<section class="card">
  <h3>Does the submission comply?</h3>
  <p class="desc">This is the finding the One Stop Center will act on and the owner
    will be told. The report sealed on the day is not changed by it and goes on
    saying what it says.</p>

  <form method="post" action="{{ route('review.decide.store', $review) }}" class="form">
    @csrf

    @error('decision')<div class="alert bad">{{ $message }}</div>@enderror
    @error('note')<div class="alert bad">{{ $message }}</div>@enderror

    <div class="choices">
      @foreach($decisions as $code => $meta)
        <label class="choice">
          <input type="radio" name="decision" value="{{ $code }}"
                 {{ old('decision') === $code ? 'checked' : '' }} required>
          <span>
            <b>{{ $meta['label'] }}</b>
            <small>{{ $meta['note'] }}</small>
          </span>
        </label>
      @endforeach
    </div>

    <label class="fld">
      <span>What the file now shows</span>
      <textarea name="note" rows="5" required minlength="15" maxlength="2000"
        placeholder="What was resubmitted, what it answers, and why this is the finding.">{{ old('note') }}</textarea>
      <small>Kept on the record with today's date, under the recommendations as
        the officer wrote them.</small>
    </label>

    <div class="form-actions">
      <button type="submit" class="btn btn-primary">Record the decision</button>
      <a href="{{ route('review.decisions') }}" class="btn btn-ghost">Cancel</a>
    </div>
  </form>
</section>

@endsection

@push('styles')
<style>
  .facts{display:grid;gap:10px 22px;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));margin-bottom:16px}
  .facts dt{font-family:var(--f-head);font-size:var(--fs-micro);font-weight:700;
            letter-spacing:.6px;text-transform:uppercase;color:var(--tertiary)}
  .facts dd{margin:2px 0 0;font-size:var(--fs-base);color:var(--ink)}
  .sub{font-size:var(--fs-cap);color:var(--tertiary)}

  /* The sentence a reader holding the signed paper is owed when a fresh
     rendering disagrees with it. */
  .amend{margin:0 0 16px;padding:9px 12px;background:var(--canvas);
         border-left:3px solid var(--amber,#E65100);font-size:var(--fs-cap);color:var(--body-text)}

  .rev-text{margin-top:14px}
  .rev-text b{display:block;font-family:var(--f-head);font-size:var(--fs-micro);font-weight:700;
              letter-spacing:.6px;text-transform:uppercase;color:var(--tertiary);margin-bottom:3px}
  .rev-text p{margin:0;white-space:pre-line}

  .act{padding:10px 0;border-top:1px solid var(--border)}
  .act:first-of-type{border-top:0}
  .act header b{font-family:var(--f-head);font-size:var(--fs-base)}
  .act p{margin:4px 0 0;white-space:pre-line}

  /* One choice of two, drawn big enough to be read rather than as a
     dropdown: this is the finding, and it is the whole of the form. */
  .choices{display:grid;gap:9px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));margin-bottom:16px}
  .choice{display:flex;gap:9px;align-items:flex-start;padding:11px 13px;cursor:pointer;
          border:1px solid var(--border);background:var(--white)}
  .choice:hover{background:var(--canvas)}
  .choice:has(input:checked){border-color:var(--primary);box-shadow:inset 0 0 0 1px var(--primary)}
  .choice b{display:block;font-family:var(--f-head);font-size:var(--fs-base)}
  .choice small{display:block;margin-top:2px;font-size:var(--fs-cap);color:var(--tertiary)}

  .fld{display:block;margin-bottom:16px}
  .fld>span{display:block;font-family:var(--f-head);font-size:var(--fs-micro);font-weight:700;
            letter-spacing:.6px;text-transform:uppercase;color:var(--tertiary);margin-bottom:4px}
  .fld textarea{width:100%;padding:9px 11px;font-family:var(--f-body);font-size:var(--fs-base);
                border:1px solid var(--border);background:var(--white);color:var(--ink)}
  .fld small{display:block;margin-top:4px;font-size:var(--fs-cap);color:var(--tertiary)}
  .form-actions{display:flex;gap:9px}
</style>
@endpush
