@extends('layouts.app')
@section('title', 'OSC Desk Reviews')

@section('content')

{{--
  Desk review status, as the One Stop Center reads it.

  The review itself belongs to the Inspection Unit: an officer reads what
  was submitted and says whether it meets the requirements. Nothing on
  this screen writes to that. What the Center adds is the last column -
  whether this office has answered a file the Unit refused - and that is
  the column the office works down.

  Four states, one at a time, counted over the whole register and shown
  in the strip below: to answer, answered, compliant, in draft. The key
  rides in the address, so an officer working the files still to answer
  can bookmark ?standing=owed.
--}}

@php
  $carry = array_filter($filters);
@endphp

@include('osc.partials.chrome', [
    'heading' => 'Desk Reviews',
    'lead'    => 'What the Inspection Unit made of the files, and what this office did about the ones it refused.',
])

@include('osc.partials.filters', [
    'reset'      => route('osc.reviews', $standing ? ['standing' => $standing] : []),
    'kinds'      => $kinds,
    'categories' => $categories,
    'zonings'    => $zonings,
    'dates'      => true,
    'extra'      => $standing ? ['standing' => $standing] : [],
])

{{-- The four states as one strip. No arrows between them: these are not
     steps a review passes through in order - a compliant review never
     reaches "to answer" at all. --}}
<div class="flow">
  <a class="flow-step {{ $standing === null ? 'on' : '' }}" href="{{ route('osc.reviews', $carry) }}">
    <b>{{ number_format($total) }}</b><span>All reviews</span>
  </a>
  @foreach($standings as $key => $label)
    <a class="flow-step {{ $standing === $key ? 'on' : '' }} {{ $key === 'owed' && $counts[$key] ? 'due' : '' }} {{ $key === 'answered' ? 'done' : '' }}"
       href="{{ route('osc.reviews', $carry + ['standing' => $key]) }}">
      <b>{{ number_format($counts[$key]) }}</b><span>{{ $label }}</span>
    </a>
  @endforeach
</div>

@php
  $blurb = [
      'owed'     => 'Found incompliant by the Unit, with nothing recorded here that closes the matter. '
                  . 'This is the office\'s own worklist.',
      'answered' => 'Found incompliant, and answered: an action is on record that closes it.',
      'clear'    => 'The submission met the requirements. Nothing is owed on these.',
      'draft'    => 'Started by the reviewer and not yet completed. There is nothing to answer until it is.',
  ][$standing] ?? 'Every desk review in this scope, whatever it decided and whoever has answered it.';
@endphp

<section class="dense">
  <div class="sec-head">
    <h3>{{ $standing ? $standings[$standing] : 'All reviews' }}
      <span class="sec-n">{{ number_format($reviews->total()) }}</span></h3>
  </div>
  <div class="desc">{{ $blurb }}</div>

  @if($reviews->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>UPI</th><th>Premises</th><th>Kind</th><th>Permit</th>
            <th>Reviewed</th><th>Reviewer</th><th>Decision</th><th>With us</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($reviews as $review)
            @php
              $upi  = $review->entity?->upiList()[0] ?? null;
              $band = $review->status === \App\Models\Inspection::COMPLETED
                    ? collect($review->decisions())->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])->join(', ')
                    : null;
            @endphp
            <tr>
              <td>
                @if($upi)
                  <a class="upi" href="{{ route('osc.upi', ['upi' => $upi]) }}">{{ $upi }}</a>
                @else
                  <span class="osc-sub">Not recorded</span>
                @endif
              </td>
              <td>
                <strong>{{ $review->entity?->fullName() ?: '—' }}</strong>
                <small class="osc-sub">{{ $review->entity?->owner }}</small>
              </td>
              <td>{{ config('construction.desk_review_kinds.' . $review->stage, '—') }}</td>
              <td>
                @if($review->oscPermit)
                  <a href="{{ route('osc.permit.file', $review->oscPermit) }}"
                     @unless($review->oscPermit->hasFile()) class="no-copy" aria-disabled="true" @endunless
                     target="_blank">{{ $review->oscPermit->permit_number }}</a>
                  <small class="osc-sub">In our register</small>
                @elseif($review->permit_number)
                  {{ $review->permit_number }}
                  {{-- Worth saying rather than leaving blank: a permit
                       number the reviewer read off a document that this
                       register has never seen is a gap in the
                       register, not a gap in the review. --}}
                  <small class="osc-sub">Not in our register</small>
                @else
                  <span class="osc-sub">None recorded</span>
                @endif
              </td>
              <td class="nowrap">{{ $review->inspection_date?->format('j M Y') }}</td>
              <td>{{ $review->inspector?->name ?? $review->inspector_name ?: '—' }}</td>
              <td>
                @if($band)
                  <span class="pill {{ $review->hasDecision(\App\Models\Inspection::DECISION_INCOMPLIANT) ? 'poor' : 'good' }}">{{ $band }}</span>
                @else
                  <span class="pill na">Not decided</span>
                @endif
              </td>
              <td>
                {{-- The tab strip's own words would read "Compliant"
                     here, in the column beside the one that already
                     says Compliant. What this column answers is what
                     the file is doing on this office's desk, which is
                     a different question from what the Unit decided. --}}
                @php
                  $withUs = [
                      'owed'     => 'To answer',
                      'answered' => 'Answered',
                      'clear'    => 'Nothing owed',
                      'draft'    => 'Not yet',
                  ][$review->oscStanding] ?? ucfirst($review->oscStanding);
                @endphp
                <span class="pill {{ $review->oscStanding }}">{{ $withUs }}</span>
                @if($review->osc_actions_count)
                  <small class="osc-sub">{{ $review->osc_actions_count }}
                    {{ Str::plural('action', $review->osc_actions_count) }} on record</small>
                @endif
              </td>
              <td class="num">
                @can('osc.action.record')
                  @if($review->oscStanding === 'owed' || $review->oscStanding === 'answered')
                    <a href="{{ route('osc.report', $review) }}"
                       class="btn {{ $review->oscStanding === 'owed' ? 'btn-primary' : 'btn-ghost' }} btn-sm">
                      {{ $review->oscStanding === 'owed' ? 'Report' : 'Add' }}
                    </a>
                  @endif
                @endcan
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    {{ $reviews->links('vendor.pagination.cok') }}
  @else
    <div class="empty">
      <b>Nothing here</b>
      @if($active)
        No desk review answers this narrowing. Reset it to read the whole register.
      @elseif($standing === 'owed')
        Every incompliant review has an action recorded against it that closes the matter.
      @else
        No desk review has been recorded yet. They arrive here as the Inspection
        Unit completes them.
      @endif
    </div>
  @endif
</section>

@endsection

@push('styles')
<style>
  /* The count beside the panel's own heading, so the heading reads as
     one thing - "To answer 14" - rather than a heading and a figure
     that happen to sit next to each other. */
  .sec-n{display:inline-block;margin-left:7px;padding:2px 9px;background:var(--canvas);
         font-family:var(--f-head);font-size:var(--fs-cap);font-weight:700;
         color:var(--blue);font-variant-numeric:tabular-nums;vertical-align:middle}
  /* A permit in the register with no copy loaded: still worth naming,
     and not worth presenting as something to open. */
  a.no-copy{pointer-events:none;color:var(--ink);text-decoration:none}
</style>
@endpush
