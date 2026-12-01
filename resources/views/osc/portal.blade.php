@extends('layouts.app')
@section('title', 'OSC Portal')

@section('content')

{{--
  The One Stop Center at a glance, on one screen.

  Five figures and five charts, and no list at all. The lists it used to
  carry - the files owed an answer, the permits last loaded - each have a
  screen of their own one tab away, and six rows of a worklist under a
  chart is a worklist with a chart above it rather than a dashboard. What
  is left here is the four questions the office is actually asked:

     Is the reading keeping up with the issuing?      the trend
     How much of what we send is coming back refused? the outcome ring
     How much of that have we answered?               the answer ring
     What is the work made of, and where is it?       the two bar charts

  Laid out in three columns: the map in the middle with the trend
  beneath it, the two rings on the right, the two bar charts on the
  left. The middle column is the widest because the map and the trend
  are the two that need width.

  Nothing on it explains itself in a paragraph. A figure with a label and
  a chart with a title are the whole of the writing, because an officer
  who has to read two sentences before reaching a number will stop
  reading the dashboard.

  On the charts. The two series on the trend are counts of files on one
  axis, never two: a reader has to be able to compare the lines directly.
  Green against hatched red is the portal's one colour sentence - fine
  against needs attention - and the hatch is there because red and green
  are the one pair a red-green reader cannot separate, so identity never
  rests on colour alone. Every ring segment is named and counted beside
  it, so the colours are a convenience and not the message.
--}}

@php
  $carry = array_filter($filters);

  /* Of the files the Unit refused, how many have we answered. The
     dashboard's own arithmetic and nowhere else's - both figures come
     from OscRegister::figures(), which the lists behind them read too. */
  $answered = max(0, $figures['incompliant'] - $figures['owed']);

  /* The ring's own total, all three segments, so the figure in the
     middle is a share of the ring a reader is looking at. Taking it over
     the two decided segments alone would print a percentage the drawing
     does not show - with a quarter of the register deciding nothing,
     that gap is wide enough to mislead. */
  $reviewed = array_sum($outcomes);
  $clearPct = $reviewed ? round($outcomes['compliant'] / $reviewed * 100) : null;
  $answerPct = $figures['incompliant']
      ? round($answered / $figures['incompliant'] * 100)
      : null;

  /* Where a click on each chart goes. Built here, where the route
     helper lives, and handed to the chart code as plain addresses: a
     dashboard whose figures open the rows behind them should let a
     reader open them from the picture as readily as from the tile.

     Every one of them carries the narrowing currently in force, so
     clicking "Fence Permit" on a dashboard already narrowed to Gasabo
     opens the fence permits in Gasabo and not the city's. */
  $drill = [
      /* A month on the trend: the permits approved in that month. The
         chart hands back the index, and the dates are worked out here
         so the two cannot disagree about which month is which. */
      'trend' => collect($trend['labels'])->map(function ($label, $i) use ($carry, $trend) {
          $month = \Illuminate\Support\Carbon::createFromFormat('M y', $label)->startOfMonth();

          return route('osc.permits', $carry + [
              'from' => $month->toDateString(),
              'to'   => $month->copy()->endOfMonth()->toDateString(),
          ]);
      })->all(),

      'kinds' => $byKind->map(fn ($row) => route('osc.permits', $carry + ['kind' => $row['kind']]))->all(),

      'districts' => $byDistrict->map(fn ($row) => route('osc.issues',
          $carry + ['district' => $row['district']]))->all(),

      /* The three outcomes, in the order the ring draws them. The third
         was "in draft" once and is now the reviews signed off deciding
         nothing - a different fact about a different set of rows; see
         OscRegister::outcomeMix(). */
      'outcome' => [
          route('osc.reviews', $carry + ['standing' => 'clear']),
          route('osc.reviews', $carry + ['standing' => 'owed']),
          route('osc.reviews', $carry + ['standing' => 'undecided']),
      ],

      'answer' => [
          route('osc.reviews', $carry + ['standing' => 'answered']),
          route('osc.reviews', $carry + ['standing' => 'owed']),
      ],
  ];

  $kpis = [
      [
          'n' => $figures['permits'], 'label' => 'Permits Approved',
          'tone' => '', 'url' => route('osc.permits', $carry),
          'note' => 'In the Center\'s register',
      ],
      [
          'n' => $figures['reviewed'], 'label' => 'Reviewed Permits',
          'tone' => '', 'url' => route('osc.reviews', $carry + ['standing' => 'clear']),
          'note' => $figures['permits']
              ? round($figures['reviewed'] / max(1, $figures['permits']) * 100) . '% of permits approved'
              : 'No permit loaded yet',
      ],
      [
          'n' => $figures['incompliant'], 'label' => 'Incompliant',
          'tone' => $figures['incompliant'] ? 'warn' : 'good',
          /* The refused files, which is where the incompliant slice of
             the outcome ring goes too - the tile and the picture beside
             it opening different rows for one word is the thing this
             dashboard was rebuilt to stop. It used to open the answered
             tab, which is now headed "Pending": a subset of these,
             under a word that does not read as this tile's own. */
          'url' => route('osc.reviews', $carry + ['standing' => 'owed']),
          'note' => 'Found incompliant',
      ],
      [
          'n' => $figures['owed'], 'label' => 'Action needed',
          'tone' => $figures['owed'] ? 'bad' : 'good',
          'url' => route('osc.reviews', $carry + ['standing' => 'owed']),
          'note' => $oldest !== null
              ? 'Oldest waiting ' . number_format($oldest) . ' ' . Str::plural('day', $oldest)
              : 'Nothing waiting',
      ],
      [
          'n' => $figures['issues'], 'label' => 'Parcels with an issue',
          'tone' => $figures['issues'] ? 'bad' : 'good',
          'url' => route('osc.issues', $carry),
          'note' => 'A fine owed, or a fault awaiting a letter',
      ],
  ];
@endphp

