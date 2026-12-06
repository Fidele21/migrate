@extends('layouts.app')
@section('title', 'OSC Portal')

@section('content')

{{--
  The One Stop Center at a glance, on one screen.

  Built on the executive dashboard's own parts rather than in imitation
  of them: the skin, the panels, the map's chrome, the full-view frame
  and the chart palette are all shared partials, included by both pages.
  See dashboard/partials/ops-skin.blade.php. The two screens are read
  the same way and by some of the same people - the Chief Inspector and
  the Senior Inspector open both - and a reader should not have to change
  how they look at a screen between them.

  The layout is that page's: five indicators across the top, then the
  map taking most of the width and height beneath them, with the issues
  bar chart beside it and the trend under it, and the two rings in a
  column on the right. The map is the biggest thing on the page because
  it is the only panel worth more the bigger it is.

  It fits in the window. The grid takes what is left under the two
  strips of chrome and no more, measured rather than calculated - this
  page carries a tab band and a filter bar that the executive dashboard
  does not, and a guess at their height clips a chart instead of
  scrolling it. Below a floor the page scrolls, because a window can be
  shorter than four charts can usefully shrink to.

  The map plots desk reviews and nothing else, coloured by what each
  one found, in the same three words the review list is counted by. The
  issue register answers "what is outstanding" in a list that can be
  worked down; what a map adds is where the Unit's findings are
  falling, and a street of refused files is a thing a reader sees on a
  map and cannot see in a register.

  Four panels and not five. "Permits by type of application" was one,
  and what it answered - what the work is made of - the office does not
  ask at this screen; the permit register answers it one tab away, by
  the same kind, under the same narrowing. Taking it out is what gave
  the trend a home under the map and the two rings half a column each.

  Nothing on the page explains itself in a sentence. A figure with a
  label and a chart with a title are the whole of the writing: the
  reader is an officer at a counter, and every line of prose above a
  number is a line between them and it.
--}}

@php
  $carry = array_filter($filters);

  $answered = max(0, $figures['incompliant'] - $figures['owed']);

  /* The ring's own total, both segments, so the figure in the middle
     is a share of the ring the reader is looking at. */
  $reviewed  = array_sum($outcomes);
  $clearPct  = $reviewed ? round($outcomes['compliant'] / $reviewed * 100) : null;
  $answerPct = $figures['incompliant'] ? round($answered / $figures['incompliant'] * 100) : null;

  /* Where a click on each chart goes, built here where the route helper
     lives. Every one carries the narrowing in force, so clicking "Fence
     Permit" on a dashboard already narrowed to Gasabo opens the fence
     permits in Gasabo and not the city's. */
  $drill = [
      'trend' => collect($trend['labels'])->map(function ($label) use ($carry) {
          $month = \Illuminate\Support\Carbon::createFromFormat('M y', $label)->startOfMonth();

          return route('osc.permits', $carry + [
              'from' => $month->toDateString(),
              'to'   => $month->copy()->endOfMonth()->toDateString(),
          ]);
      })->all(),

      'districts' => $byDistrict->map(fn ($row) => route('osc.issues',
          $carry + ['district' => $row['district']]))->all(),

      'outcome' => [
          /* Compliant reviews have no list of their own any more - see
             OscRegister::incompliant() - so that slice goes to the
             register unfiltered rather than to a standing that no
             longer exists. */
          route('osc.reviews', $carry),
          route('osc.reviews', $carry + ['standing' => 'owed']),
      ],

      'answer' => [
          /* Likewise: "answered" split into revoked/modified and is no
             longer one standing a link can point at. */
          route('osc.reviews', $carry),
          route('osc.reviews', $carry + ['standing' => 'owed']),
      ],
  ];

  $kpis = [
      /* The whole of incompliant - the register's own default tab now
         that it no longer carries compliant reviews too - not just the
         "owed" slice of it. */
      ['n' => $figures['incompliant'], 'label' => 'Incompliant Desk Review',
       'tone' => $figures['incompliant'] ? 'warn' : 'good',
       'url' => route('osc.reviews', $carry)],

      ['n' => $figures['owed'], 'label' => 'Pending',
       'tone' => $figures['owed'] ? 'bad' : 'good',
       'url' => route('osc.reviews', $carry + ['standing' => 'owed'])],

      ['n' => $figures['revoked'], 'label' => 'Canceled Permit', 'tone' => '',
       'url' => route('osc.reviews', $carry + ['standing' => 'revoked'])],

      ['n' => $figures['modified'], 'label' => 'Modification Permit', 'tone' => '',
       'url' => route('osc.reviews', $carry + ['standing' => 'modified'])],

      ['n' => $figures['issues'], 'label' => 'Parcels with an issue',
       'tone' => $figures['issues'] ? 'bad' : 'good',
       'url' => route('osc.issues', $carry)],
  ];
@endphp

