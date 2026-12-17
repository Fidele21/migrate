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
     the figure and the counts, and opens the detail rather than
     printing it. The rule itself is on the screen it opens, where
     somebody reading their own marking in full has room for it.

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

  {{-- Every count opens what it counted, the same five sets the
       Monitor screen's figures open for an office reading somebody
       else's marking - DirectorMarkController::SETS. A Director who
       reads "3 closed late" on their own desk should reach those three
       the way their Senior Inspector reaches them, by clicking the
       three. --}}
  <div class="dm-counts">
    @if($marking['reviewed'])
      <a href="{{ route('marking.mine', ['set' => 'ontime']) }}">
        <b>{{ $marking['onTime'] }}</b> of {{ $marking['reviewed'] }} reviewed on time</a>
      @if($marking['late'])
        <a href="{{ route('marking.mine', ['set' => 'late']) }}" class="bad"><b>{{ $marking['late'] }}</b>
          {{ Str::plural('review', $marking['late']) }} closed late</a>
      @endif
    @else
      {{-- Nothing closed yet is not a nought: there is no average of no
           reviews, and printing 0% would read as a bad one. It opens
           nothing either, because there is nothing to open. --}}
      <span>No review closed yet</span>
    @endif

    @if($marking['waiting'])
      <a href="{{ route('marking.mine', ['set' => 'waiting']) }}">
        <b>{{ $marking['waiting'] }}</b> waiting on you</a>
      @if($marking['overdue'])
        <a href="{{ route('marking.mine', ['set' => 'overdue']) }}" class="bad">
          <b>{{ $marking['overdue'] }}</b> already past one o'clock</a>
      @elseif($marking['dueNext'])
        <span>next due {{ $hour($marking['dueNext']) }}</span>
      @endif
    @endif
  </div>
</section>

@push('styles')
<style>
  /* A strip, not a panel: two lines deep at a district's width and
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
  /* Each count opens its own set. Underlined on hover rather than
     always: the line is a sentence about this desk, and four underlined
     phrases in it would read as a navigation bar. */
  .dm-counts a{color:inherit;text-decoration:none;
               border-bottom:1px dotted transparent;padding-bottom:1px}
  .dm-counts a:hover{border-bottom-color:var(--primary)}
  .dm-counts a:focus-visible{outline:2px solid var(--primary);outline-offset:2px}

  /* On a phone the figure and the link stop competing for one line. */
  @media (max-width:560px){
    .dm-top{flex-direction:column;align-items:flex-start;gap:7px}
  }
</style>
@endpush