<div class="dash" id="osc-dash">

  {{-- One row. A crumb above a word is two lines saying one name. --}}
  <div class="dash-head">
    <h2>One Stop Center Portal</h2>
    @can('osc.permit.load')
      <a href="{{ route('osc.permit.create') }}" class="btn btn-primary btn-sm">Load a permit</a>
    @endcan
  </div>

  @include('osc.partials.find')

  @include('osc.partials.filters', [
      'reset'      => route('osc.index'),
      'kinds'      => $kinds,
      'categories' => $categories,
      'zonings'    => $zonings,
      'dates'      => true,
  ])

  {{-- Every tile opens the rows behind it. A figure nobody can get
       underneath is a figure nobody can act on. --}}
  <div class="kpis">
    @foreach($kpis as $k)
      <a class="kpi kpi-{{ $k['tone'] ?: 'plain' }}" href="{{ $k['url'] }}">
        <b>{{ number_format($k['n']) }}</b>
        <span>{{ $k['label'] }}</span>
        <small>{{ $k['note'] }}</small>
      </a>
    @endforeach
  </div>

  <p class="dash-hint">Every figure and every chart opens the rows behind it.</p>

  {{-- Three columns.

       The map is the centrepiece and sits in the middle, with the trend
       beneath it - the two that answer "where" and "when", one above
       the other, in the widest column because both need width. The two
       rings stand on the right, the outcome above the answer to it. The
       two bar charts stand on the left.

       Placed explicitly rather than left to flow, so the source can
       read in the order a reader would want it on a telephone - map,
       trend, the rings, the bars - while the desktop grid stays stated
       in one place. Below 1200px the placement is dropped and the
       panels fall back to that source order. --}}
  <div class="dash-grid">

    <section class="card at-map">
      <h3>Where they are
        <span class="h3-right">
          <small>{{ number_format($map['plotted']) }}
            {{ Str::plural('parcel', $map['plotted']) }} plotted</small>
        </span></h3>

      @if($map['points']->count())
        <div class="plot plot-map">
          <div id="oscMap"
            aria-label="A map of the parcels carrying an issue and the parcels the Center has permitted"></div>

          {{-- Symbols only, and each one a button the map itself carries
               rather than a labelled control above it - the executive
               dashboard's own arrangement, so a reader who knows one
               map on this platform knows the other. Leaflet's basemap
               switcher joins this stack underneath them. --}}
          <div class="map-btns" id="osc-map-btns">
            <button type="button" id="osc-map-home"
                    title="Home &mdash; the whole scope again" aria-label="Home">
              <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                <path d="M8 1.5 1.3 7.3h1.9V14h3.3v-3.9h3V14h3.3V7.3h1.9z"/>
              </svg>
            </button>

            {{-- Where the reader is standing. The browser asks their
                 permission the first time, and refuses outright unless
                 the page is served over HTTPS - both of which the
                 script says plainly rather than leaving the button
                 looking broken. --}}
            <button type="button" id="osc-map-locate"
                    title="Show my location" aria-label="Show my location">
              <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                <path d="M8 4.6a3.4 3.4 0 1 0 0 6.8 3.4 3.4 0 0 0 0-6.8zm0 5a1.6 1.6 0 1 1 0-3.2 1.6 1.6 0 0 1 0 3.2z"/>
                <path d="M14.8 7.1h-1.2A5.7 5.7 0 0 0 8.9 2.4V1.2H7.1v1.2A5.7 5.7 0 0 0 2.4 7.1H1.2v1.8h1.2A5.7 5.7 0 0 0 7.1 13.6v1.2h1.8v-1.2a5.7 5.7 0 0 0 4.7-4.7h1.2zM8 11.9A3.9 3.9 0 1 1 11.9 8 3.9 3.9 0 0 1 8 11.9z"/>
              </svg>
            </button>
          </div>
        </div>
        <ul class="key map-key">
          <li><i class="sw sw-bad"></i><span>Carrying something</span></li>
          <li><i class="sw sw-blue"></i><span>Permitted, nothing outstanding</span></li>
        </ul>
      @else
        <div class="plot plot-map map-empty">
          <b>Nothing to plot</b>
          <span>No parcel in this scope carries coordinates on the premises register.</span>
        </div>
      @endif
    </section>

    {{-- Two series, one axis, twelve months. A month where thirty
         permits went out and four were read is the thing this portal
         exists to show, and neither line says it alone. --}}
    <section class="card at-trend">
      <h3>Issued against reviewed
        <span class="h3-right"><small>last 12 months</small>
          <button type="button" class="expand" data-chart="oscTrend"
                  title="Full view" aria-label="Open this chart in full view">&#x2922;</button>
        </span></h3>
      <div class="plot"><canvas id="oscTrend"
        aria-label="Permits issued and desk reviews completed, by month, over the last twelve months"></canvas></div>
    </section>

    <section class="card at-outcome">
      <h3>Review outcomes
        <button type="button" class="expand" data-chart="oscOutcome"
                title="Full view" aria-label="Open this chart in full view">&#x2922;</button></h3>
      <div class="ring">
        <div class="plot plot-ring">
          <canvas id="oscOutcome"
            aria-label="Compliant {{ $outcomes['compliant'] }}, incompliant {{ $outcomes['incompliant'] }}, not decided {{ $outcomes['undecided'] }}"></canvas>
          <div class="ring-mid">
            <b>{{ $clearPct !== null ? $clearPct . '%' : '—' }}</b>
            <span>compliant</span>
          </div>
        </div>
        <ul class="key">
          <li><i class="sw sw-good"></i><span>Compliant</span><em>{{ number_format($outcomes['compliant']) }}</em></li>
          <li><i class="sw sw-bad"></i><span>Incompliant</span><em>{{ number_format($outcomes['incompliant']) }}</em></li>
          <li><i class="sw sw-idle"></i><span>Not decided</span><em>{{ number_format($outcomes['undecided']) }}</em></li>
        </ul>
      </div>
    </section>

    <section class="card at-answer">
      <h3>Files we have answered
        <button type="button" class="expand" data-chart="oscAnswer"
                title="Full view" aria-label="Open this chart in full view">&#x2922;</button></h3>
      <div class="ring">
        <div class="plot plot-ring">
          <canvas id="oscAnswer"
            aria-label="Answered {{ $answered }}, still to answer {{ $figures['owed'] }}"></canvas>
          <div class="ring-mid">
            <b>{{ $answerPct !== null ? $answerPct . '%' : '—' }}</b>
            <span>answered</span>
          </div>
        </div>
        <ul class="key">
          <li><i class="sw sw-good"></i><span>Answered</span><em>{{ number_format($answered) }}</em></li>
          <li><i class="sw sw-bad"></i><span>Still to answer</span><em>{{ number_format($figures['owed']) }}</em></li>
        </ul>
      </div>
    </section>

    {{-- One series each, so neither needs a legend: the title names it. --}}
    <section class="card at-kinds">
      <h3>Permits by type of application
        <button type="button" class="expand" data-chart="oscKinds"
                title="Full view" aria-label="Open this chart in full view">&#x2922;</button></h3>
      <div class="plot"><canvas id="oscKinds"
        aria-label="Permits Approved, by kind of application"></canvas></div>
    </section>

    <section class="card at-district">
      <h3>By district
        <span class="h3-right"><small>current</small>
          <button type="button" class="expand" data-chart="oscDistricts"
                  title="Full view" aria-label="Open this chart in full view">&#x2922;</button>
        </span></h3>
      <div class="plot"><canvas id="oscDistricts"
        aria-label="Parcels carrying a fine owed or a fault awaiting a letter, by district"></canvas></div>
    </section>

  </div>

  {{-- Full view. One dialog serving all five charts: the one that was
       asked for is rebuilt in it from the same configuration the small
       one was drawn with, so a chart read large is the same chart and
       not a second definition of it. --}}
  <div class="zoom" id="osc-zoom" hidden>
    <div class="zoom-box" role="dialog" aria-modal="true" aria-labelledby="osc-zoom-title">
      <div class="zoom-head">
        <h3 id="osc-zoom-title"></h3>
        <button type="button" class="zoom-close" id="osc-zoom-close"
                aria-label="Close full view">&times;</button>
      </div>
      <div class="zoom-plot"><canvas id="osc-zoom-canvas"></canvas></div>
    </div>
  </div>
