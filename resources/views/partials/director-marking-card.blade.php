{{-- ══════════════════════════════════════════════════════════════
     The Director's own marking, on their own desk.

     Every other mark on this platform is read by somebody above the
     person marked: an inspector's timeliness is on the Monitor screen,
     which an inspector cannot open. This one is read by the person it
     is about, and it sits on the page they open first, because the
     only use of it is to be acted on - the two figures that matter are
     what is still waiting and how much of it is already past one
     o'clock, and both are things the reader can still do something
     about this morning.

     One strip rather than a panel. The page it sits on is deliberately
     shallow - the header, the filter and the summary already cost a
     laptop screen before the first row of work - so the card states
     the figure, the counts and the rule in three lines and opens the
     detail rather than printing it.

     $marking is App\Services\DirectorMarks::forDirector(). Printed
     only where that is not null, which is exactly where the account
     approves reports.
     ══════════════════════════════════════════════════════════════ --}}

@php
  /* The pill's tone, from the same four bands every other percentage
     on the platform is read in - see App\Services\InspectionStats::band().
     Stated here so a 74% means on this card what it means on the
     Monitor screen and on a compliance figure. */
  $tone = $marking['pct'] === null
      ? 'na'
      : \App\Services\InspectionStats::band($marking['pct']);

  /* The hour, on the city's clock. Every time this platform prints is
     converted to Kigali - the column behind it is UTC - so a Director
     reading "due 13:00" is reading their own afternoon. */
  $hour = fn (?\Illuminate\Support\Carbon $t) => $t
      ? $t->copy()->setTimezone(\App\Services\TableExport::ZONE)->format('j M, H:i')
      : null;
@endphp

<section class="dmark {{ $marking['overdue'] ? 'dmark-late' : '' }}" id="marking">
  <div class="dm-top">
    <div class="dm-figure">
      <span class="pill {{ $tone }}">{{ $marking['pct'] === null ? '—' : $marking['pct'] . '%' }}</span>
      <h3>My review marking</h3>
    </div>
    <a href="{{ route('marking.mine') }}" class="btn btn-ghost btn-sm">Every review</a>
  </div>

  <div class="dm-counts">
    @if($marking['reviewed'])
      <span><b>{{ $marking['onTime'] }}</b> of {{ $marking['reviewed'] }} reviewed on time</span>
      @if($marking['late'])
        <span class="bad"><b>{{ $marking['late'] }}</b>
          {{ Str::plural('review', $marking['late']) }} closed late</span>
      @endif
    @else
      {{-- Nothing closed yet is not a nought: there is no average of no
           reviews, and printing 0% would read as a bad one. --}}
      <span>No review closed yet</span>
    @endif

    @if($marking['waiting'])
      <span><b>{{ $marking['waiting'] }}</b> waiting on you</span>
      @if($marking['overdue'])
        <span class="bad"><b>{{ $marking['overdue'] }}</b> already past one o'clock</span>
      @elseif($marking['dueNext'])
        <span>next due {{ $hour($marking['dueNext']) }}</span>
      @endif
    @endif
  </div>

  <div class="dm-rule">
    A report the inspection team sends up is reviewed and sealed by 13:00 the following day:
    in by then scores 85, and every twenty-four hours after that costs 10.
    {{-- Said because it is the part a reader most often doubts: a
         report they sent back is not scored against them, and neither
         is one they have not reached yet. --}}
    A report sent back for correction is not marked here &mdash; it is the team's again, and
    both clocks restart when they hand it up afresh.
  </div>
</section>

@push('styles')
<style>
  /* A strip, not a panel: three lines deep at a district's width and
     the same white as everything else on this page. The accent is the
     left edge rather than the top, so it does not read as a sixth
     summary tile in the row directly above it. */
  .dmark{background:var(--white);box-shadow:var(--shadow-sm);
         border-left:3px solid var(--primary);padding:10px 14px;margin-bottom:12px}
  /* Something is already past its hour. The edge is the only thing
     that changes: a strip that turns red whole would shout over the
     queues of actual work below it, which are the urgent part. */
  .dmark-late{border-left-color:var(--danger)}

  .dm-top{display:flex;align-items:center;justify-content:space-between;gap:12px}
  .dm-figure{display:flex;align-items:center;gap:9px;min-width:0}
  .dm-figure h3{margin:0;font-size:12px;font-weight:700;letter-spacing:.4px;
                text-transform:uppercase;color:var(--tertiary)}
  .dm-figure .pill{font-size:12px;padding:3px 10px}

  .dm-counts{display:flex;flex-wrap:wrap;gap:4px 18px;margin-top:7px;
             font-size:12.5px;color:var(--tertiary)}
  .dm-counts b{color:var(--ink);font-weight:700}
  .dm-counts .bad b{color:var(--danger)}

  .dm-rule{margin-top:6px;font-size:11.5px;line-height:1.45;color:var(--tertiary);
           max-width:95ch}

  /* On a phone the figure and the link stop competing for one line. */
  @media (max-width:560px){
    .dm-top{flex-direction:column;align-items:flex-start;gap:7px}
  }
</style>
@endpush