<div class="osc-ops">

  @include('osc.partials.find')

  @include('osc.partials.filters', [
      'reset'      => route('osc.index'),
      'kinds'      => $kinds,
      'categories' => $categories,
      'zonings'    => $zonings,
      'dates'      => true,
  ])

  <div class="ops-grid" id="osc-grid">
    <div class="ops-left">

      {{-- Every tile opens the rows behind it. A figure nobody can get
           underneath is a figure nobody can act on. --}}
      <div class="ops-indicators">
        @foreach($kpis as $k)
          <a class="stat tone-{{ $k['tone'] ?: 'plain' }}" href="{{ $k['url'] }}">
            <b>{{ number_format($k['n']) }}</b>
            <span>{{ $k['label'] }}</span>
          </a>
        @endforeach
      </div>

      <div class="ops-lower">
        <section class="card geo-card">
          @if($byDistrict->count())
            <button type="button" class="chart-expand" data-chart="oscDistrict"
                    data-title="Parcels carrying an issue, by district"
                    title="Full view" aria-label="Full view">
              <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
              </svg>
            </button>
            <h3>Issues by district</h3>
            <div class="chart-box"><canvas id="oscDistrict"
              aria-label="Parcels carrying an issue, by district"></canvas></div>
          @else
            <h3>Issues by district</h3>
            <div class="empty" style="padding:24px 10px"><b>Nothing outstanding</b></div>
          @endif
        </section>

        <div class="ops-mapcol">
          <section class="card map-card">
            <div class="map-wrap">
              <div id="cok-map"
                aria-label="Desk reviews, coloured by what each one found"></div>

              @if($map['points']->count())
                <div class="map-btns" id="osc-map-btns">
                  <button type="button" id="osc-map-home"
                          title="Home &mdash; the whole scope again" aria-label="Home">
                    <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                      <path d="M8 1.5 1.3 7.3h1.9V14h3.3v-3.9h3V14h3.3V7.3h1.9z"/>
                    </svg>
                  </button>

                  <button type="button" id="osc-map-locate"
                          title="Show my location" aria-label="Show my location">
                    <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                      <path d="M8 4.6a3.4 3.4 0 1 0 0 6.8 3.4 3.4 0 0 0 0-6.8zm0 5a1.6 1.6 0 1 1 0-3.2 1.6 1.6 0 0 1 0 3.2z"/>
                      <path d="M14.8 7.1h-1.2A5.7 5.7 0 0 0 8.9 2.4V1.2H7.1v1.2A5.7 5.7 0 0 0 2.4 7.1H1.2v1.8h1.2A5.7 5.7 0 0 0 7.1 13.6v1.2h1.8v-1.2a5.7 5.7 0 0 0 4.7-4.7h1.2zM8 11.9A3.9 3.9 0 1 1 11.9 8 3.9 3.9 0 0 1 8 11.9z"/>
                    </svg>
                  </button>

                  <button type="button" id="osc-map-find-toggle" aria-controls="osc-map-find"
                          aria-expanded="false" title="Find a parcel" aria-label="Find a parcel">
                    <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                      <path d="M6.9 1.3a5.6 5.6 0 1 0 3.4 10.05l3.2 3.2 1.25-1.25-3.2-3.2A5.6 5.6 0 0 0 6.9 1.3zm0 1.8a3.8 3.8 0 1 1 0 7.6 3.8 3.8 0 0 1 0-7.6z"/>
                    </svg>
                  </button>

                  <button type="button" id="osc-map-tools-toggle" aria-controls="osc-map-tools"
                          aria-expanded="false" title="What is drawn" aria-label="What is drawn">
                    <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                      <path d="M1.3 2.2h13.4L9.5 8.5v5.3L6.5 12.2V8.5z"/>
                    </svg>
                  </button>

                  <button type="button" class="chart-expand map-expand" data-chart="cok-map"
                          data-title="Desk reviews on the map" title="Full view" aria-label="Full view">
                    <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                      <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
                    </svg>
                  </button>
                </div>

                {{-- Matching is done against the rows the map already
                     holds - UPI, name and owner all came down with them -
                     so typing costs no request. --}}
                <div class="map-find" id="osc-map-find" hidden>
                  <label class="mf-lab" for="osc-map-find-q">Find a parcel</label>
                  <input type="search" id="osc-map-find-q" autocomplete="off"
                         placeholder="UPI, premises or owner">
                  <div class="mf-hits" id="osc-map-find-hits"></div>
                </div>

                {{-- A key and a filter at once: the swatch is the colour
                     that kind is drawn in, and the box beside it takes
                     that kind off the map. --}}
                {{-- A key and a filter at once: the swatch is the colour
                     that finding wears on the map, the count beside it
                     is how many are drawn, and the box takes that
                     finding off the map. No reload - it changes what is
                     drawn and nothing else on the page claims to count
                     the same thing. --}}
                <div class="map-tools" id="osc-map-tools" hidden>
                  <section class="mt-sec">
                    <h4>Desk reviews drawn</h4>
                    @foreach($standings as $key => $label)
                      <label class="mt-row">
                        <input type="checkbox" class="osc-kind" value="{{ $key }}" checked>
                        <i class="mt-sw mt-{{ $key }}"></i>
                        <span>{{ $label }}</span>
                        <em>{{ number_format($map['counts'][$key] ?? 0) }}</em>
                      </label>
                    @endforeach
                    @if($map['plotted'] < $map['total'])
                      {{-- What the map cannot show, said rather than left
                           to be discovered. A review whose parcel this
                           platform has never surveyed has no pin, and a
                           reader counting dots against the tiles above is
                           owed the difference. --}}
                      <p class="mt-note">{{ number_format($map['plotted']) }} of
                        {{ number_format($map['total']) }} plotted&nbsp;&mdash;
                        the rest carry no coordinates on the premises register.</p>
                    @endif
                  </section>
                </div>

              @else
                <div class="map-none">
                  <b>Nothing to plot</b>
                  <span>No desk review in this scope has a parcel with coordinates on the premises register.</span>
                </div>
              @endif
            </div>
          </section>

          {{-- Under the map, where the executive dashboard puts its
               money band. The two answer different halves of one
               question - the map says where the work is, the trend says
               whether the reading is keeping up with the issuing - and
               reading one above the other is how the office asked for
               it. --}}
          <section class="card trend-card">
            <button type="button" class="chart-expand" data-chart="oscTrend"
                    data-title="Permits issued against desk reviews completed"
                    title="Full view" aria-label="Full view">
              <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
              </svg>
            </button>
            {{-- The two series named beside the title rather than in a
                 legend under the plot. In a band this short the legend
                 took a third of the height the lines needed, and a line
                 chart whose key is bigger than its plot is a key with a
                 chart under it. --}}
            <h3>Issued against reviewed &mdash; last 12 months
              <small class="series">
                <span class="tkey"><i class="sw sw-blue"></i>issued</span>
                <span class="tkey"><i class="sw sw-good"></i>reviewed</span>
              </small>
            </h3>
            <div class="chart-box"><canvas id="oscTrend"
              aria-label="Permits issued and desk reviews completed, by month"></canvas></div>
          </section>
        </div>
      </div>
    </div>

    <div class="ops-right">
      <section class="card ops-mix">
        <button type="button" class="chart-expand" data-chart="oscOutcomeBlock"
                data-title="What the desk reviews decided"
                title="Full view" aria-label="Full view">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
          </svg>
        </button>
        <h3>Review outcomes</h3>
        <div class="ring" id="oscOutcomeBlock">
          <div class="chart-box plot-ring">
            <canvas id="oscOutcome"
              aria-label="Compliant {{ $outcomes['compliant'] }}, incompliant {{ $outcomes['incompliant'] }}"></canvas>
            <div class="ring-mid">
              <b>{{ $clearPct !== null ? $clearPct . '%' : '—' }}</b>
              <span>compliant</span>
            </div>
          </div>
          <ul class="key">
            <li><i class="sw sw-good"></i><span>Compliant</span><em>{{ number_format($outcomes['compliant']) }}</em></li>
            <li><i class="sw sw-bad"></i><span>Incompliant</span><em>{{ number_format($outcomes['incompliant']) }}</em></li>
          </ul>
        </div>
      </section>

      <section class="card ops-answer">
        <button type="button" class="chart-expand" data-chart="oscAnswerBlock"
                data-title="Refused files this office has answered"
                title="Full view" aria-label="Full view">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
          </svg>
        </button>
        <h3>Files we have answered</h3>
        <div class="ring" id="oscAnswerBlock">
          <div class="chart-box plot-ring">
            <canvas id="oscAnswer"
              aria-label="Answered {{ $answered }}, still to answer {{ $figures['owed'] }}"></canvas>
            <div class="ring-mid">
              <b>{{ $answerPct !== null ? $answerPct . '%' : '—' }}</b>
              <span>answered</span>
            </div>
          </div>
          <ul class="key">
            <li><i class="sw sw-good"></i><span>Answered</span><em>{{ number_format($answered) }}</em></li>
            <li><i class="sw sw-bad"></i><span>Still to answer</span><em>{{ number_format($figures['owed']) }}</em>
              @if($oldest !== null)<small>oldest {{ number_format($oldest) }}d</small>@endif</li>
          </ul>
        </div>
      </section>

    </div>
  </div>
