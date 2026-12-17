@extends('layouts.app')
@section('title', 'Staff Performance')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">{{ $scopeName }}</div>
    <h2>Monitor</h2>
    {{-- One strapline for the screen; the rule each marking is read on
         sits on the section it belongs to, because there are now two and
         they are not the same clock. --}}
    <p>How this unit is keeping to its own clock &mdash; the inspectors on handing their
       work up, and the desk it goes up to on clearing it.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('assignment.index') }}" class="btn btn-ghost">Assignments / Work Plan</a>
    <a href="{{ route('dashboard') }}" class="btn btn-ghost">Dashboard</a>
  </div>
</div>

{{-- ══════════ Filter bar ══════════ --}}
<form method="get" class="fbar" id="fpanel">
  <div class="fb-fields">
    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district">
        <option value="">All districts</option>
        @foreach($districts as $d)
          <option value="{{ $d->name }}" @selected($filters['district'] === $d->name)>{{ $d->name }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="sector">Sector</label>
      <input type="text" name="sector" id="sector" value="{{ $filters['sector'] }}" placeholder="e.g. Kinyinya">
    </div>

    <div class="fb-group">
      <label for="inspector">Inspector</label>
      <input type="text" name="inspector" id="inspector" value="{{ $filters['inspector'] }}" placeholder="Name">
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
      <a href="{{ route('staff.index') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

{{-- ══════════ The desk the reports go up to ══════════
     Printed above the inspectors rather than below them, and only for
     an office that oversees a Director - User::supervisesDirectors().

     A supervisor reading how the teams handed their work up was
     reading half a chain: a report can be handed up on the morning of
     the due date and sit a week on the desk above, and the only figure
     on this screen said the team was on time. This is the other half,
     on the same clock and in the same four bands, so the two can be
     read against each other in one glance. --}}
@if(! empty($directors))
<section class="mark-sec dirs">
  <h3>Directors of Inspection</h3>
  <p class="lead">How promptly each district's Director has cleared the reports its teams sent
     up for sealing &mdash; owed by 13:00 on the day after each arrives: in by then scores 85,
     and every twenty-four hours after that costs 10. A report not yet reviewed is counted as
     waiting rather than scored. Every figure here opens the reports behind it.</p>

  <div class="tbl-wrap">
    <table>
      <thead>
        <tr>
          <th>Director</th>
          <th class="num">Mark</th>
          <th class="num">On time</th>
          <th class="num">Late</th>
          <th class="num">Waiting</th>
          <th class="num">Past one o'clock</th>
        </tr>
      </thead>
      <tbody>
        @foreach($directors as $d)
          @php
            /* This Director's marking, narrowed to one figure. Every
               number in the row is a link to exactly what it counted -
               a reader who sees "4 late" wants those four reports, not
               a table of ninety with four of them in it, and the figure
               saying four is the obvious thing to click. The sets are
               DirectorMarkController::SETS. */
            $open = fn (string $set) => route('marking.show', [$d['director'], 'set' => $set]);
          @endphp
          <tr>
            <td>
              <strong>{{ $d['director']->name }}</strong>
              @if($d['director']->district)
                <br><span class="mini">{{ $d['director']->district->name }}</span>
              @endif
            </td>
            <td class="num">
              @if($d['pct'] === null)
                {{-- No review closed is not a nought: there is no average
                     of no reviews, and a 0% would read as a bad one. And
                     it opens nothing, because there is nothing to open. --}}
                <span class="mini">&mdash;</span>
              @else
                <a href="{{ route('marking.show', $d['director']) }}" class="mark-link"
                   title="{{ $d['onTime'] }} of {{ $d['reviewed'] }} reviewed on time &mdash; open every review">
                  <span class="pill {{ \App\Services\InspectionStats::band($d['pct']) }}">{{ $d['pct'] }}%</span>
                </a>
              @endif
            </td>
            {{-- A nought opens an empty table, so it is printed as a dash
                 and left as text: a link that leads to nothing is worse
                 than a figure that does not offer one. --}}
            <td class="num">
              @if($d['onTime'])
                <a href="{{ $open('ontime') }}" class="fig"
                   title="Every review given inside its hour">{{ $d['onTime'] }}</a>
              @else
                <span class="mini">&mdash;</span>
              @endif
            </td>
            <td class="num">
              @if($d['late'])
                <a href="{{ $open('late') }}" class="fig bad"
                   title="Every review given after one o'clock on the day after the report arrived">{{ $d['late'] }}</a>
              @else
                <span class="mini">&mdash;</span>
              @endif
            </td>
            <td class="num">
              @if($d['waiting'])
                <a href="{{ $open('waiting') }}" class="fig"
                   title="Reports handed up and not yet answered">{{ $d['waiting'] }}</a>
              @else
                <span class="mini">&mdash;</span>
              @endif
            </td>
            <td class="num">
              @if($d['overdue'])
                <a href="{{ $open('overdue') }}" class="mark-link"
                   title="Waiting, and already past one o'clock">
                  <span class="pill poor">{{ $d['overdue'] }}</span>
                </a>
              @else
                <span class="mini">&mdash;</span>
              @endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

@if(empty($rows))
  <div class="empty"><b>No inspectors here yet</b><span>There is nobody in this scope to show.</span></div>
@else
<section class="mark-sec">
  <h3>Inspectors</h3>
  <p class="lead">How each inspector has kept to what they were assigned &mdash; marked once the
     report leaves the inspection team for the Director, signed and with the letter it travels
     with: in by 18:00 on the due date scores 85, late loses 10 for every day past it. Work the
     team has not yet handed over is not scored either way.</p>

<div class="tbl-wrap">
  <table>
    <thead>
      <tr>
        <th>Inspector</th>
        @foreach($types as $code => $name)
          <th class="num">{{ $name }}</th>
        @endforeach
      </tr>
    </thead>
    <tbody>
      @foreach($rows as $row)
        <tr>
          <td>
            <strong>{{ $row['inspector']->name }}</strong>
            @if($row['inspector']->district)
              <br><span class="mini">{{ $row['inspector']->district->name }}</span>
            @endif
          </td>
          @foreach($types as $code => $name)
            @php $t = $row['byType'][$code] ?? null; @endphp
            <td class="num">
              @if(! $t || $t['pct'] === null)
                <span class="mini">&mdash;</span>
              @else
                <a href="{{ route('staff.show', [$row['inspector'], $code]) }}" class="mark-link"
                   title="{{ $t['onTime'] }} of {{ $t['handedOver'] }} handed over on time">
                  <span class="pill {{ \App\Services\InspectionStats::band($t['pct']) }}">{{ $t['pct'] }}%</span>
                </a>
              @endif
            </td>
          @endforeach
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
  .fb-group input[type=text]{width:100%;padding:8px 11px;border:1px solid var(--border);
             font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}

  .mini{display:block;font-size:11px;color:var(--tertiary);margin-top:3px}

  /* The one line under each marking's own heading, set apart from the
     page's strapline above it. Both sections wear it: the screen now
     carries two markings on two different clocks, and each says which
     it is read on. */
  .mark-sec .lead{margin:-4px 0 16px;font-size:12.5px;color:var(--tertiary);max-width:95ch}
  /* The Directors panel is a table rather than a row of tiles, because
     it is one row per district and its columns are the same question
     asked five ways - the shape the inspectors below it already use.
     Its counts are plain figures, so they are set to read as figures
     rather than as the headline a stat tile prints. */
  .dirs td.num{font-size:13px}

  /* A plain figure that opens what it counted. Underlined on hover
     rather than always, so the column still reads as a column of
     numbers and not as a paragraph of links. */
  .fig{color:var(--ink);text-decoration:none;font-weight:700;
       border-bottom:1px dotted var(--border);padding-bottom:1px}
  .fig:hover{border-bottom-style:solid;border-bottom-color:var(--primary)}
  .fig:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
  .fig.bad{color:var(--danger)}

  .mark-link{display:inline-block;text-decoration:none;border-radius:12px;
             transition:transform .1s,box-shadow .1s}
  .mark-link:hover{transform:translateY(-1px);box-shadow:0 2px 6px rgba(0,0,0,.12)}
  .mark-link .pill{cursor:pointer}
</style>
@endpush
