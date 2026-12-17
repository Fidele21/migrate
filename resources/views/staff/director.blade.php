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

     Every tile in the row opens this same screen narrowed to what that
     tile counted, and the tile for the set being shown is marked as
     such - so the row is both the summary and the way around it. The
     Monitor panel's figures land here the same way, on the same five
     sets, which is why the tiles and that panel's columns read alike:
     a Senior Inspector who clicked "4 late" there arrives at the four,
     with the tile saying which four they are looking at.
     ══════════════════════════════════════════════════════════════ --}}

@section('content')

@php
  /* Kigali, on every time printed here. The columns behind them are
     UTC and the hour is the whole point of the screen, so an unconverted
     one o'clock would be the only wrong thing on the page. */
  $kigali = fn (?\Illuminate\Support\Carbon $t) => $t
      ? $t->copy()->setTimezone(\App\Services\TableExport::ZONE)->format('j M Y, H:i')
      : '—';

  /* This screen, narrowed to one set. The reader's own marking has no
     subject to name in the address; somebody else's does. */
  $to = fn (string $s) => $mine
      ? route('marking.mine', $s === 'all' ? [] : ['set' => $s])
      : route('marking.show', $s === 'all' ? [$director] : [$director, 'set' => $s]);

  /* The letter the report travels with, named rather than merely
     counted. A Senior Inspector tracing a late case wants to know which
     correspondence sat behind it, and the report and its letter are one
     piece of work on every other screen here - see MyBoxTable::report().
     Read off the documents the marking already loaded, so naming it
     costs no query. */
  $letterOn = function (?\App\Models\Inspection $inspection) {
      $letter = $inspection?->accompanyingLetter();

      if (! $letter) {
          return null;
      }

      return collect([
          \App\Services\LetterTemplates::typeName((string) $letter->letter_type),
          $letter->reference_number,
      ])->filter()->implode(' · ');
  };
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

{{-- ---------- The marking, and the way around it ----------
     Every tile opens what it counted. The mean leads and opens the
     whole marking, which is also how the screen arrives. --}}
<div class="stats">
  <a href="{{ $to('all') }}" class="stat {{ $set === 'all' ? 'on' : '' }}">
    <b>{{ $mark['pct'] === null ? '—' : $mark['pct'] . '%' }}</b><span>Mean mark</span>
  </a>
  <a href="{{ $to('ontime') }}" class="stat g {{ $set === 'ontime' ? 'on' : '' }}">
    <b>{{ $mark['onTime'] }}</b><span>Reviewed on time</span>
  </a>
  <a href="{{ $to('late') }}" class="stat r {{ $set === 'late' ? 'on' : '' }}">
    <b>{{ $mark['late'] }}</b><span>Reviewed late</span>
  </a>
  <a href="{{ $to('waiting') }}" class="stat y {{ $set === 'waiting' ? 'on' : '' }}">
    <b>{{ $mark['waiting'] }}</b><span>{{ $mine ? 'Waiting on you' : 'Still waiting' }}</span>
  </a>
  <a href="{{ $to('overdue') }}"
     class="stat {{ $mark['overdue'] ? 'r' : '' }} {{ $set === 'overdue' ? 'on' : '' }}">
    <b>{{ $mark['overdue'] }}</b><span>Past one o'clock</span>
  </a>
</div>

@if($set !== 'all')
  {{-- Which figure was clicked, said in words, with the way back. A
       table that is a subset of itself and does not say so is how a
       reader comes to believe a desk has four reports on it. --}}
  <div class="set-note">
    Showing <strong>{{ $sets[$set] }}</strong>.
    <a href="{{ $to('all') }}">Show the whole marking</a>
  </div>
@endif

{{-- ══════════ Still owed ══════════
     First, because it is the only part of this page that can still be
     changed. Each row opens the report, so the screen that says a
     review is late is one click from the screen that gives it. --}}