</div>

@include('dashboard.partials.full-view')

@endsection

@push('styles')
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  {{-- The skin, the panels and the map's chrome, shared with the
       executive dashboard so the two screens are one look. --}}
  @include('dashboard.partials.ops-skin')

  /* ═══════ What this page adds to the shared skin ═══════
     Two strips of chrome the executive dashboard does not carry: the
     band holding the tab strip and the parcel search, and the filter
     bar. Both are outlined like every other panel here rather than
     shadowed, and both are tightened - between them they were taking
     106px off the top of a screen the whole point of which is that it
     fits in one, and every pixel they keep is a pixel off the map. */
  .osc-ops .osc-bar{gap:5px;margin-bottom:5px}
  .osc-ops .osc-tab{padding:0 11px;background:var(--esri-el);box-shadow:none;
        border:1px solid var(--esri-line);font-size:10.5px;letter-spacing:.4px;
        color:var(--esri-text)}
  .osc-ops .osc-tab:hover{background:var(--esri-tint);color:var(--esri-greenDark);
        border-color:var(--esri-green)}
  .osc-ops .osc-tab.on{background:var(--esri-green);border-color:var(--esri-green);
        color:#fff;border-bottom-color:var(--esri-green)}
  .osc-ops .osc-find{background:var(--esri-el);border:1px solid var(--esri-line);
        box-shadow:none;padding:2px}
  .osc-ops .osc-find input{font-size:12px;padding:3px 8px}

  /* The filter strip. Its height is set by the tallest control in it,
     which is the date pair and not the selects - .fb-dates states its
     own 31px, so trimming the selects alone moved nothing. All four
     controls come down together, or none of them does. */
  .osc-ops .fbar{background:var(--esri-el);border:1px solid var(--esri-line);
        box-shadow:none;border-radius:0;margin-bottom:5px;padding:4px 8px}
  .osc-ops .fb-group label{margin-bottom:1px;font-size:9px}
  .osc-ops .fbar select,.osc-ops .fbar input[type=search]{height:25px;font-size:11px}
  .osc-ops .fb-dates{height:25px}
  .osc-ops .fb-dates input[type=date]{height:23px;font-size:11px}
  .osc-ops .fbar .fb-reset{height:25px;padding:0 10px}

  /* A panel's own caption. The shared skin draws it at 18px, which is
     right on a page whose panels are tall and few; here it was the
     single largest thing between the top of a card and the chart in it,
     and four cards paid for it. Thirteen reads as a caption rather than
     a heading, which is what it is - and it is still the size the
     indicator tiles above wear, so a panel heading and a tile caption
     go on reading as the same kind of label.

     The padding-right stays clear of the full-view button, which is
     positioned in the card's own corner and would otherwise be sat
     under a long title. */
  .osc-ops .card>h3{font-size:13px;line-height:1.3;margin:0 0 4px;padding-right:26px}
  .osc-ops .card{padding:6px 9px}

  /* And the space between the panels. Six where the skin says eight:
     every pixel between two cards is a pixel the chart inside them does
     not have, and on this page there is one more strip of chrome above
     the grid than that page has to pay for. */
  .osc-ops .ops-grid{gap:6px}

  /* The grid takes what the window has left and no more. The shared
     skin floors it at 480px, which is right on a page whose only
     chrome is one filter line and wrong here: with two strips above it
     that floor pushes the page past the bottom of a short window, and
     the office asked for the whole of it to fit. The floor moves into
     the script, which measures instead - see fitGrid(). */
  @media(min-width:900px){
    .ops-grid{min-height:0}
  }

  /* The indicator tiles are the shared ones; these are the two things
     this page's differ in. They are links, because every figure here
     opens the rows behind it. And the tone survives as a 3px rule along
     the top rather than colouring the figure - the colour on these
     screens is kept for the map, the rings and the bars. */
  .ops-indicators .stat{text-decoration:none;border-top-width:3px;
        border-top-style:solid;border-top-color:var(--esri-green)}
  .ops-indicators .stat:hover{background:var(--esri-tint)}
  .ops-indicators .stat:focus-visible{outline:2px solid var(--esri-greenDark);outline-offset:1px}
  .ops-indicators .stat.tone-good{border-top-color:#2E7D32}
  .ops-indicators .stat.tone-warn{border-top-color:#C77F0A}
  .ops-indicators .stat.tone-bad{border-top-color:#B0233C}

  /* The column widths and the gaps are the shared skin's, inherited
     rather than restated - that is the point of sharing it, and a second
     set of numbers here is how the two screens drifted apart the first
     time. Two things this page does set for itself, and both are about
     what sits under the map.

     The map's share of its column comes down from the skin's 80% to
     70%. That 20% band holds three money figures on the executive
     dashboard, and it is not enough for what is under it here: a line
     chart with two series carries an axis, twelve labels and a legend,
     and squeezed into a fifth of the column the plot was shorter than
     its own legend. The map is still much the largest panel on the
     screen, which is what it is for.

     And the right-hand column is two cards rather than three. The
     permits-by-type bars have gone and the trend has moved under the
     map, which leaves the two rings a clean half of the column each -
     room their keys did not have when three cards shared it. */
  @media(min-width:900px){
    .map-card{flex:0 0 70%}
    .trend-card{flex:1;min-height:0;display:flex;flex-direction:column}
    .trend-card .chart-box{flex:1;min-height:96px}

    /* The indicator row is the one band on this page that takes its
       height and gives none back - it sits at flex:0 0 auto above a
       grid that divides what is left. Trimmed a little here: the
       figures are still the largest thing on the screen and read from
       a metre away, and what comes off the band goes straight into the
       map and the charts under it. */
    .ops-indicators .stat{padding:5px 10px 6px}
    .ops-indicators .stat b{font-size:clamp(24px,2.2vw,36px)}
    .ops-indicators .stat span{font-size:clamp(11px,0.9vw,13px)}
  }

  /* ═══════ A ring and the key that names it ═══════
     The ring above its key, not beside it: side by side the labels were
     squeezed between a canvas Chart.js sizes for itself and the card's
     edge, and ellipsised to "C." and "I..." depending on the window. */
  /* The box the ring is drawn in, and the one rule in this file that
     has to be got right.

     A canvas told to fill its box needs an ancestor with a definite
     height. Give it flex:1 inside a box whose own height is decided by
     its content and Chart.js grows the canvas, the grown canvas grows
     the box, the bigger box grows the canvas - and the ring walks off
     the bottom of its card and down the page. Which is what it did:
     flex:1 here replaced the stated height .chart-box carries in the
     shared skin, and below 900px - where the grid above has no measured
     height for anything to divide - there was nothing left to bound it.

     So a stated height by default, at every width. The ring divides a
     share of its column only inside the one-screen layout, where the
     grid has a measured height and the chain from it down to here is
     unbroken: see the media query below, which also makes the two cards
     flex columns so the share can actually reach this element. */
  .ring{display:flex;flex-direction:column;gap:5px;min-height:0}
  .plot-ring{position:relative;flex:0 0 auto;height:200px;min-height:0}
  .ops-mix .chart-box,.ops-answer .chart-box{height:200px;min-height:0}

  /* And the one-screen layout, which trades that height for a share of
     the column. It has to come after the rules above and not with the
     rest of the layout block further up: a media query adds no
     specificity, so between two rules of equal weight the later one
     wins - and written first, this was being overridden by the stated
     height it exists to replace. The rings would have been 200px tall
     on a tall screen with a band of white under them.

     Each card is a flex column too, or the share it is given stops at
     the card and never reaches the ring inside it. overflow:hidden is
     the backstop: if this chain is broken again the ring is clipped to
     its card rather than drawn down the page. */
  @media(min-width:900px){
    .ops-mix,.ops-answer{flex:1;min-height:0;display:flex;flex-direction:column;overflow:hidden}
    .ops-mix .ring,.ops-answer .ring{flex:1;min-height:0}
    .ops-mix .chart-box,.ops-answer .chart-box,.plot-ring{flex:1 1 0;height:auto;min-height:60px}
  }

  /* And the same guard for the bars, for the same reason. The shared
     skin gives .geo-card .chart-box flex:1 with a min-height and no
     height, which is right inside a one-screen grid and is a growth
     loop waiting to happen outside one - below 900px the card is a
     plain block and there is no share for flex:1 to take. A stated
     height there and the loop cannot start. */
  @media(max-width:899px){
    .geo-card .chart-box{height:240px}
    .trend-card .chart-box{height:220px}
  }
  .ring-mid{position:absolute;inset:0;display:flex;flex-direction:column;
            align-items:center;justify-content:center;pointer-events:none}
  .ring-mid b{font-family:var(--f-head);font-size:19px;font-weight:800;line-height:1;
              color:var(--esri-figure)}
  .ring-mid span{font-family:var(--f-head);font-size:9px;font-weight:600;letter-spacing:.5px;
                 text-transform:uppercase;color:var(--tertiary);margin-top:1px}

  .key{list-style:none;display:flex;flex-direction:column;gap:2px;flex-shrink:0}
  .key li{display:flex;align-items:center;gap:6px;font-family:var(--f-head);
          font-size:11px;color:var(--esri-text)}
  .key li span{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .key li em{font-style:normal;font-weight:700;font-variant-numeric:tabular-nums}
  .key li small{font-size:9.5px;color:var(--tertiary);margin-left:4px}
  .sw{width:9px;height:9px;flex-shrink:0;display:inline-block}
  .sw-good{background:#2E7D32}
  .sw-blue{background:#1F6FA8}

  /* ═══════ A ring at full size ═══════
     What the frame takes in is the whole block - the ring, the figure
     in its middle and the key with the counts - so the numbers are
     there at full size and not only in the small card. The key turns
     along the bottom, where there is width to spare and no height. */
  .chart-modal-body .ring{height:100%;gap:18px}
  /* The frame is a definite height, so here the ring takes a share of
     it rather than the stated 200px it wears in its card - which would
     otherwise follow the block into the frame and leave a full-size
     view no bigger than the small one. Two classes beat one, so this
     wins wherever it is written. */
  .chart-modal-body .plot-ring{flex:1 1 0;height:auto;min-height:0}
  .chart-modal-body .ring-mid b{font-size:52px;letter-spacing:-1.5px}
  .chart-modal-body .ring-mid span{font-size:13px;letter-spacing:1px;margin-top:4px}
  .chart-modal-body .key{flex-direction:row;justify-content:center;gap:34px;flex-wrap:wrap}
  .chart-modal-body .key li{font-size:15px;gap:9px}
  .chart-modal-body .key li span{flex:0 0 auto}
  .chart-modal-body .key li em{font-size:17px}
  .chart-modal-body .key .sw{width:13px;height:13px}
  .chart-modal-body .key li small{font-size:12px}

  /* The series named beside a card's title. The trend's two lines wear
     these instead of a legend under the plot - see the note beside the
     panel. Set on the heading's own line so they cost no plot height,
     and kept at every width: two chips are a hundred pixels, the map
     column has them to spare, and a two-line chart with no key at all
     is worse than the legend this replaced. */
  .series{display:inline-flex;align-items:center;gap:9px;margin-left:9px;
          vertical-align:middle;white-space:nowrap}
  .tkey{display:inline-flex;align-items:center;gap:4px;font-family:var(--f-head);
        font-size:9.5px;font-weight:600;letter-spacing:.3px;text-transform:uppercase;
        color:var(--tertiary);white-space:nowrap}
  .tkey .sw{width:8px;height:8px}
  /* The same hatch the ring is drawn with, so the key and the chart are
     unmistakably the same thing - and so identity never rests on the
     one colour pair a red-green reader cannot separate. */
  .sw-bad{background:#B0233C;
          background-image:repeating-linear-gradient(135deg,
            rgb(255 255 255 / 45%) 0 2px, transparent 2px 4px)}

  /* The map's own empty state, in the map's own box. */
  .map-none{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;
            justify-content:center;gap:3px;background:var(--canvas);text-align:center;padding:0 14px}
  .map-none b{font-family:var(--f-head);font-size:12.5px;color:var(--esri-text)}
  .map-none span{font-family:var(--f-head);font-size:11px;color:var(--tertiary);
                 line-height:1.4;max-width:36ch}

  /* A swatch inside the map's own legend, one per finding, in the same
     three colours the pins wear. Size and shape are the shared skin's -
     .mt-row i is a round swatch with a white ring, which is what a pin
     on the map looks like, so the key and the ground are unmistakably
     the same thing. Only the fills are this page's, and they are the
     Center's three words: see OscRegister::STANDINGS. Compliant reviews
     carry no pin at all - see OscRegister::mapPoints(). */
  .mt-owed{background:#B0233C}
  .mt-revoked{background:#C77F0A}
  .mt-modified{background:#2E7D32}
  /* How many of each is drawn, against the control that takes it off
     the map. This is where "N parcels plotted" went: beside the number
     it refers to rather than in a caption above the panel. */
  .mt-row em{font-style:normal;font-weight:700;font-variant-numeric:tabular-nums;
             flex-shrink:0;color:var(--esri-figure)}

  /* What the map cannot show, under the legend that says what it can. */
  .mt-note{margin:7px 0 0;font-family:var(--f-head);font-size:9.5px;line-height:1.45;
           color:var(--tertiary)}

  /* The finding, named in the pin's own popup. Green against red is the
     one pair a red-green reader cannot separate, so the colour is never
     the only thing that says which one this is. */
  .pop-find{font-family:var(--f-head);font-weight:700;font-size:10px;
            letter-spacing:.4px;text-transform:uppercase}

  .plot-map .leaflet-popup-content{margin:9px 11px;font-size:11px}
  .plot-map .leaflet-popup-content b{font-size:12px}
  #cok-map .leaflet-container,#cok-map{font-family:var(--f-head)}
</style>
@endpush

@push('scripts')
<script>
(function () {
  if (! window.Chart) return;

  {{-- The palette, the Chart.js defaults, window.__charts and
       clickThrough - shared with the executive dashboard so a chart on
       one page is the same object drawn the same way as on the other. --}}
  @include('dashboard.partials.chart-base')

  var drill = @json($drill);

  /* ---- One screen ----
     The grid takes whatever the window has left under the three strips
     of chrome above it, measured rather than calculated: this page's
     chrome is a search band, a tab strip and a filter bar, and a wrong
     guess at their combined height clips a chart instead of scrolling
     it. Measured again on resize, because two of the three wrap. */
  var grid = document.getElementById('osc-grid');

  function fitGrid() {
    if (! grid) return;

    /* Below 900px the page is a plain stack and scrolls, which is right
       there: four panels and five tiles at phone width is not one
       screen anybody can read. */
    if (window.innerWidth < 900) { grid.style.height = ''; return; }

    /* The top of the grid, measured against the window rather than
       against the document, so a page that has been scrolled still
       reports the room that is actually left. */
    var top  = grid.getBoundingClientRect().top + (window.scrollY || 0);
    var room = window.innerHeight - top - 10;

    /* A floor, because a window can be shorter than the panels can
       usefully shrink to - and below it the page scrolls rather than
       crushing four charts into nothing. 300px is where the map stops
       being a map and the rings stop showing a key, so it is where the
       scrollbar is the lesser fault. */
    grid.style.height = Math.max(300, room) + 'px';
  }

  fitGrid();
  window.addEventListener('resize', fitGrid);

  /* The web font lands after first paint and the chrome above the grid
     changes height when it does, so the measurement is taken again once
     it has settled. Without this the grid keeps the height it had while
     the fallback face was still being used, and the page is a few
     pixels too tall or too short for the window. */
  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(fitGrid);
  }

  function clickable(key) {
    var urls = drill[key] || [];
    return urls.length ? { onClick: null, urls: urls } : null;
  }

  function withClick(chart, key) {
    var urls = drill[key] || [];
    if (! urls.length) return;
    chart.canvas.style.cursor = 'pointer';
    chart.canvas.addEventListener('click', clickThrough(chart, urls));
  }

  /* ---- Horizontal bars ----
     Horizontal because the categories have long names and a rotated
     label is a label nobody reads. One series each, so no legend: the
     title names it. */
  function bars(id, key, labels, values, colour) {
    var el = document.getElementById(id);
    if (! el || ! labels.length) return;

    var chart = new Chart(el, {
      type: 'bar',
      data: { labels: labels, datasets: [{
        data: values, backgroundColor: colour, borderWidth: 0,
        borderRadius: { topLeft: 0, bottomLeft: 0, topRight: 3, bottomRight: 3 },
        maxBarThickness: 18,
      }] },
      options: {
        indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        layout: { padding: { right: 8 } },
        plugins: { legend: { display: false },
                   tooltip: { callbacks: { label: function (c) { return ' ' + c.parsed.x; } } } },
        scales: {
          x: { beginAtZero: true, grid: { color: C.grid, drawBorder: false },
               ticks: { precision: 0, font: { size: 10.5 } } },
          y: { grid: { display: false }, ticks: { font: { size: 11 }, autoSkip: false } },
        },
      },
    });

    window.__charts[id] = chart;
    withClick(chart, key);
  }

  /* ---- A ring ----
     A doughnut and never a pie: the hole is where the one figure worth
     reading at a glance goes. Every segment is named and counted in the
     key beside it, so the colours are a convenience and not the
     message. */
  function ring(id, key, labels, values, colours) {
    var el = document.getElementById(id);
    if (! el) return;

    var total = values.reduce(function (a, b) { return a + b; }, 0);

    var chart = new Chart(el, {
      type: 'doughnut',
      data: { labels: labels, datasets: [{
        data: total ? values : [1],
        backgroundColor: total ? colours : ['#EDF1F5'],
        /* A 2px ring of the surface between segments, so two fills
           never touch and the boundary is never a colour judgement. */
        borderColor: '#fff', borderWidth: 2, hoverOffset: 4,
      }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '76%',
        plugins: {
          legend: { display: false },
          tooltip: { enabled: !! total, callbacks: { label: function (c) {
            var pct = total ? Math.round(c.parsed / total * 100) : 0;
            return ' ' + c.label + ': ' + c.parsed + ' (' + pct + '%)';
          } } },
        },
      },
    });

    /* Registered twice, under the canvas and under the block around
       it. The full-view frame moves one element and then resizes
       whatever is registered under that element's id - and what these
       two cards open is the block, so that the figure in the middle of
       the ring and the key with the counts travel into the frame with
       the chart. A ring at full size with no numbers beside it is a
       coloured circle. */
    window.__charts[id] = chart;
    window.__charts[id + 'Block'] = chart;
    withClick(chart, key);
  }

  /* A diagonal hatch in the given colour, as a canvas pattern. The
     secondary encoding that lets red sit beside green at all. */
  function hatch(colour) {
    var tile = document.createElement('canvas');
    tile.width = tile.height = 8;
    var t = tile.getContext('2d');
    t.fillStyle = colour; t.fillRect(0, 0, 8, 8);
    t.strokeStyle = 'rgba(255,255,255,0.45)'; t.lineWidth = 2;
    t.beginPath(); t.moveTo(0, 8); t.lineTo(8, 0); t.stroke();
    return document.createElement('canvas').getContext('2d').createPattern(tile, 'repeat');
  }

  var RED_HATCH = hatch(C.danger);

  bars('oscDistrict', 'districts',
    @json($byDistrict->pluck('district')),
    @json($byDistrict->pluck('n')),
    C.danger);

  ring('oscOutcome', 'outcome',
    ['Compliant', 'Incompliant'],
    [{{ (int) $outcomes['compliant'] }}, {{ (int) $outcomes['incompliant'] }}],
    [C.success, RED_HATCH]);

  ring('oscAnswer', 'answer',
    ['Answered', 'Still to answer'],
    [{{ (int) $answered }}, {{ (int) $figures['owed'] }}],
    [C.success, RED_HATCH]);

  /* ---- The trend ----
     Two series on one axis, twelve months. A month where the Center
     issued thirty permits and the Unit read four of them is the thing
     this portal exists to make visible, and neither series says it
     alone - so they share a scale and can be compared directly. */
  (function () {
    var el = document.getElementById('oscTrend');
    if (! el) return;

    var chart = new Chart(el, {
      type: 'line',
      data: {
        labels: @json($trend['labels']),
        datasets: [
          { label: 'Permits issued', data: @json($trend['permits']),
            borderColor: C.primary, backgroundColor: 'rgba(31,111,168,0.10)',
            borderWidth: 2, fill: true, tension: 0.3,
            pointRadius: 2.5, pointHoverRadius: 5 },
          { label: 'Reviews completed', data: @json($trend['reviews']),
            borderColor: C.success, backgroundColor: 'rgba(46,125,50,0.10)',
            borderWidth: 2, borderDash: [5, 3], fill: true, tension: 0.3,
            pointRadius: 2.5, pointHoverRadius: 5 },
        ],
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        /* No legend: the two series are named in the card's own heading,
           which costs no plot height. The tooltip still names them, so
           a reader hovering a month gets both figures with their
           labels. */
        plugins: { legend: { display: false } },
        scales: {
          x: { grid: { display: false }, ticks: { font: { size: 10 } } },
          y: { beginAtZero: true, grid: { color: C.grid, drawBorder: false },
               ticks: { precision: 0, font: { size: 10.5 } } },
        },
      },
    });

    window.__charts.oscTrend = chart;
    withClick(chart, 'trend');
  })();

  /* ---- The map ----
     Leaflet and the City's basemaps are loaded by the layout for every
     screen, so this only has to place the pins and hang the chrome on
     them. A circle marker rather than a pin graphic: at this size a
     teardrop is mostly point, and what a reader is judging is where the
     colour clusters. */
  (function () {
    var holder = document.getElementById('cok-map');
    if (! holder || ! window.L) return;

    var points = @json($map['points']);
    if (! points.length) return;

    var map = L.map(holder, {
      zoomControl: true,
      /* The panel sits inside a page that can scroll: a wheel that
         zoomed the map would steal the page's scroll. Ctrl and the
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

    /* One colour per finding, and the same three words the review list
       is counted by - see OscRegister::STANDINGS. A pin and a tab mean
       the same thing, which is the whole reason the page draws them
       from one definition. Compliant reviews carry no pin at all - see
       OscRegister::mapPoints() - so there is no fourth colour here.

       Red and green sitting in the same legend is the one pair a
       red-green reader cannot separate, so the pin is never the only
       thing that says which: the legend names each colour and counts
       it, and the popup spells the finding out in words. */
    var TONE = {
      owed:     C.danger,    // pending - nothing recorded yet
      revoked:  C.gold,      // permit withdrawn
      modified: C.success,   // permit amended
    };

    var WORD = @json($standings);

    var parcel = @json(route('osc.upi', ['upi' => '__UPI__']));

    var layers = {};
    Object.keys(TONE).forEach(function (k) { layers[k] = L.layerGroup().addTo(map); });

    var marks  = [];
    var bounds = [];

    points.forEach(function (p) {
      bounds.push([p.lat, p.lng]);

      var kind = TONE[p.kind] ? p.kind : 'owed';

      /* The one finding somebody still has to act on is drawn larger and
         more solid than the two already settled, so a glance at a
         street reads the weight before it reads the hue. */
      var pressing = kind === 'owed';

      var marker = L.circleMarker([p.lat, p.lng], {
        radius: pressing ? 6 : 4.5,
        color: '#fff', weight: 1.5,
        fillColor: TONE[kind], fillOpacity: pressing ? 0.92 : 0.78,
      }).addTo(layers[kind]);

      var url = parcel.replace('__UPI__', encodeURI(p.upi));

      marker.bindPopup(
        '<b>' + (p.name || p.upi) + '</b>' +
        (p.owner ? p.owner + '<br>' : '') +
        (p.where ? p.where + '<br>' : '') +
        '<span class="pop-find" style="color:' + TONE[kind] + '">'
          + (WORD[kind] || kind) + '</span>' +
        (p.permit ? ' &middot; ' + p.permit : '') +
        (p.on ? '<br>reviewed ' + p.on : '') +
        '<br><a href="' + url + '">' + p.upi + '</a>'
      );

      marks.push({ kind: kind, marker: marker, point: p });
    });

    /* ---- The buttons standing on the map ---- */
    var home = function () { map.fitBounds(bounds, { padding: [18, 18], maxZoom: 15 }); };
    home();

    var btn = function (id) { return document.getElementById(id); };

    if (btn('osc-map-home')) btn('osc-map-home').addEventListener('click', home);

    /* Geolocation is refused outright on an insecure origin, and the
       button would otherwise look broken. Said on the button itself,
       where the reader is looking. */
    var locate = btn('osc-map-locate');

    if (locate) {
      if (! navigator.geolocation || ! window.isSecureContext) {
        locate.disabled = true;
        locate.title = 'Your location needs a secure (https) connection';
      } else {
        var here = null;

        locate.addEventListener('click', function () {
          locate.classList.remove('failed');
          locate.classList.add('busy');

          navigator.geolocation.getCurrentPosition(function (pos) {
            locate.classList.remove('busy');
            var at = [pos.coords.latitude, pos.coords.longitude];
            if (here) map.removeLayer(here);
            here = L.circleMarker(at, { radius: 6, color: '#fff', weight: 2,
              fillColor: '#1B5E20', fillOpacity: 0.95 })
              .addTo(map).bindPopup('You are here').openPopup();
            map.setView(at, 15);
          }, function () {
            locate.classList.remove('busy');
            locate.classList.add('failed');
            locate.title = 'Your browser would not give your location';
          }, { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 });
        });
      }
    }

    /* ---- The two docked panels ----
       One opens at a time: they sit in the same corner, and two of them
       open together is one on top of the other. */
    function dock(toggleId, panelId, onOpen) {
      var t = btn(toggleId), p = btn(panelId);
      if (! t || ! p) return;

      t.addEventListener('click', function () {
        var opening = p.hidden;

        ['osc-map-find', 'osc-map-tools'].forEach(function (id) {
          var other = btn(id);
          if (other) other.hidden = true;
        });
        ['osc-map-find-toggle', 'osc-map-tools-toggle'].forEach(function (id) {
          var other = btn(id);
          if (other) { other.classList.remove('on'); other.setAttribute('aria-expanded', 'false'); }
        });

        p.hidden = ! opening;
        t.classList.toggle('on', opening);
        t.setAttribute('aria-expanded', opening ? 'true' : 'false');

        if (opening && onOpen) onOpen();
      });
    }

    dock('osc-map-find-toggle', 'osc-map-find', function () {
      var q = btn('osc-map-find-q');
      if (q) q.focus();
    });

    dock('osc-map-tools-toggle', 'osc-map-tools');

    /* ---- What is drawn ----
       The swatch is the colour that kind wears on the map and the box
       beside it takes that kind off it. No reload: it changes what is
       drawn and nothing else on the page claims to count the same
       thing. */
    Array.prototype.forEach.call(document.querySelectorAll('.osc-kind'), function (box) {
      box.addEventListener('change', function () {
        if (box.checked) { layers[box.value].addTo(map); }
        else { map.removeLayer(layers[box.value]); }
      });
    });

    /* ---- Finding one parcel among several hundred dots ----
       Matched against the rows the map already holds, so typing costs
       no request. */
    var q = btn('osc-map-find-q'), hits = btn('osc-map-find-hits');

    if (q && hits) {
      q.addEventListener('input', function () {
        var term = q.value.trim().toLowerCase();
        hits.innerHTML = '';
        if (term.length < 2) return;

        marks.filter(function (m) {
          return [m.point.upi, m.point.name, m.point.owner]
            .some(function (v) { return v && String(v).toLowerCase().indexOf(term) > -1; });
        }).slice(0, 8).forEach(function (m) {
          var a = document.createElement('button');
          a.type = 'button';
          a.className = 'mf-hit';
          a.innerHTML = '<b>' + (m.point.name || m.point.upi) + '</b><span>' + m.point.upi + '</span>';
          a.addEventListener('click', function () {
            map.setView(m.marker.getLatLng(), 16);
            m.marker.openPopup();
          });
          hits.appendChild(a);
        });
      });
    }

    /* The full-view frame moves this element into itself and asks
       whatever is registered under its id to resize. Leaflet calls that
       invalidateSize(), so it is registered under the same contract
       every chart on the page uses. */
    window.__charts['cok-map'] = { resize: function () { map.invalidateSize(); } };

    /* A map laid out while its panel was still being sized draws its
       tiles against the wrong box. One nudge once the grid has settled,
       and again whenever the panel changes size. */
    setTimeout(function () { map.invalidateSize(); }, 120);

    if (window.ResizeObserver) {
      new ResizeObserver(function () { map.invalidateSize(); }).observe(holder);
    }
  })();

  {{-- The shared full-view frame: a chart's own canvas is moved into it
       rather than redrawn there, so the full view can never show
       different numbers from the small one. --}}
  @include('dashboard.partials.full-view-script')
})();
</script>
@endpush