</div>

@endsection

@push('styles')
{{-- Inter, for the same reason the executive dashboard wears it: this
     page is almost entirely numbers, the face was drawn for screen
     interfaces, and its figures are the same width as each other, which
     is what makes a column of them line up. Montserrat was here before
     and is the City's heading face; it is a display face, and at eleven
     pixels in a tile caption it reads as decoration. --}}
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  /* ==========================================================
     The One Stop Center dashboard.

     Skinned as the executive dashboard is skinned, because the two
     screens are read the same way and by some of the same people: the
     Chief Inspector and the Senior Inspector now open both. Two
     dashboards in one platform that answer at a glance should not need
     a reader to change how they look at a screen between them.

     What is taken from it, and what is not.

     TAKEN. Inter throughout, including the figures and the small print.
     The ArcGIS light skin: white panels on a light neutral ground one
     clear step down, so a panel's edge is read as an edge without a
     shadow under it; near-black text and solid black figures; the
     City's green at a weight white type can actually sit on. The
     header, which the app's own topbar becomes rather than a second
     bar stacked beneath it. The indicator tiles, caption above and the
     figure large underneath. And the map's chrome - square symbol
     buttons standing on the map itself, and Leaflet's own controls
     retuned to match them.

     NOT TAKEN. The executive dashboard's one-screen flex grid, which
     subtracts a measured chrome height from the viewport. This page
     carries a search band and a tab strip that page does not, so the
     measurement would be a different one and a wrong guess at it
     clips a chart rather than scrolling it. The plot clamp below has
     been doing that job here and goes on doing it.

     All of it scoped to this page by living in its own pushed block -
     no other screen moves with it.
     ========================================================== */

  body{
    --esri-page:#e8ebe9; --esri-el:#ffffff; --esri-line:#ccd3cf;
    --esri-text:#141916; --esri-green:#2E7D32; --esri-greenDark:#1B5E20;

    /* The figures. Solid black, and only ever on a number - a label in
       black too would leave nothing for the number to stand out
       against. */
    --esri-figure:#000000;
    --esri-tint:#e7f1e8; --esri-tintOn:#d6e8d8;

    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;

    --ink:var(--esri-text); --body-text:#3a423e; --tertiary:#5b645f;
    --canvas:#eef0ee; --white:var(--esri-el); --border:var(--esri-line);

    --topbar-h:48px;

    background:var(--esri-page);
    /* Inter's text figures are proportional; a dashboard needs the
       tabular set, or a column of numbers steps left and right by a
       pixel a row and stops reading as a column. */
    font-variant-numeric:tabular-nums;
    -webkit-font-smoothing:antialiased;
  }
  .content{background:var(--esri-page)}

  /* ═══════ Header ═══════
     White on green, title and subtitle on one line. The menu toggle
     stays, so the sidebar - and every other screen - is one click
     away. --topbar-h drives the sidebar's own offset, so setting it
     above keeps the two in step. */
  .topbar{background:var(--esri-green);padding:0 14px;box-shadow:none;border-bottom:0}
  .topbar .brand>div{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
  .topbar .brand h1{font-size:16px;font-weight:700;letter-spacing:0;color:#fff}
  .topbar .brand p{font-size:11.5px;font-weight:600;letter-spacing:.6px;
                   color:rgb(255 255 255 / 88%)}
  .topbar .mark{width:26px;height:26px;background:rgb(255 255 255 / 20%);font-size:10px}
  .topbar .mark-img{width:28px;height:28px}
  .menu-toggle{border-color:rgb(255 255 255 / 55%);color:#fff;padding:6px 10px}
  .menu-toggle:hover{background:rgb(255 255 255 / 18%);color:#fff}
  .menu-toggle .bars i{background:#fff}

  .dash{font-family:var(--f-head);
        /* Tighter than the platform's own --gap. A dashboard is read
           across rather than down, and every pixel between two panels
           is a pixel not spent on the picture inside them. */
        --d-gap:8px;
        /* The two chart rows divide what is left of the window once the
           head, the tab band, the filters and the six figures have had
           theirs - about 548px of chrome on this page. So the charts
           shrink onto a 1366x768 laptop and grow into a large screen,
           instead of being a fixed height that fits one and scrolls off
           the other. The floor keeps a chart readable; the ceiling stops
           a tall screen giving half of itself to one panel. */
        --d-plot:clamp(104px, calc((100vh - 548px) / 2), 190px)}
  .dash *{font-family:inherit}

  .dash-head{display:flex;justify-content:space-between;align-items:center;
             gap:var(--d-gap);flex-wrap:wrap;margin-bottom:var(--d-gap)}
  .dash-head h2{font-size:18px;font-weight:700;line-height:1.1;letter-spacing:0;
                color:var(--esri-text)}

  /* The filter bar and the tab band are the layout's own; here they are
     outlined rather than shadowed, like every other panel on the
     page. */
  .dash .fbar{padding:6px 11px;margin-bottom:var(--d-gap);
              background:var(--esri-el);border:1px solid var(--esri-line);box-shadow:none}
  .dash .fb-group label{margin-bottom:3px}

  /* ---------- The six figures ---------- */
  .kpis{display:grid;gap:var(--d-gap);margin-bottom:var(--d-gap);
        grid-template-columns:repeat(5,1fr)}
  @media(max-width:1200px){.kpis{grid-template-columns:repeat(3,1fr)}}
  @media(max-width:640px){.kpis{grid-template-columns:repeat(2,1fr)}}

  /* The executive dashboard's indicator widget: its caption at the top,
     the figure itself large and centred underneath, and a line of
     context below that.

     The caption reads as a sentence rather than in small capitals, and
     the figure is plain black rather than a band colour - the colour on
     both of these screens is kept for the map, the rings and the
     category bars, so that where a colour does appear it means
     something. The tone survives as a 3px rule along the top, which is
     how a reader sees at a glance that something needs doing without
     the figure itself shouting. */
  .kpi{display:flex;flex-direction:column;background:var(--esri-el);
       border:1px solid var(--esri-line);border-top:3px solid var(--esri-green);
       box-shadow:none;padding:7px 12px 10px;text-decoration:none;min-width:0;
       transition:background .15s}
  .kpi:hover{background:var(--esri-tint)}
  .kpi:focus-visible{outline:2px solid var(--esri-greenDark);outline-offset:1px}
  .kpi span{display:block;order:-1;font-size:clamp(11.5px,0.95vw,14px);font-weight:700;
            letter-spacing:0;text-transform:none;color:var(--esri-text);
            margin:0;line-height:1.25;
            overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  /* Heavier and tighter than the reference drew it: at 40px, Inter's
     semibold on white read as grey from a metre away, which is the
     distance a dashboard is actually looked at from. */
  .kpi b{display:block;font-size:clamp(26px,2.4vw,38px);font-weight:800;
         letter-spacing:-1px;line-height:1.05;margin:4px 0 1px;
         color:var(--esri-figure);font-variant-numeric:tabular-nums}
  .kpi small{display:block;font-size:10.5px;color:var(--tertiary);
             overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

  /* Three tones and no more. Good, worth watching, needs doing. */
  .kpi-plain{border-top-color:var(--esri-green)}
  .kpi-good{border-top-color:var(--green)}
  .kpi-warn{border-top-color:var(--warning)}
  .kpi-bad{border-top-color:var(--red)}

  /* ---------- The charts ---------- */
  /* Three columns, two rows. The middle one is widest because the map
     and the trend both need width; the bars and the rings read fine
     narrow. Each panel says where it stands rather than how many
     columns it spans, so the arrangement can be read off this block
     without counting. */
  .dash-grid{display:grid;gap:var(--d-gap);grid-template-columns:3fr 6fr 3fr}
  /* Outlined, not shadowed: the ground behind a panel is already a
     clear step darker than the panel, so the edge is read as an edge
     and a shadow under it is one effect too many. */
  .card{background:var(--esri-el);border:1px solid var(--esri-line);box-shadow:none;
        padding:8px 11px 9px;min-width:0;display:flex;flex-direction:column}

  .at-kinds   {grid-column:1;grid-row:1}
  .at-district{grid-column:1;grid-row:2}
  .at-map     {grid-column:2;grid-row:1}
  .at-trend   {grid-column:2;grid-row:2}
  .at-outcome {grid-column:3;grid-row:1}
  .at-answer  {grid-column:3;grid-row:2}

  /* Narrower than three columns can carry: the placement is dropped
     and the panels fall back to the order they are written in - map,
     trend, the rings, the bars. */
  @media(max-width:1200px){
    .dash-grid{grid-template-columns:1fr 1fr}
    .dash-grid>.card{grid-column:auto;grid-row:auto}
    .at-map,.at-trend{grid-column:span 2}
  }
  @media(max-width:760px){
    .dash-grid{grid-template-columns:1fr}
    .at-map,.at-trend{grid-column:auto}
  }

  /* Each panel's own caption, in the same weight and size the
     indicator tiles wear - so a panel heading and a tile caption read
     as the same kind of label rather than two. */
  .card h3{font-size:13.5px;font-weight:700;letter-spacing:0;color:var(--esri-text);
           margin-bottom:6px;display:flex;justify-content:space-between;
           align-items:baseline;gap:8px}
  .card h3 small{font-size:10px;font-weight:600;letter-spacing:.5px;
                 text-transform:uppercase;color:var(--tertiary)}

  .plot{position:relative;height:var(--d-plot)}

  /* Leaflet needs a sized box before it will lay a tile. */
  .plot-map{overflow:hidden}
  .plot-map>div{position:absolute;inset:0}
  .map-empty{display:flex;flex-direction:column;align-items:center;justify-content:center;
             gap:3px;background:var(--canvas);text-align:center;padding:0 12px}
  .map-empty b{font-size:12px;font-weight:700;color:var(--ink)}
  .map-empty span{font-size:10.5px;color:var(--tertiary);line-height:1.4;max-width:34ch}
  .map-key{margin-top:6px}
  .sw-blue{background:var(--blue)}

  /* The platform's own popup styling is sized for the Overview map,
     which is a page rather than a panel. */
  .plot-map .leaflet-popup-content{margin:9px 11px;font-size:11px}
  .plot-map .leaflet-popup-content b{font-size:12px}
  .plot-map .leaflet-container{font-family:var(--f-head)}

  /* ---------- The map's own chrome ----------
     Square symbol buttons standing on the map, in one stack so the
     group reads as a set rather than as strays, with Leaflet's own
     controls squared off to match them. The executive dashboard's
     arrangement, at the size this panel can afford: 28px where that
     page uses 30, because here the map is a panel in a grid rather
     than four fifths of a column. */
  .map-btns{position:absolute;top:7px;right:7px;z-index:450;
            display:flex;flex-direction:column;background:var(--esri-el);
            border:1px solid var(--esri-line);box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  .map-btns button{width:28px;height:28px;display:flex;align-items:center;justify-content:center;
                   padding:0;border:0;background:none;cursor:pointer;color:var(--esri-text);
                   transition:background .15s,color .15s}
  .map-btns button+button{border-top:1px solid var(--esri-line)}
  .map-btns button svg{width:14px;height:14px;fill:currentColor;display:block}
  .map-btns button:hover{background:var(--esri-tint);color:var(--esri-greenDark)}
  /* Three states the locate button actually reaches: asking, refused,
     and found. Said on the button rather than in an alert, because the
     reader's question is about the button they just pressed. */
  .map-btns button.busy{background:var(--esri-tint);color:var(--esri-greenDark);opacity:.7}
  .map-btns button.failed{background:#f8e3e7;color:#8E1B2F}
  .map-btns button:disabled{opacity:.45;cursor:not-allowed}

  #oscMap .leaflet-control-layers{background:var(--esri-el);border:1px solid var(--esri-line);
                                  border-radius:0;box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  #oscMap .leaflet-control-layers-toggle{width:26px;height:26px;background-size:16px 16px}
  #oscMap .leaflet-bar{border:1px solid var(--esri-line);border-radius:0;
                       box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  #oscMap .leaflet-bar a{border-radius:0;color:var(--esri-text);background:var(--esri-el);
                         width:26px;height:26px;line-height:26px}
  #oscMap .leaflet-bar a:hover{background:var(--esri-tint);color:var(--esri-greenDark)}

  .dash-hint{font-size:10.5px;color:var(--tertiary);letter-spacing:.3px;
             margin:-2px 0 var(--d-gap)}

  /* ---------- A ring, and the key that names its parts ---------- */
  /* The ring above its key, not beside it.

     Side by side, the key was squeezed between a canvas Chart.js sizes
     for itself and the card's edge, and the labels ellipsised to "C."
     and "I..." or spilled past the border depending on the window. A
     column cannot be squeezed: the ring takes the width it is given and
     the key wraps underneath it. */
  /* Centred in whatever height the row settles on, so a ring card
     beside a taller chart does not sit with its figure at the top and
     a hand's width of nothing beneath it. */
  .ring{flex:1;display:flex;flex-direction:column;align-items:center;
        justify-content:center;gap:8px}
  /* Sized off the same budget as the other plots, so the rings shrink
     with them rather than forcing their row to stay tall. */
  .plot-ring{flex:none;
             width:clamp(76px, calc(var(--d-plot) - 30px), 112px);
             height:clamp(76px, calc(var(--d-plot) - 30px), 112px)}

  /* The figure inside the ring. Drawn in HTML rather than on the canvas
     so it is selectable, scales with the page, and is read aloud. */
  .ring-mid{position:absolute;inset:0;display:flex;flex-direction:column;
            align-items:center;justify-content:center;pointer-events:none}
  /* Both sized to the hole and not to the card, and the hole shrinks
     with the window: at the floor the word used to run out over the
     ring itself and read "COMPLIAN". */
  .ring-mid b{font-size:clamp(15px,2.2vh,19px);font-weight:800;color:var(--ink);
              line-height:1;letter-spacing:-.5px;font-variant-numeric:tabular-nums}
  .ring-mid span{font-size:7.5px;font-weight:700;letter-spacing:0;
                 text-transform:uppercase;color:var(--tertiary);margin-top:2px;
                 white-space:nowrap}

  /* Every segment named and counted. A key that cannot be read is a
     chart carrying its meaning in colour alone, which is the one thing
     the hatch exists to prevent. */
  .key{list-style:none;display:flex;flex-wrap:wrap;justify-content:center;
       gap:4px 12px;width:100%}
  .key li{display:flex;align-items:center;gap:5px}
  .key span{font-size:10.5px;line-height:1.3;color:var(--body-text)}
  .key em{font-style:normal;font-size:11.5px;font-weight:700;color:var(--ink);
          font-variant-numeric:tabular-nums}
  .sw{width:9px;height:9px;display:block}
  .sw-good{background:var(--green)}
  /* The same hatch the ring itself is drawn with, so the key and the
     chart are unmistakably the same thing. */
  .sw-bad{background:var(--red);
          background-image:repeating-linear-gradient(135deg,
            rgb(255 255 255 / 45%) 0 2px, transparent 2px 4px)}
  /* Read and signed off deciding nothing: not a finding, so not a
     colour that reads as one. */
  .sw-idle{background:#9AA7B4}

  /* ---------- Full view ---------- */
  .h3-right{display:flex;align-items:center;gap:7px}
  .expand{margin-left:auto;flex-shrink:0;width:21px;height:21px;padding:0;
          border:1px solid var(--border);background:var(--white);cursor:pointer;
          color:var(--tertiary);font-size:12px;line-height:1;
          display:flex;align-items:center;justify-content:center}
  .h3-right .expand{margin-left:0}
  .expand:hover{border-color:var(--primary);color:var(--blue);background:var(--canvas)}
  .expand:focus-visible{outline:2px solid var(--primary);outline-offset:1px}

  .zoom{position:fixed;inset:0;z-index:900;background:rgb(23 33 43 / 62%);
        display:flex;align-items:center;justify-content:center;padding:24px}
  .zoom[hidden]{display:none}
  .zoom-box{background:var(--white);box-shadow:var(--shadow);width:min(1100px,96vw);
            max-height:92vh;display:flex;flex-direction:column;padding:14px 18px 18px}
  .zoom-head{display:flex;align-items:center;justify-content:space-between;
             gap:12px;margin-bottom:10px}
  .zoom-head h3{font-size:15px;font-weight:700;color:var(--ink);margin:0}
  .zoom-close{width:30px;height:30px;border:1px solid var(--border);background:var(--white);
              cursor:pointer;font-size:19px;line-height:1;color:var(--tertiary)}
  .zoom-close:hover{border-color:var(--red);color:var(--red)}
  .zoom-close:focus-visible{outline:2px solid var(--primary);outline-offset:1px}
  /* Tall enough to be worth opening, and bounded so the dialog itself
     never grows past the window. */
  .zoom-plot{position:relative;flex:1;min-height:0;height:min(64vh,560px)}

  @media print{
    .dash-head .btn,.expand,.zoom{display:none!important}
    .card{break-inside:avoid}
  }
</style>
@endpush

@push('scripts')
<script>
/* ==========================================================
   The dashboard's four charts.

   Chart.js is loaded undeferred at the end of the layout's body and its
   defaults - Montserrat, the grid colour, the tooltip - are set there.
   Nothing is restated here but the data, the two colours and the hatch.

   The colours were checked rather than chosen. #0F5C8C against #00843D
   separates at dE 18.6 under deuteranopia and 20.0 under normal vision,
   well clear of the floor, and both lines are named in the legend so
   identity never rests on colour alone. Green against red is the one
   pair a red-green reader cannot separate at all, so wherever the two
   meet - both rings - the red half is drawn in a hatch as well, and
   every segment is named and counted in the key beside it.
   ========================================================== */
(function () {
  if (!window.Chart) return;

  var BLUE  = '#0F5C8C';
  var GREEN = '#00843D';
  var RED   = '#C0362C';
  var IDLE  = '#9AA7B4';
  var GRID  = '#E8EDF2';

  /* A diagonal hatch in the given colour, as a canvas pattern. This is
     the secondary encoding that lets red sit beside green at all. */
  function hatch(colour) {
    var tile = document.createElement('canvas');
    tile.width = tile.height = 8;
    var t = tile.getContext('2d');
    t.fillStyle = colour;
    t.fillRect(0, 0, 8, 8);
    t.strokeStyle = 'rgba(255,255,255,0.5)';
    t.lineWidth = 2;
    t.beginPath();
    t.moveTo(0, 8); t.lineTo(8, 0);
    t.moveTo(-2, 2); t.lineTo(2, -2);
    t.moveTo(6, 10); t.lineTo(10, 6);
    t.stroke();
    return t.createPattern(tile, 'repeat');
  }

  var RED_HATCH = hatch(RED);

  /* Every chart's configuration, kept by canvas id so the full view can
     rebuild the same chart at a larger size. Keeping the configuration
     rather than the Chart instance matters: one canvas cannot be drawn
     in two places, and a second definition written for the dialog is a
     second definition to keep in step. */
  var CONFIGS = {};

  /* Where a click on each chart's nth element goes. */
  var DRILL = @json($drill);

  /* Every chart is clickable: a click on a bar, a slice or a month
     opens the rows behind it, narrowed exactly as the dashboard is.
     The cursor says so on the way in, because a chart that is clickable
     and does not look it is a chart nobody clicks. */
  function clickable(key) {
    return {
      onHover: function (event, elements, chart) {
        chart.canvas.style.cursor = elements.length ? 'pointer' : 'default';
      },
      onClick: function (event, elements) {
        if (! elements.length) return;

        var urls = DRILL[key] || [];
        var url  = urls[elements[0].index];

        if (url) window.location.href = url;
      },
    };
  }

  function draw(id, config) {
    var el = document.getElementById(id);
    if (!el) return;

    CONFIGS[id] = config;
    new Chart(el, config);
  }

  /* ---------- Issued against reviewed ---------- */
  var trendEl = document.getElementById('oscTrend');
  if (trendEl) {
    var fill = trendEl.getContext('2d').createLinearGradient(0, 0, 0, 200);
    fill.addColorStop(0, 'rgba(15,92,140,0.16)');
    fill.addColorStop(1, 'rgba(15,92,140,0)');

    draw('oscTrend', {
      type: 'line',
      data: {
        labels: @json($trend['labels']),
        datasets: [
          {
            label: 'Permits issued',
            data: @json($trend['permits']),
            borderColor: BLUE, backgroundColor: fill, fill: true,
            borderWidth: 2, pointRadius: 0, pointHoverRadius: 5,
            pointBackgroundColor: BLUE, pointBorderColor: '#fff', pointBorderWidth: 2,
            tension: 0.35,
          },
          {
            label: 'Desk reviews completed',
            data: @json($trend['reviews']),
            borderColor: GREEN, backgroundColor: GREEN, fill: false,
            borderWidth: 2, pointRadius: 0, pointHoverRadius: 5,
            pointBackgroundColor: GREEN, pointBorderColor: '#fff', pointBorderWidth: 2,
            borderDash: [5, 3], tension: 0.35,
          },
        ],
      },
      options: Object.assign(clickable('trend'), {
        responsive: true, maintainAspectRatio: false,
        /* One crosshair reading both series at the hovered month,
           rather than whichever line the cursor happened to land on.
           It is also what makes the whole column clickable rather than
           the two-pixel point on the line. */
        interaction: { mode: 'index', intersect: false },
        layout: { padding: { top: 4 } },
        plugins: {
          legend: {
            position: 'bottom',
            labels: { boxWidth: 8, boxHeight: 8, padding: 10, font: { size: 10.5 } },
          },
        },
        scales: {
          y: {
            beginAtZero: true, border: { display: false },
            ticks: { precision: 0, font: { size: 10 }, maxTicksLimit: 5 },
            grid: { color: GRID },
          },
          x: {
            border: { display: false },
            grid: { display: false },
            ticks: { font: { size: 10 }, maxRotation: 0, autoSkipPadding: 8 },
          },
        },
      }),
    });
  }

  /* ---------- The two rings ----------
     Cut thin and opened at the top: a ring reads as a proportion, and
     the figure in the middle says which proportion without anybody
     having to estimate an angle. */
  function ring(id, key, labels, values, colours) {
    var total = values.reduce(function (a, b) { return a + b; }, 0);

    draw(id, {
      type: 'doughnut',
      data: {
        labels: labels,
        datasets: [{
          data: total ? values : [1],
          backgroundColor: total ? colours : ['#EDF1F5'],
          /* A 2px ring of the surface between segments, so two fills
             never touch and the boundary is never a colour judgement. */
          borderColor: '#fff', borderWidth: 2, hoverOffset: 4,
        }],
      },
      options: Object.assign(clickable(key), {
        responsive: true, maintainAspectRatio: false,
        cutout: '76%',
        plugins: {
          legend: { display: false },
          tooltip: {
            enabled: !!total,
            callbacks: {
              label: function (c) {
                var pct = total ? Math.round(c.parsed / total * 100) : 0;
                return ' ' + c.label + ': ' + c.parsed + ' (' + pct + '%)';
              },
            },
          },
        },
      }),
    });
  }

  ring('oscOutcome', 'outcome',
    ['Compliant', 'Incompliant', 'Not decided'],
    [{{ (int) $outcomes['compliant'] }}, {{ (int) $outcomes['incompliant'] }},
     {{ (int) $outcomes['undecided'] }}],
    [GREEN, RED_HATCH, IDLE]);

  ring('oscAnswer', 'answer',
    ['Answered', 'Still to answer'],
    [{{ (int) $answered }}, {{ (int) $figures['owed'] }}],
    [GREEN, RED_HATCH]);

  /* ---------- The two bar charts ----------
     Horizontal, because the categories have long names and a rotated
     label is a label nobody reads. One series each, so no legend. */
  function bars(id, key, labels, values, colour) {
    draw(id, {
      type: 'bar',
      data: {
        labels: labels,
        datasets: [{
          data: values,
          backgroundColor: colour,
          /* The data end rounded, the baseline end square: a bar is
             anchored to its axis and should not look as though it
             floats. */
          borderRadius: { topLeft: 0, bottomLeft: 0, topRight: 3, bottomRight: 3 },
          borderSkipped: false,
          barPercentage: 0.78, categoryPercentage: 0.84,
        }],
      },
      options: Object.assign(clickable(key), {
        indexAxis: 'y',
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
          x: {
            beginAtZero: true, border: { display: false },
            ticks: { precision: 0, font: { size: 10 }, maxTicksLimit: 5 },
            grid: { color: GRID },
          },
          y: {
            border: { display: false }, grid: { display: false },
            /* Chart.js measures the label gutter when it lays the
               chart out, which is before Montserrat has finished
               loading - so it measures the fallback face, reserves
               what that needed, and the wider real face then runs off
               the left edge: "Refurbishment" rendered as
               "efurbishment", "Nyarugenge" as "yarugenge".

               Padded rather than capped. An earlier attempt clamped
               the gutter to 45% of the panel, which fixed the wide
               window and made the narrow one worse: the clamp was
               cutting below what the labels needed. The ceiling here
               is loose enough never to bite in practice and only
               guards against a pathological label eating the whole
               panel; the real limit on length is the truncation
               below. */
            afterFit: function (scale) {
              scale.width = Math.min(
                Math.max(scale.width + 12, 96),
                scale.chart.width * 0.55
              );
            },
            ticks: {
              font: { size: 10 },
              /* Every category, always. Left to autoSkip, a short panel
                 dropped three of the seven kinds and the chart quietly
                 described a register it was not showing. */
              autoSkip: false,
              /* A seven-word permit name is cut to what the panel can
                 actually hold, and the narrower the panel the shorter
                 the cut. Measured against the chart's own width rather
                 than fixed at one length: in the left-hand column a
                 twenty-five character label ran out past the canvas and
                 lost its first letter, so "Refurbishment" read as
                 "efurbishment" and "Nyarugenge" as "yarugenge".

                 Opened in full view the same chart has room for the
                 whole name and cuts nothing, and the tooltip carries it
                 whole at every size. */
              /* One line, cut to a length the panel can hold.

                 Twenty-four characters and not seventeen, because
                 "Refurbishment - with structural alteration" and
                 "Refurbishment - without structural alteration" are
                 the same string for the first seventeen: cut shorter,
                 two different kinds of permit read as one row
                 repeated. Wrapping them onto two lines was tried and
                 is worse - seven categories at two lines each overlap
                 in a panel this short.

                 Full view has room for the whole name and cuts
                 nothing, and the tooltip carries it whole at every
                 size. */
              callback: function (v) {
                var text = this.getLabelForValue(v);

                if (this.chart.width > 640 || text.length <= 24) return text;

                return text.slice(0, 23) + '…';
              },
            },
          },
        },
      }),
    });
  }

  bars('oscKinds', 'kinds',
       @json($byKind->pluck('label')), @json($byKind->pluck('n')), BLUE);
  /* Solid, not hatched. The hatch is there to separate red from green
     where the two meet; one series has nothing to be told apart from,
     and a hatch on every bar is noise. */
  bars('oscDistricts', 'districts',
       @json($byDistrict->pluck('district')),
       @json($byDistrict->pluck('n')),
       RED);

  /* ---------- Where they are ----------
     Leaflet and the City's basemaps are loaded by the layout for every
     screen in the platform, so this only has to place the pins. A
     circle marker rather than a pin graphic: at this size a teardrop is
     mostly point and the thing a reader is judging is where the colour
     clusters. */
  (function () {
    var holder = document.getElementById('oscMap');
    if (! holder || ! window.L) return;

    var points = @json($map['points']);
    if (! points.length) return;

    var map = L.map(holder, {
      zoomControl: true,
      /* The panel is small and sits inside a scrolling page: a wheel
         that zoomed the map would steal the page's scroll. Ctrl and the
         wheel still zooms, and so do the buttons. */
      scrollWheelZoom: false,
      attributionControl: false,
    });

    if (window.CoK && CoK.addBasemaps) {
      CoK.addBasemaps(map, 'Gray');
    } else {
      L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Light_Gray_Base/MapServer/tile/{z}/{y}/{x}',
        { maxZoom: 16 }).addTo(map);
    }

    var TONE = { issue: '#C0362C', permit: '#0F5C8C' };

    var bounds = [];

    points.forEach(function (p) {
      bounds.push([p.lat, p.lng]);

      var marker = L.circleMarker([p.lat, p.lng], {
        radius: p.kind === 'issue' ? 6 : 4.5,
        color: '#fff',
        weight: 1.5,
        fillColor: TONE[p.kind] || TONE.permit,
        fillOpacity: p.kind === 'issue' ? 0.92 : 0.75,
      }).addTo(map);

      /* The parcel's own page, which is where every other figure on
         this dashboard eventually goes too. */
      var url = @json(route('osc.upi', ['upi' => '__UPI__'])).replace(
        '__UPI__', encodeURI(p.upi)
      );

      marker.bindPopup(
        '<b>' + (p.name || p.upi) + '</b>' +
        (p.owner ? p.owner + '<br>' : '') +
        (p.where ? p.where + '<br>' : '') +
        '<a href="' + url + '">' + p.upi + '</a>'
      );

      marker.on('click', function () { marker.openPopup(); });
    });

    var home = function () { map.fitBounds(bounds, { padding: [18, 18], maxZoom: 15 }); };
    home();

    /* ---- The two buttons standing on the map ----
       Home puts the whole scope back, which is the way out of any
       amount of panning and zooming. Locate answers "where am I in
       this", which at a counter is how an officer orients a parcel
       number against the city. */
    var btnHome   = document.getElementById('osc-map-home');
    var btnLocate = document.getElementById('osc-map-locate');

    if (btnHome) btnHome.addEventListener('click', home);

    if (btnLocate) {
      /* Geolocation is refused outright on an insecure origin, and the
         button would otherwise look broken. Said on the button itself,
         where the reader is looking. */
      if (! navigator.geolocation || ! window.isSecureContext) {
        btnLocate.disabled = true;
        btnLocate.title = 'Your location needs a secure (https) connection';
      } else {
        var mark = null;

        btnLocate.addEventListener('click', function () {
          btnLocate.classList.remove('failed');
          btnLocate.classList.add('busy');

          navigator.geolocation.getCurrentPosition(function (pos) {
            btnLocate.classList.remove('busy');

            var here = [pos.coords.latitude, pos.coords.longitude];

            if (mark) map.removeLayer(mark);

            mark = L.circleMarker(here, {
              radius: 6, color: '#fff', weight: 2,
              fillColor: '#1B5E20', fillOpacity: 0.95,
            }).addTo(map).bindPopup('You are here').openPopup();

            map.setView(here, 15);
          }, function () {
            btnLocate.classList.remove('busy');
            btnLocate.classList.add('failed');
            btnLocate.title = 'Your browser would not give your location';
          }, { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 });
        });
      }
    }

    /* A map laid out while its panel was still being sized draws its
       tiles against the wrong box. One nudge once the grid has
       settled. */
    setTimeout(function () { map.invalidateSize(); }, 120);

    /* And again whenever the panel itself changes size - the plot
       height is a vh clamp, so a resized window resizes the map. */
    if (window.ResizeObserver) {
      new ResizeObserver(function () { map.invalidateSize(); }).observe(holder);
    }
  })();

  /* ---------- Full view ----------
     Any chart, large, in one dialog. The chart is rebuilt from the
     configuration it was first drawn with - a canvas cannot be in two
     places - and torn down on close so a second opening starts clean
     rather than stacking instances on one element. */
  (function () {
    var box    = document.getElementById('osc-zoom');
    var canvas = document.getElementById('osc-zoom-canvas');
    var title  = document.getElementById('osc-zoom-title');
    var close  = document.getElementById('osc-zoom-close');
    if (!box || !canvas || !title || !close) return;

    var open = null;      // the Chart drawn in the dialog
    var opener = null;    // the button that opened it, to return focus to

    function shut() {
      if (open) { open.destroy(); open = null; }
      box.hidden = true;
      document.body.style.overflow = '';
      if (opener) { opener.focus(); opener = null; }
    }

    function show(button) {
      var id  = button.dataset.chart;
      var cfg = CONFIGS[id];
      if (!cfg) return;

      /* The card's own heading, without the controls inside it - read
         off a copy with the button taken out, or the title carries the
         expand glyph into the dialog. */
      var head = button.closest('h3');
      var label = '';

      if (head) {
        var copy = head.cloneNode(true);
        copy.querySelectorAll('.expand').forEach(function (b) { b.remove(); });
        label = copy.textContent.replace(/\s+/g, ' ').trim();
      }

      title.textContent = label;

      opener = button;
      box.hidden = false;
      /* The page behind must not scroll under the dialog. */
      document.body.style.overflow = 'hidden';

      open = new Chart(canvas, cfg);
      close.focus();
    }

    document.querySelectorAll('.expand').forEach(function (b) {
      b.addEventListener('click', function () { show(b); });
    });

    close.addEventListener('click', shut);
    /* The backdrop closes it; the dialog itself does not. */
    box.addEventListener('click', function (e) { if (e.target === box) shut(); });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !box.hidden) shut();
    });
  })();
})();
</script>
@endpush
