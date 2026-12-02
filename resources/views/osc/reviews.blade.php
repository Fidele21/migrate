@extends('layouts.app')
@section('title', 'OSC Desk Reviews')

@section('content')

{{--
  Desk review status, as the One Stop Center reads it.

  The review itself belongs to the Inspection Unit: an officer reads what
  was submitted and says whether it meets the requirements. Nothing on
  this screen writes to that. What the Center adds is the Status column -
  whether this office has answered a file the Unit refused - and that is
  the column the office works down.

  Two things about what is on this screen and what is not.

  Only sealed reviews reach it. An unsealed report is the reviewer's
  working draft: it can still change, and a permit withheld on the
  strength of one that is then signed the other way is the Center
  answering for a decision the Unit never made. The rule is enforced at
  the root of every desk review figure in the portal rather than here -
  see OscRegister::reviewQuery() - so this list and the dashboard's
  tiles cannot disagree about which reviews exist.

  And the reviewer is not named. The finding is the Unit's, recorded in
  the Unit's own name and carried on the sealed report; which officer
  held the pen is the Unit's business and the Center has never had to
  ask it at the counter. Naming them here only invites the question.

  Four states, one at a time, counted over the whole register and shown
  in the strip below: compliant, pending, incompliant, not decided. They
  add up to All reviews, which is a property of how they are defined and
  not a coincidence - see the note on OscRegister::standingQuery(), and
  the figures that were wrong before it. The key rides in the address,
  so an officer working the files still to answer can bookmark
  ?standing=owed.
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

{{-- The states as one strip. No arrows between them: these are not
     steps a review passes through in order - a compliant review never
     reaches "incompliant" at all. --}}
<div class="flow">
  <a class="flow-step {{ $standing === null ? 'on' : '' }}" href="{{ route('osc.reviews', $carry) }}">
    <b>{{ number_format($total) }}</b><span>All reviews</span>
  </a>
  @foreach($standings as $key => $label)
    <a class="flow-step {{ $standing === $key ? 'on' : '' }} {{ $key === 'owed' && $counts[$key] ? 'due' : '' }} {{ $key === 'clear' ? 'done' : '' }}"
       href="{{ route('osc.reviews', $carry + ['standing' => $key]) }}">
      <b>{{ number_format($counts[$key]) }}</b><span>{{ $label }}</span>
    </a>
  @endforeach
</div>

@php
  $blurb = [
      'owed'     => 'Found incompliant by the Unit, with nothing recorded here that closes the matter. '
                  . 'This is the office\'s own worklist.',
      'answered' => 'Found incompliant, and this office has reported what it did. '
                  . 'Waiting on the Unit to review the file again.',
      'clear'    => 'The submission met the requirements. Nothing is owed on these.',
      'undecided' => 'Read and signed off with no finding recorded either way. There is nothing '
                   . 'for this office to do on these and nothing for it to rely on: the gap is '
                   . 'in the Unit\'s record, and it is listed here rather than left out so the '
                   . 'Center can see how much of its register is in this state.',
  ][$standing] ?? 'Every sealed desk review in this scope, whatever it decided and whoever has answered it.';
@endphp

<section class="dense">
  <div class="sec-head">
    <h3>{{ $standing ? $standings[$standing] : 'All reviews' }}
      <span class="sec-n">{{ number_format($reviews->total()) }}</span></h3>
    @can('export.excel')
      @if($reviews->total())
        {{-- The narrowing and the tab in force come along, so the sheet
             is the list the officer is looking at. --}}
        <a href="{{ route('osc.reviews.export', $standing ? $carry + ['standing' => $standing] : $carry) }}"
           class="btn btn-ghost btn-sm">Export to Excel</a>
      @endif
    @endcan
  </div>
  <div class="desc">{{ $blurb }}</div>

  @if($reviews->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th class="rowno">#</th>
            <th>UPI</th><th>Owner</th><th>Project</th><th>Type of permit</th>
            <th>Application number</th><th>Building category</th><th>Zoning</th>
            <th>Reviewed</th><th>Status</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($reviews as $review)
            @php
              $upi = $review->entity?->upiList()[0] ?? null;

              /* The project as the application named it, which is what
                 the permit carries. The premises name where no permit
                 in the register was matched to this review - it is the
                 only name of the thing this office holds. */
              $project = $review->oscPermit?->project ?: $review->entity?->fullName();

              /* Both facts are recorded twice over - on the review by
                 the reviewer, and on the permit by this office - and
                 the reviewer's own statement is taken first on each,
                 because the review is what this row is about. */
              $application = $review->application_number ?: $review->oscPermit?->application_number;
              $category    = $review->building_category ?: $review->oscPermit?->building_category;

              /* Zoning belongs to the plot and a premises may span more
                 than one, so this is a set - see entity_zonings. */
              $zonings = $review->entity?->zoningList() ?? [];

              /* One word, from the one place the states are defined -
                 see OscRegister::STANDINGS. */
              $status = $standings[$review->oscStanding] ?? ucfirst($review->oscStanding);
              $tone   = [
                  'clear' => 'good', 'answered' => 'weak', 'owed' => 'poor', 'undecided' => 'na',
              ][$review->oscStanding] ?? 'na';
            @endphp
            <tr>
              {{-- Numbered across the whole list rather than per page,
                   so row 26 is row 26 on the second page and the sheet
                   and the screen agree. --}}
              <td class="rowno">{{ $reviews->firstItem() + $loop->index }}</td>
              <td>
                @if($upi)
                  <a class="upi" href="{{ route('osc.upi', ['upi' => $upi]) }}">{{ $upi }}</a>
                @else
                  <span class="osc-sub">Not recorded</span>
                @endif
              </td>
              <td>{{ $review->entity?->owner ?: '—' }}</td>
              <td><strong>{{ $project ?: '—' }}</strong></td>
              <td>{{ config('construction.desk_review_kinds.' . $review->stage, $review->oscPermit?->kindLabel() ?: '—') }}</td>
              <td>
                @if($application)
                  {{ $application }}
                @else
                  <span class="osc-sub">None recorded</span>
                @endif
              </td>
              <td class="nowrap">{{ $category ?: '—' }}</td>
              <td>
                @if($zonings)
                  <strong>{{ implode(', ', $zonings) }}</strong>
                  <small class="osc-sub">{{ \App\Models\OscPermit::zonings()[$zonings[0]] ?? '' }}</small>
                @else
                  —
                @endif
              </td>
              <td class="nowrap">{{ $review->inspection_date?->format('j M Y') }}</td>
              <td>
                <span class="pill {{ $tone }}">{{ $status }}</span>
                @if($review->oscStanding === 'answered')
                  <small class="osc-sub">Waiting on the Unit to review again</small>
                @elseif($review->oscStanding === 'undecided')
                  <small class="osc-sub">No finding on the Unit's record</small>
                @elseif($review->osc_actions_count)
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
        No sealed desk review has been recorded yet. They arrive here as the Inspection
        Unit completes them and the report is signed off.
      @endif
    </div>
  @endif
</section>

@endsection

@push('styles')
{{-- One typeface across the whole Center - see the partial. --}}
@include('osc.partials.type')
<style>
  /* The count beside the panel's own heading, so the heading reads as
     one thing - "Incompliant 14" - rather than a heading and a figure
     that happen to sit next to each other. */
  .sec-n{display:inline-block;margin-left:7px;padding:2px 9px;background:var(--canvas);
         font-family:var(--f-head);font-size:var(--fs-cap);font-weight:700;
         color:var(--blue);font-variant-numeric:tabular-nums;vertical-align:middle}

  /* The row number is a position in the list, not a figure in it, so it
     is drawn quieter than td.num would draw it - a column of bold
     counters down the left edge reads as data. */
  th.rowno,td.rowno{width:1%;text-align:right;white-space:nowrap}
  td.rowno{font-family:var(--f-head);font-size:var(--fs-cap);
           color:var(--tertiary);font-variant-numeric:tabular-nums}
</style>
@endpush