@if($showsWaiting && $waiting->isNotEmpty())
<section>
  <h3>{{ $waiting->count() }} {{ Str::plural('report', $waiting->count()) }} waiting on {{ $mine ? 'your' : 'this' }} review</h3>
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
          @php $letter = $letterOn($row['report']->inspection); @endphp
          <tr>
            <td>
              <strong>{{ $row['report']->inspection?->entity?->name ?? $row['report']->title }}</strong>
              @if($row['report']->inspection?->entity?->upi)
                <br><span class="mini">{{ $row['report']->inspection->entity->upi }}</span>
              @endif
              @if($letter)<br><span class="mini">{{ $letter }}</span>@endif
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
@elseif($showsWaiting && ! $showsReviews)
  {{-- A set about work still waiting, with none of it. Said here
       rather than left to the reviews table below, which this set is
       not about. --}}
  <div class="empty">
    <b>Nothing is waiting</b>
    <span>
      @if($set === 'overdue')
        No report on this desk has passed one o'clock on the day after it arrived.
      @else
        Every report the teams have handed up has been answered.
      @endif
      <a href="{{ $to('all') }}">Show the whole marking</a>.
    </span>
  </div>
@endif

{{-- ══════════ Already closed ══════════ --}}
@if($showsReviews)
  @if($reviews->isEmpty())
    <div class="empty">
      <b>No review {{ $set === 'all' ? 'closed yet' : 'in this set' }}</b>
      <span>
        @if($set === 'late')
          Every review closed on this desk was given before one o'clock on the day after the
          report arrived.
        @elseif($set === 'ontime')
          No review closed on this desk was given inside its hour.
        @else
          Nothing has been sealed on this desk, so there is no mark to average. A report counts
          here once the review has been given, with its arrival, the hour it was owed by and the
          hour it was closed.
        @endif
        @if($set !== 'all')<a href="{{ $to('all') }}">Show the whole marking</a>.@endif
      </span>
    </div>
  @else
  <section>
    @php $closedAs = $set === 'late' ? 'closed late'
                    : ($set === 'ontime' ? 'closed on time' : 'closed'); @endphp
    <h3>{{ $reviews->count() }} {{ Str::plural('review', $reviews->count()) }} {{ $closedAs }}</h3>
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
            <th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($reviews as $r)
            @php $letter = $letterOn($r['report']->inspection); @endphp
            <tr>
              <td>
                <strong>{{ $r['report']->inspection?->entity?->name ?? $r['report']->title }}</strong>
                @if($r['report']->inspection?->entity?->upi)
                  <br><span class="mini">{{ $r['report']->inspection->entity->upi }}</span>
                @endif
                @if($letter)<br><span class="mini">{{ $letter }}</span>@endif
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
              <td class="num">
                {{-- The sealed report itself, so a reader who wants to
                     know what took the time can read the thing that
                     took it. --}}
                @if($r['report']->inspection)
                  <a href="{{ route('inspection.show', $r['report']->inspection->id) }}"
                     class="btn btn-ghost btn-sm">Open</a>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </section>
  @endif
@endif

@endsection

@push('styles')
<style>
  .mini{font-size:11px;color:var(--tertiary)}
  td.sm{font-size:12.5px}
  /* The one line under a section's own heading, set apart from the
     page's strapline above it. */
  .lead{margin:-4px 0 16px;font-size:12.5px;color:var(--tertiary);max-width:90ch}

  /* The tile standing for what is on the screen. Marked by its own
     weight rather than by a colour of its own, so the five keep the
     tones they already mean - green for on time, red for late. */
  .stat.on{outline:2px solid var(--primary);outline-offset:-2px}

  /* Which figure was clicked, and the way back from it. */
  .set-note{background:var(--white);box-shadow:var(--shadow-sm);
            border-left:3px solid var(--primary);padding:9px 14px;margin-bottom:16px;
            font-size:12.5px;color:var(--tertiary)}
  .set-note strong{color:var(--ink)}
  .set-note a{margin-left:10px}
</style>
@endpush
