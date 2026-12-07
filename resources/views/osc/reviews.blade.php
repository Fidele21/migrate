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

  And a review that recorded no finding is not here either. The Center
  asked for that: a reading with no decision is nothing this office can
  act on or quote at a counter. Those reviews are not lost - they sit on
  the Inspection Unit's own queue, waiting on the office that can answer
  them. See OscRegister::presentable().

  Nor is a compliant one. This list is the office's own worklist for the
  files the Unit refused, and a compliant review is nothing on it to work
  - see OscRegister::incompliant(), which every query on this screen is
  built on.

  Three states, one at a time, counted over the whole register and shown
  in the strip below: pending, revoked, modification. They add up to
  Incompliant, which is a property of how they are defined and not a
  coincidence - see the note on OscRegister::standingQuery(), and the
  figures that were wrong before it. The key rides in the address, so an
  officer working the files still to answer can bookmark ?standing=owed.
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
     steps a review passes through in order - a review settled as
     "revoked" never passes through "modification" on the way. --}}
<div class="flow">
  <a class="flow-step {{ $standing === null ? 'on' : '' }}" href="{{ route('osc.reviews', $carry) }}">
    <b>{{ number_format($total) }}</b><span>Incompliant</span>
  </a>
  @foreach($standings as $key => $label)
    <a class="flow-step {{ $standing === $key ? 'on' : '' }} {{ $key === 'owed' && $counts[$key] ? 'due' : '' }}"
       href="{{ route('osc.reviews', $carry + ['standing' => $key]) }}">
      <b>{{ number_format($counts[$key]) }}</b><span>{{ $label }}</span>
    </a>
  @endforeach
</div>

@php
  $blurb = [
      'owed'     => 'Found incompliant by the Unit, with no decision recorded here yet. '
                  . 'This is the office\'s own worklist.',
      'revoked'  => 'Found incompliant, and this office has withdrawn the permit on that finding.',
      'modified' => 'Found incompliant, and this office has amended the permit to fit what was found, '
                  . 'rather than withdraw it.',
  ][$standing] ?? 'Every sealed desk review the Unit found incompliant, in this scope - '
                 . 'whichever of the three this office has made of it.';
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
                  'owed' => 'poor', 'revoked' => 'weak', 'modified' => 'fair',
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
                  {{-- The code alone (R1B) - the full name (Rural
                       Residential) is one more word in a row already
                       carrying ten of them, and the code is what this
                       office reads a zoning by at the counter. --}}
                  <strong>{{ implode(', ', $zonings) }}</strong>
                @else
                  —
                @endif
              </td>
              <td class="nowrap">{{ $review->inspection_date?->format('j M Y') }}</td>
              <td>
                <span class="pill {{ $tone }}">{{ $status }}</span>
                @if($review->osc_actions_count)
                  <small class="osc-sub">{{ $review->osc_actions_count }}
                    {{ Str::plural('action', $review->osc_actions_count) }} on record</small>
                @endif
              </td>
              <td class="num">
                @can('osc.action.record')
                  @if($review->oscStanding === 'owed')
                    <a href="{{ route('osc.report', $review) }}"
                       class="btn btn-primary btn-sm">
                      Decide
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
        Every incompliant review has a decision recorded against it already.
      @elseif($standing === 'revoked' || $standing === 'modified')
        No desk review has been settled this way yet.
      @else
        No desk review has been found incompliant yet. They arrive here as the
        Inspection Unit completes them and the report is signed off.
      @endif
    </div>
  @endif
</section>

@endsection

@push('styles')
{{-- How the Center's screens are drawn - see the partial. --}}
@include('partials.unit-skin')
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
