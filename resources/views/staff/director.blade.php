@extends('layouts.app')
@section('title', $mine ? 'My review marking' : $director->name . ' — review marking')

{{-- ══════════════════════════════════════════════════════════════
     A Director's review marking, in full.

     The figure's detail. Two tables, in the order they are useful:
     what is still owed, which can still be acted on this morning, and
     then every review already closed with the hour it was owed by
     beside the hour it was given - so neither the Director checking
     their own figure nor the office reading theirs has to take it on
     faith.

     Two readers, one screen. $mine is true where the card on My Box
     opened it and the reader is the person marked, false where the
     Monitor screen's Directors panel did and the reader is an office
     above them. Only the voice differs - the rows are the same rows,
     because they are the same question. See DirectorMarkController.
     ══════════════════════════════════════════════════════════════ --}}

@section('content')

@php
  /* Kigali, on every time printed here. The columns behind them are
     UTC and the hour is the whole point of the screen, so an unconverted
     one o'clock would be the only wrong thing on the page. */
  $kigali = fn (?\Illuminate\Support\Carbon $t) => $t
      ? $t->copy()->setTimezone(\App\Services\TableExport::ZONE)->format('j M Y, H:i')
      : '—';
@endphp

<div class="page-head">
  <div>
    <div class="crumb">
      {{ $director->position ?: $director->roles->pluck('name')->first() }}
      @if(! $mine && $director->district)&middot; {{ $director->district->name }}@endif
    </div>
    <h2>{{ $mine ? 'My review marking' : $director->name }}</h2>
    <p>Every report the inspection teams sent up for sealing, and how long it waited for
       {{ $mine ? 'your' : 'this' }} review. A report is owed a review by 13:00 on the day
       after it arrives &mdash; in by then scores 85, and every twenty-four hours after that
       costs 10. A report sent back to the team for correction is not marked here: it is the
       team's again, and both clocks restart when they hand it up afresh.</p>
  </div>
  <div class="head-actions">
    @if($mine)
      <a href="{{ route('mybox') }}" class="btn btn-ghost">My Box</a>
      <a href="{{ route('dashboard') }}" class="btn btn-ghost">Dashboard</a>
    @else
      <a href="{{ route('staff.index') }}" class="btn btn-ghost">Back to Monitor</a>
    @endif
  </div>
</div>

<div class="stats">
  <div class="stat">
    <b>{{ $mark['pct'] === null ? '—' : $mark['pct'] . '%' }}</b><span>Mean mark</span>
  </div>
  <div class="stat g"><b>{{ $mark['onTime'] }}</b><span>Reviewed on time</span></div>
  <div class="stat r"><b>{{ $mark['late'] }}</b><span>Reviewed late</span></div>
  <div class="stat y">
    <b>{{ $mark['waiting'] }}</b><span>{{ $mine ? 'Waiting on you' : 'Still waiting' }}</span>
  </div>
  <div class="stat {{ $mark['overdue'] ? 'r' : '' }}">
    <b>{{ $mark['overdue'] }}</b><span>Past one o'clock</span>
  </div>
</div>

{{-- ══════════ Still owed ══════════
     First, because it is the only part of this page that can still be
     changed. Each row opens the report, so the screen that says a
     review is late is one click from the screen that gives it. --}}
@if($waiting->isNotEmpty())
<section>
  <h3>{{ $waiting->count() }} {{ Str::plural('report', $waiting->count()) }}
      waiting on {{ $mine ? 'your' : 'this' }} review</h3>
  <p class="lead">The team has handed these up and signed them. Soonest owed first; nothing here
     is scored yet, either way.</p>

  <div class="tbl-wrap">
    <table>
      <thead>
        <tr>
          <th>Premises</th>
          <th>Handed up</th>
          <th>Review owed by</th>
          <th>Standing</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        @foreach($waiting as $row)
          <tr>
            <td>
              <strong>{{ $row['report']->inspection?->entity?->name ?? $row['report']->title }}</strong>
              @if($row['report']->inspection?->entity?->upi)
                <br><span class="mini">{{ $row['report']->inspection->entity->upi }}</span>
              @endif
            </td>
            <td class="sm">{{ $kigali($row['arrivedAt']) }}</td>
            <td class="sm">{{ $kigali($row['dueBy']) }}</td>
            <td>
              @if($row['isOverdue'])
                <span class="pill poor">Past its hour</span>
              @else
                <span class="pill good">In hand</span>
              @endif
            </td>
            <td class="num">
              {{-- The report is reviewed and signed on the inspection it
                   rests on, which is where My Box's own signature queue
                   sends a Director too - see App\Services\MyBoxTable::report().
                   An office reading somebody else's marking is shown the
                   report rather than offered the signature on it: the
                   review is the Director's to give. --}}
              @if($row['report']->inspection)
                <a href="{{ route('inspection.show', $row['report']->inspection->id) }}"
                   class="btn {{ $mine ? 'btn-primary' : 'btn-ghost' }} btn-sm">
                  {{ $mine ? 'Review' : 'Open' }}
                </a>
              @endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

{{-- ══════════ Already closed ══════════ --}}
@if($reviews->isEmpty())
  <div class="empty">
    <b>No review closed yet</b>
    <span>Nothing has been sealed on this desk, so there is no mark to average. A report
          counts here once the review has been given, with its arrival, the hour it was owed
          by and the hour it was closed.</span>
  </div>
@else
<section>
  <h3>{{ $reviews->count() }} {{ Str::plural('review', $reviews->count()) }} closed</h3>
  <p class="lead">Most recent first. Each row is one report, with the mark it earned.</p>

  <div class="tbl-wrap">
    <table>
      <thead>
        <tr>
          <th>Premises</th>
          <th>Handed up</th>
          <th>Review owed by</th>
          <th>Reviewed</th>
          <th class="num">Days late</th>
          <th class="num">Mark</th>
        </tr>
      </thead>
      <tbody>
        @foreach($reviews as $r)
          <tr>
            <td>
              <strong>{{ $r['report']->inspection?->entity?->name ?? $r['report']->title }}</strong>
              @if($r['report']->inspection?->entity?->upi)
                <br><span class="mini">{{ $r['report']->inspection->entity->upi }}</span>
              @endif
            </td>
            <td class="sm">{{ $kigali($r['arrivedAt']) }}</td>
            <td class="sm">{{ $kigali($r['dueBy']) }}</td>
            <td class="sm">{{ $kigali($r['decidedAt']) }}</td>
            <td class="num">
              @if($r['periodsLate'] > 0)
                <span class="pill poor">{{ $r['periodsLate'] }}</span>
              @else
                <span class="pill good">0</span>
              @endif
            </td>
            <td class="num"><strong>{{ $r['mark'] }}</strong></td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

@endsection

@push('styles')
<style>
  .mini{font-size:11px;color:var(--tertiary)}
  td.sm{font-size:12.5px}
  /* The one line under a section's own heading, set apart from the
     page's strapline above it. */
  .lead{margin:-4px 0 16px;font-size:12.5px;color:var(--tertiary);max-width:90ch}
</style>
@endpush
