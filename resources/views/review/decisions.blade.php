@extends('layouts.app')
@section('title', 'Desk Reviews to Decide')

@section('content')

{{--
  The Unit's own queue: desk reviews still waiting on a decision.

  Two kinds of file arrive here and they are the same question from two
  directions.

  A review sealed with no finding recorded. Nobody said whether the
  submission complies, so the One Stop Center cannot act on it and the
  owner cannot be told anything. On the production register 180 of 644
  desk reviews are in this state.

  And a refused file the Center has answered. The Unit found it wanting,
  the Center withheld the permit or sent it back for correction and
  recorded what it did, and the question now is whether the submission
  complies after all. Only the office that read the file may answer
  that - which is why this screen exists at all: the loop had no closing
  side, so a file stayed refused on the record however thoroughly it had
  been put right.

  Oldest first, because this is a queue somebody is waiting on at a
  counter rather than a register being read.
--}}

<div class="page-head ph-tight">
  <div>
    <div class="crumb">Inspection Unit</div>
    <h2>Desk Reviews to Decide</h2>
    <p>Reviews with no finding recorded, and refused files the One Stop Center has answered.</p>
  </div>
</div>

<section class="dense">
  <div class="sec-head">
    <h3>{{ number_format($reviews->total()) }}
      {{ Str::plural('review', $reviews->total()) }} waiting</h3>
  </div>

  @if($reviews->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th class="rowno">#</th>
            <th>UPI</th><th>Owner</th><th>Premises</th>
            <th>Type of permit</th><th>Reviewed</th><th>Why it is here</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($reviews as $review)
            @php
              $upi = $review->entity?->upiList()[0] ?? null;

              /* Which of the two reasons put this row here. Read off the
                 row rather than asked of the database again - the queue
                 already selected on exactly these two conditions, so a
                 review that states no compliance finding is here for the
                 first reason and every other row is here for the
                 second. */
              $undecided = ! $review->statesCompliance();
            @endphp
            <tr>
              <td class="rowno">{{ $reviews->firstItem() + $loop->index }}</td>
              <td>
                @if($upi)
                  <a class="upi" href="{{ route('parcel.show', ['upi' => $upi]) }}">{{ $upi }}</a>
                @else
                  <span class="sub">Not recorded</span>
                @endif
              </td>
              <td>{{ $review->entity?->owner ?: '—' }}</td>
              <td><strong>{{ $review->entity?->fullName() ?: '—' }}</strong></td>
              <td>{{ config('construction.desk_review_kinds.' . $review->stage, '—') }}</td>
              <td class="nowrap">{{ ($review->reviewed_on ?? $review->inspection_date)?->format('j M Y') }}</td>
              <td>
                @if($undecided)
                  <span class="pill na">No finding recorded</span>
                  <small class="sub">The sealed report decided neither way</small>
                @else
                  <span class="pill weak">Answered by the Center</span>
                  <small class="sub">{{ $review->osc_actions_count }}
                    {{ Str::plural('action', $review->osc_actions_count) }} on record</small>
                @endif
              </td>
              <td class="num">
                <a href="{{ route('review.decide', $review) }}" class="btn btn-primary btn-sm">Decide</a>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    {{ $reviews->links('vendor.pagination.cok') }}
  @else
    <div class="empty">
      <b>Nothing waiting</b>
      Every desk review in your district states whether the submission complies,
      and no refused file is waiting on a second reading.
    </div>
  @endif
</section>

@endsection

@push('styles')
<style>
  th.rowno,td.rowno{width:1%;text-align:right;white-space:nowrap}
  td.rowno{font-family:var(--f-head);font-size:var(--fs-cap);
           color:var(--tertiary);font-variant-numeric:tabular-nums}
  .sub{display:block;font-size:var(--fs-cap);color:var(--tertiary);margin-top:2px}
  .nowrap{white-space:nowrap}
</style>
@endpush
