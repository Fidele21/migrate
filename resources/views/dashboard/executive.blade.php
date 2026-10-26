@extends('layouts.app')
@section('title', 'Overview')

@section('content')

@php
  /* Every bar click keeps the scope already chosen and narrows by one
     thing more - there is no control on the page itself for it (see
     the note above the snapshot grid), but the account's own bound
     scope still rides along underneath every link. */
  $withFilter = fn (array $extra) => route('dashboard', array_filter(
      array_merge($filters, $extra),
      fn ($v) => $v !== null && $v !== ''
  ));

  $liveWithWork = collect($byType)->filter(fn ($t) => $t['premises'] > 0)->values();

  /* Built here rather than inside @json(): the directive cannot parse a
     closure carrying an array literal of its own. */
  $districtUrls = collect($districts)->map(fn ($d) => $withFilter(['district' => $d->district]))->all();
  $sectorUrls   = collect($sectors)->map(fn ($s) => $withFilter(['sector' => $s->name]))->all();
  $finedEntityIds = $fines['rows']->pluck('entity_id')->all();

  /* One link per activity, built here for the same reason the two
     above are: the map's own activity panel filters the markers where
     they stand, but narrowing the whole page to one activity is a
     real page load, and the link that does it has to carry the rest
     of the scope with it. */
  $typeUrls = collect($liveTypes)->map(fn ($n, $code) => $withFilter(['type' => $code]))->all();

@endphp

{{-- One screen, laid out as the Esri reference lays its own out, and
     skinned the same way (see the style block). The green bar above is
     that dashboard's header: title and subtitle on one line, white on
     green.

     The strip below it is the only chrome the page adds - what the
     figures are currently narrowed to, and a link off each narrowing
     to drop it again. Without it a page that can be narrowed (by a
     bar, a table row, or the map's own activity panel) gives no way
     back. The account's own bound scope is stated but carries no such
     link: a DEA cannot widen past their district. --}}
<div class="ops-scope">
  <div class="sc-set">
    <span class="sc-label">Showing</span>

    @if($cityWide && $district)
      <a class="sc-chip" href="{{ $withFilter(['district' => null, 'sector' => null, 'cell' => null]) }}"
         title="All districts">{{ $district }}<i>&times;</i></a>
    @else
      <span class="sc-fixed">{{ $scopeName }}</span>
    @endif

    @if($filters['sector'] ?? null)
      <a class="sc-chip" href="{{ $withFilter(['sector' => null, 'cell' => null]) }}"
         title="Every sector of {{ $district }}">{{ $filters['sector'] }}<i>&times;</i></a>
    @endif

    @if($filters['cell'] ?? null)
      <a class="sc-chip" href="{{ $withFilter(['cell' => null]) }}"
         title="Every cell">{{ $filters['cell'] }}<i>&times;</i></a>
    @endif

    @if($typeName)
      <a class="sc-chip" href="{{ $withFilter(['type' => null]) }}"
         title="Every activity">{{ $typeName }}<i>&times;</i></a>
    @else
      <span class="sc-fixed">All activities</span>
    @endif

    <span class="sc-fixed">{{ $periodLabel }}</span>
  </div>

  @php
    /* Narrowed at all? Only then is there anything to drop - and only
       the parts an account is actually free to widen. */
    $narrowed = ($typeName !== null)
        || ($filters['sector'] ?? null) || ($filters['cell'] ?? null)
        || ($cityWide && $district);
  @endphp

  <div class="sc-right">
    {{-- The four headline figures fold away behind this, and the
         choice is remembered: a reader who wants the map and the
         charts at full height should not have to put the tiles away
         again on every visit. It lives up here rather than on the row
         itself, because a button inside something that can be hidden
         cannot bring it back. --}}
    <button type="button" id="ops-stats-toggle" class="sc-btn" aria-controls="ops-stats"
            aria-expanded="true" title="Headline figures" aria-label="Headline figures">
      <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
        <path d="M1.2 8.8h3.1v6H1.2zM6.4 4.3h3.2v10.5H6.4zM11.7 1.2h3.1v13.6h-3.1z"/>
      </svg>
    </button>

    @if($narrowed)
      <a class="sc-clear" href="{{ route('dashboard', array_filter([
            'period' => $filters['period'] ?? null,
            'from'   => $filters['from'] ?? null,
            'to'     => $filters['to'] ?? null,
         ], fn ($v) => $v !== null && $v !== '')) }}">Clear all</a>
    @endif
  </div>
</div>

<div class="ops-grid">
  <div class="ops-left">
    <div class="ops-indicators" id="ops-stats">
      {{-- Every figure here opens the rows behind it, each through
           the same frame and the same button in the same corner. A
           number nobody can open is a number nobody can check. --}}
      <div class="stat t has-open">
        <b data-count="{{ $overview['inspections'] }}">0</b><span>Inspections</span>
        <button type="button" class="chart-expand stat-open" data-chart="list-inspections"
                title="List every inspection" aria-label="List every inspection">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
          </svg>
        </button>
      </div>

      <div class="stat has-open">
        <b data-count="{{ $overview['entities'] }}">0</b><span>Premises</span>
        <button type="button" class="chart-expand stat-open" data-chart="list-premises"
                title="List every premises" aria-label="List every premises">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
          </svg>
        </button>
      </div>

      <div class="stat g has-open">
        <b data-count="{{ $outcomes['compliant'] }}">0</b><span>Compliant</span>
        {{-- The premises list again, opened with its status filter
             already set - the compliant premises are a view of that
             list, not a different list. --}}
        <button type="button" class="chart-expand stat-open" data-chart="list-premises"
                data-preset="status:Compliant"
                title="List the compliant premises" aria-label="List the compliant premises">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
          </svg>
        </button>
      </div>

      @if($filters['type'] ?? null)
        <div class="stat g has-open">
          <b data-count="{{ $overview['mean'] }}" data-suffix="%">0</b><span>Mean compliance</span>
          {{-- The mean is taken over visits, so the visits are what
               it opens. --}}
          <button type="button" class="chart-expand stat-open" data-chart="list-inspections"
                  title="List the inspections behind this mean"
                  aria-label="List the inspections behind this mean">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
          </svg>
          </button>
        </div>
      @else
        <div class="stat y has-open">
          <b data-count="{{ $liveWithWork->count() }}">0</b><span>Activities with work</span>
          <button type="button" class="chart-expand stat-open" data-chart="list-activities"
                  title="List the activities with work"
                  aria-label="List the activities with work">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
          </svg>
          </button>
        </div>
      @endif
    </div>

    <div class="ops-lower">
      {{-- Every full-view button now stands in its own card's corner
           rather than over the chart drawing area, so it covers no
           bar and no slice, and a reader finds it in the same place on
           every card. --}}
      <section class="card geo-card">
        @if($district && count($sectors))
          <button type="button" class="chart-expand" data-chart="cSectors"
                  data-title="By sector — {{ $district }}"
                  title="Full view" aria-label="Full view">
            <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
        </svg>
          </button>
          <h3>By sector</h3>
          <div class="chart-box">
            <canvas id="cSectors"></canvas>
          </div>
        @elseif($cityWide && count($districts))
          <button type="button" class="chart-expand" data-chart="cDistrict"
                  data-title="By district" title="Full view" aria-label="Full view">
            <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
        </svg>
          </button>
          <h3>By district</h3>
          <div class="chart-box">
            <canvas id="cDistrict"></canvas>
          </div>
        @else
          <h3>By location</h3>
          <div class="empty" style="padding:24px 10px"><b>Nothing to break down</b></div>
        @endif
      </section>

      <div class="ops-mapcol">
        <section class="card map-card">
          @if(count($mapped))
            {{-- No heading and no caption above the map. The title
                 only ever repeated the activity the page was already
                 narrowed to, and the count it sat beside now heads the
                 panel that changes it, where a reader looking at the
                 control can see the number move. What is left is the
                 map itself, edge to edge, and four square buttons
                 standing on it. --}}
            <div class="map-wrap">
              <div id="cok-map"></div>

              {{-- Symbols only, and each one a button the map itself
                   carries rather than a labelled control above it:
                   home, the activity and legend panel, and the full
                   view. Leaflet's own basemap switcher joins this
                   stack underneath them (see the script). --}}
              <div class="map-btns" id="map-btns">
                <button type="button" id="map-home"
                        title="Home &mdash; the whole city again" aria-label="Home">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M8 1.5 1.3 7.3h1.9V14h3.3v-3.9h3V14h3.3V7.3h1.9z"/>
                  </svg>
                </button>

                {{-- Where the reader is standing. The browser asks
                     their permission the first time, and will refuse
                     outright unless the page is served over HTTPS -
                     both of which the script below says plainly
                     rather than leaving the button looking broken. --}}
                <button type="button" id="map-locate"
                        title="Show my location" aria-label="Show my location">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M8 4.6a3.4 3.4 0 1 0 0 6.8 3.4 3.4 0 0 0 0-6.8zm0 5a1.6 1.6 0 1 1 0-3.2 1.6 1.6 0 0 1 0 3.2z"/>
                    <path d="M14.8 7.1h-1.2A5.7 5.7 0 0 0 8.9 2.4V1.2H7.1v1.2A5.7 5.7 0 0 0 2.4 7.1H1.2v1.8h1.2A5.7 5.7 0 0 0 7.1 13.6v1.2h1.8v-1.2a5.7 5.7 0 0 0 4.7-4.7h1.2zM8 11.9A3.9 3.9 0 1 1 11.9 8 3.9 3.9 0 0 1 8 11.9z"/>
                  </svg>
                </button>

                <button type="button" id="map-tools-toggle" aria-controls="map-tools"
                        aria-expanded="false" title="Filter what is drawn"
                        aria-label="Filter what is drawn">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M1.3 2.2h13.4L9.5 8.5v5.3L6.5 12.2V8.5z"/>
                  </svg>
                </button>

                <button type="button" class="chart-expand map-expand" data-chart="cok-map"
                        data-title="{{ $typeName ?: 'All premises' }} on the map"
                        title="Full view" aria-label="Full view">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
                  </svg>
                </button>
              </div>

              {{-- One panel where there were two: what is drawn, and
                   what the colours on it mean.

                   Both halves filter the markers where they stand - no
                   reload, because they change what is drawn and nothing
                   else on the page claims to count the same thing. The
                   one figure that does - the mix beside it, which is
                   the map's own bands - is recounted with them.
                   Narrowing the whole page to one activity is a
                   separate, stated link at the foot of the panel. --}}
              <div class="map-tools" id="map-tools" hidden>
                <section class="mt-sec">
                  <h4>Activity</h4>

                  {{-- Taken away by the script where the map holds only
                       one activity: a list of one is not a choice. --}}
                  <div id="mt-type-picker">
                    <label class="mt-row mt-every">
                      <input type="checkbox" id="mt-type-all" checked>
                      <span>All activities</span>
                    </label>
                    <div id="mt-type-list"></div>
                    <a href="#" class="mt-link" id="mt-narrow" hidden></a>
                  </div>
                </section>

                {{-- Compliance, not a legend: every dot is the same
                     colour now, so there is nothing for a key to
                     explain. These four still narrow what is drawn,
                     which is what a reader actually used them for. --}}
                <section class="mt-sec">
                  <h4>Compliance</h4>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="good" checked>
                    <span>85% and above</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="fair" checked>
                    <span>70 to 84%</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="weak" checked>
                    <span>50 to 69%</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="poor" checked>
                    <span>Below 50%</span>
                  </label>
                </section>
              </div>
            </div>
          @else
            <div class="map-blank">
              <h3>{{ $typeName ?: 'All premises' }}</h3>
              <div class="empty" style="padding:34px 20px">
                <b>No coordinates in this scope</b>
                <span>Use <em>Capture Location</em> on the inspection form.</span>
              </div>
            </div>
          @endif
        </section>

        {{-- Money, under the map it belongs beside: three figures,
             and the one set of fines where they genuinely add up.

             Total is what the City has actually settled on - fines
             confirmed, part-paid or paid. A proposed fine carries no
             agreed amount yet and a waived one is no longer a debt,
             so neither enters here; see DashboardController's own
             note on the composition. Paid is what has come in against
             that total, and Outstanding is the rest of it. Three
             cards that sum, rather than three measures that look as
             though they should. --}}
        <div class="ops-fines">
          @php
            $finesTotal = (float) $fines['composition']['total'];
            $finesPaid  = (float) $fines['composition']['paid'];
            $finesOwed  = (float) $fines['composition']['unsettled'];

            /* The scope's own place, carried into the register so a
               figure and the rows behind it agree. */
            $finesScope = array_filter([
                'district' => $district,
                'sector'   => $filters['sector'] ?? null,
                'cell'     => $filters['cell'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            $share = fn ($part) => $finesTotal > 0
                ? round($part / $finesTotal * 100) . '% of total'
                : 'none yet';

            /* Short enough to fit the card. A card is a headline and
               these are millions of francs - the exact figure is a
               click away in the panel behind it, and every one of
               them is in the export. The reference dashboard does the
               same thing with its own k/M prefixes. */
            $money = function ($n) {
                $n = (float) $n;

                if ($n >= 1000000) {
                    return rtrim(rtrim(number_format($n / 1000000, 2, '.', ''), '0'), '.') . 'M';
                }

                if ($n >= 1000) {
                    return rtrim(rtrim(number_format($n / 1000, 1, '.', ''), '0'), '.') . 'k';
                }

                return number_format($n, 0);
            };

            /* Built here rather than across two lines of markup: Blade
               keeps the newline between them, and "4" followed by a
               line break and "fines confirmed" is not the same string
               a reader - or a test - sees. */
            $finesCount = number_format($fines['composition']['count']) . ' '
                        . \Illuminate\Support\Str::plural('fine', $fines['composition']['count']);
          @endphp

          <div class="card fine-card">
            {{-- The same button the headline tiles carry, in the
                 same corner: the rows behind the figure. All three
                 open the one panel, because the three figures are
                 three readings of a single set of fines - the panel
                 carries amount, paid and outstanding as columns, so
                 whichever card a reader came from, the number they
                 were looking at is there. --}}
            <button type="button" class="chart-expand stat-open" data-chart="list-fines"
                    title="List the fines behind this total" aria-label="List the fines behind this total">
              <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
              </svg>
            </button>
            <span class="fine-cap">Total fines</span>
            <b title="{{ number_format($finesTotal, 0) }} RWF">{{ $money($finesTotal) }}<small>RWF</small></b>
            <a class="fine-note" href="{{ route('fine.index', $finesScope + ['scope' => 'recoverable']) }}"
               title="Open the register">{{ $finesCount }}</a>
          </div>

          <div class="card fine-card paid">
            {{-- The same button the headline tiles carry, in the
                 same corner: the rows behind the figure. All three
                 open the one panel, because the three figures are
                 three readings of a single set of fines - the panel
                 carries amount, paid and outstanding as columns, so
                 whichever card a reader came from, the number they
                 were looking at is there. --}}
            <button type="button" class="chart-expand stat-open" data-chart="list-fines"
                    title="List the fines this has been paid against" aria-label="List the fines this has been paid against">
              <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
              </svg>
            </button>
            <span class="fine-cap">Paid</span>
            <b title="{{ number_format($finesPaid, 0) }} RWF">{{ $money($finesPaid) }}<small>RWF</small></b>
            <a class="fine-note" href="{{ route('fine.index', $finesScope + ['scope' => 'recoverable']) }}"
               title="Open the register">{{ $share($finesPaid) }}</a>
          </div>

          <div class="card fine-card owed">
            {{-- The same button the headline tiles carry, in the
                 same corner: the rows behind the figure. All three
                 open the one panel, because the three figures are
                 three readings of a single set of fines - the panel
                 carries amount, paid and outstanding as columns, so
                 whichever card a reader came from, the number they
                 were looking at is there. --}}
            <button type="button" class="chart-expand stat-open" data-chart="list-fines"
                    title="List the fines still owing" aria-label="List the fines still owing">
              <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
              </svg>
            </button>
            <span class="fine-cap">Outstanding</span>
            <b title="{{ number_format($finesOwed, 0) }} RWF">{{ $money($finesOwed) }}<small>RWF</small></b>
            <a class="fine-note" href="{{ route('fine.index', $finesScope + ['scope' => 'unpaid']) }}"
               title="Open the register">{{ $share($finesOwed) }}</a>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="ops-right">
    <section class="card ops-mix">
      {{-- The mix had no full view of its own, which left it the one
           chart on the page a reader could not open - and the one
           standing in the narrowest card. --}}
      <button type="button" class="chart-expand" data-chart="cMix"
              data-title="Compliance mix" title="Full view" aria-label="Full view">
        <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
        </svg>
      </button>
      <h3>Compliance mix</h3>
      <div class="chart-box donut-wrap">
        <canvas id="cMix"></canvas>
      </div>
    </section>

    <section class="card ops-trend">
      <button type="button" class="chart-expand" data-chart="cTrend"
              data-title="Trend — last 6 months" title="Full view" aria-label="Full view">
        <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
        </svg>
      </button>
      <h3>Trend &mdash; last 6 months</h3>
      <div class="chart-box">
        <canvas id="cTrend"></canvas>
      </div>
    </section>
  </div>
</div>

{{-- Panels that live off the page until the shared frame asks for
     them. They are hidden by their parent rather than by an attribute
     of their own, so moving one into the frame is all it takes to
     show it - and putting it back is all it takes to hide it again,
     with no state for the frame to remember or get wrong.

     One partial draws both lists. The Compliant tile opens the
     premises list too, with its status filter already set, rather
     than a third copy of the same rows. --}}
<div class="offstage">
  @include('dashboard.partials.list-pane', [
      'paneId'     => 'list-inspections',
      'rows'       => $inspectionList['rows'],
      'total'      => $inspectionList['total'],
      'noun'       => 'inspection',
      'exportName' => 'inspections',
  ])

  @include('dashboard.partials.list-pane', [
      'paneId'     => 'list-premises',
      'rows'       => $premisesList['rows'],
      'total'      => $premisesList['total'],
      'noun'       => 'premises',
      'exportName' => 'premises',
  ])

  @include('dashboard.partials.fines-pane', [
      'rows'  => $fines['list'],
      'total' => $fines['composition']['count'],
  ])

  {{-- The activities, which need no filters: there are five of them
       and a reader takes them in at a glance. Each row narrows the
       whole page to that activity, the way a bar on the chart below
       does. --}}
  <div id="list-activities" class="list-pane">
    <div class="list-head">
      <b>{{ $liveWithWork->count() }}</b>
      <span>{{ \Illuminate\Support\Str::plural('activity', $liveWithWork->count()) }} with work in this scope</span>
      <span class="list-note">of {{ count($byType) }} offered</span>
    </div>

    @if($liveWithWork->count())
      <div class="list-wrap">
        <table class="esri-tbl list-tbl list-tbl-sm">
          <thead>
            <tr>
              <th class="num list-no-h">#</th>
              <th>Inspection type</th>
              <th class="num">Premises seen</th>
              <th class="num">Mean compliance</th>
              <th class="num">Below half</th>
              <th class="list-act"></th>
            </tr>
          </thead>
          <tbody>
            @foreach($liveWithWork as $t)
              <tr class="rowclick" data-href="{{ $withFilter(['type' => $t['code']]) }}">
                <td class="num list-no">{{ $loop->iteration }}</td>
                <td class="list-name"><b>{{ $t['name'] }}</b></td>
                <td class="num">{{ number_format($t['premises']) }}</td>
                <td class="num">{{ $t['compliance'] !== null ? $t['compliance'] . '%' : '—' }}</td>
                <td class="num">{{ number_format($t['danger']) }}</td>
                <td class="list-act">
                  <a class="row-view" href="{{ $withFilter(['type' => $t['code']]) }}"
                     title="Narrow the whole page to this activity">Open</a>
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @else
      <div class="empty" style="padding:34px 20px"><b>No activity has work in this scope</b></div>
    @endif
  </div>
</div>


{{-- One shared frame. A chart's own canvas is moved into it rather than
     redrawn, so the full view can never disagree with the small one. --}}
<div class="chart-modal" id="chart-modal">
  <div class="chart-modal-card">
    <div class="chart-modal-head">
      <span id="chart-modal-title"></span>
      <button type="button" id="chart-modal-close" aria-label="Close full view">&times;</button>
    </div>
    <div class="chart-modal-body" id="chart-modal-body"></div>
  </div>
</div>

@endsection

@section('scripts')
<script>
/* ═══════ Counters and bars ═══════ */
(function () {
  function countUp(el) {
    var target = parseFloat((el.dataset.count || '0').replace(/,/g, '')) || 0;
    var suffix = el.dataset.suffix || '';
    var decimals = (String(target).split('.')[1] || '').length;
    var start = performance.now(), dur = 850;

    function fmt(v) {
      return v.toLocaleString('en-US', { maximumFractionDigits: decimals }) + suffix;
    }

    function step(now) {
      var p = Math.min((now - start) / dur, 1);
      var eased = 1 - Math.pow(1 - p, 3);
      el.textContent = fmt(target * eased);
      if (p < 1) requestAnimationFrame(step);
      else el.textContent = fmt(target);
    }
    requestAnimationFrame(step);
  }

  document.querySelectorAll('[data-count]').forEach(countUp);
})();

/* ═══════ Charts ═══════ */
(function () {
  if (!window.Chart) return;

  /* The reference's own chart type: Avenir at 13px, a near-black
     green-grey for the text, and its panel outline colour for the
     gridlines. Set on this page's own copy of the shared palette so
     no other screen's charts move with it. */
  var C = Object.assign({}, window.CoK, { grid: '#d3d6d3' });

  Chart.defaults.font.family = getComputedStyle(document.body)
    .getPropertyValue('--f-head').trim() || 'Arial, sans-serif';
  Chart.defaults.font.size = 13;
  Chart.defaults.color = '#343734';
  Chart.defaults.plugins.tooltip.backgroundColor = '#343734';
  Chart.defaults.plugins.tooltip.titleFont = { family: Chart.defaults.font.family, weight: '700' };
  Chart.defaults.plugins.legend.labels.padding = 10;

  /* Esri's own categorical ramp, in its own order - the reference
     colours its one by-category chart from exactly this list. */
  var CATS = ['#ed5151', '#149ece', '#a7c636', '#ffde3e', '#fc921f', '#9e559c'];

  var bandColour = function (v) {
    return v >= 85 ? C.success : v >= 70 ? '#8BC34A' : v >= 50 ? C.warning : C.danger;
  };

  /* Every chart registers itself here under its canvas id, so the full
     view below can find and resize whichever one was opened without
     each chart having to know the modal exists. */
  window.__charts = {};

  /* Clicking a bar narrows the page. The link is built server-side so
     the rest of the scope rides along unchanged. */
  function clickThrough(chart, urls) {
    return function (evt) {
      var hit = chart.getElementsAtEventForMode(evt, 'nearest', { intersect: true }, true);
      if (hit.length && urls[hit[0].index]) window.location = urls[hit[0].index];
    };
  }

  /* ---- By district: volume, clickable ---- */
  var districts = @json($districts ?? []);
  var districtUrls = @json($districtUrls);
  var distrEl = document.getElementById('cDistrict');

  if (distrEl && districts.length) {
    var showMean = @json((bool) ($filters['type'] ?? null));

    var sets = [{
      label: 'Inspections',
      data: districts.map(function (d) { return d.inspections; }),
      backgroundColor: districts.map(function (d, i) { return CATS[i % CATS.length]; }),
      maxBarThickness: 52, order: 2, yAxisID: 'y'
    }];

    if (showMean) {
      sets.push({
        label: 'Mean compliance',
        data: districts.map(function (d) { return d.compliance; }),
        type: 'line', borderColor: C.primaryDark, backgroundColor: C.primaryDark,
        borderWidth: 2.5, pointRadius: 5, tension: .3, yAxisID: 'y1', order: 1
      });
    }

    var dChart = new Chart(distrEl, {
      type: 'bar',
      data: { labels: districts.map(function (d) { return d.district; }), datasets: sets },
      options: {
        maintainAspectRatio: false,
        animation: { duration: 800, easing: 'easeOutQuart' },
        plugins: {
          legend: { position: 'bottom' },
          tooltip: { callbacks: { footer: function () { return 'Click to narrow the page'; } } }
        },
        scales: {
          y:  { beginAtZero: true, grid: { color: C.grid }, ticks: { precision: 0 } },
          y1: showMean
                ? { beginAtZero: true, max: 100, position: 'right', grid: { display: false },
                    ticks: { callback: function (v) { return v + '%'; } } }
                : { display: false },
          x:  { grid: { display: false } }
        }
      }
    });
    window.__charts.cDistrict = dChart;
    distrEl.style.cursor = 'pointer';
    distrEl.onclick = clickThrough(dChart, districtUrls);
  }

  /* ---- Trend: volume throughout, a mean only once one activity is chosen ---- */
  var monthly = @json($monthly ?? []);
  var trendEl = document.getElementById('cTrend');

  if (trendEl && monthly.length) {
    var showTrendMean = @json((bool) ($filters['type'] ?? null));

    var trendSets = [{
      label: 'Inspections', data: monthly.map(function (m) { return m.inspections; }),
      backgroundColor: '#a9a9a9', maxBarThickness: 44, order: 2, yAxisID: 'y'
    }];

    if (showTrendMean) {
      trendSets.push({
        label: 'Mean compliance', data: monthly.map(function (m) { return m.compliance; }),
        type: 'line', borderColor: C.primaryDark, backgroundColor: C.primaryDark,
        borderWidth: 2.5, pointRadius: 4, tension: .3, yAxisID: 'y1', order: 1,
        spanGaps: true
      });
    }

    window.__charts.cTrend = new Chart(trendEl, {
      type: 'bar',
      data: { labels: monthly.map(function (m) { return m.month; }), datasets: trendSets },
      options: {
        maintainAspectRatio: false,
        animation: { duration: 800, easing: 'easeOutQuart' },
        plugins: { legend: { position: 'bottom' } },
        scales: {
          y:  { beginAtZero: true, grid: { color: C.grid }, ticks: { precision: 0 } },
          y1: showTrendMean
                ? { beginAtZero: true, max: 100, position: 'right', grid: { display: false },
                    ticks: { callback: function (v) { return v + '%'; } } }
                : { display: false },
          x:  { grid: { display: false } }
        }
      }
    });
  }

  /* ---- By sector: within one district only, clickable ---- */
  var sectors = @json($sectors ?? []);
  var sectorUrls = @json($sectorUrls);
  var sectorEl = document.getElementById('cSectors');

  if (sectorEl && sectors.length) {
    var secChart = new Chart(sectorEl, {
      type: 'bar',
      data: {
        labels: sectors.map(function (s) { return s.name; }),
        datasets: [{
          label: 'Mean compliance',
          data: sectors.map(function (s) { return s.compliance; }),
          backgroundColor: sectors.map(function (s) { return bandColour(s.compliance); }),
          maxBarThickness: 26
        }]
      },
      options: {
        indexAxis: 'y', maintainAspectRatio: false,
        animation: { duration: 800, easing: 'easeOutQuart' },
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: {
            label: function (ctx) { return ' ' + ctx.parsed.x + '% mean compliance'; },
            afterLabel: function (ctx) { return sectors[ctx.dataIndex].premises + ' premises'; },
            footer: function () { return 'Click to narrow the page'; }
          } }
        },
        scales: {
          x: { beginAtZero: true, max: 100, grid: { color: C.grid },
               ticks: { callback: function (v) { return v + '%'; } } },
          y: { grid: { display: false } }
        }
      }
    });
    window.__charts.cSectors = secChart;
    sectorEl.style.cursor = 'pointer';
    sectorEl.onclick = clickThrough(secChart, sectorUrls);
  }

  /* ---------- Map ---------- */
  var mapped    = @json($mapped ?? []);
  var fined     = @json($finedEntityIds);
  var typeNames = @json($liveTypes);
  var typeUrls  = @json($typeUrls);
  var cityGeoUrl = @json(asset('geo/kigali.json'));
  var mapEl     = document.getElementById('cok-map');

  /* The four bands, stated once: the map's own colours, the legend
     panel's own rows, and the mix chart's own slices all read from
     here, so none of the three can drift from the other two. */
  var BANDS = [
    /* Two names each: the full one the tooltip and the map's own
       legend panel use, and a short one for the pie's legend, which
       stands in a column narrow enough that "85% and above   33%"
       would take the width the pie itself needs. */
    { key: 'good', label: '85% and above', short: '85%+',   min: 85, color: C.success },
    { key: 'fair', label: '70 to 84%',     short: '70-84%', min: 70, color: '#8BC34A' },
    { key: 'weak', label: '50 to 69%',     short: '50-69%', min: 50, color: C.warning },
    { key: 'poor', label: 'Below 50%',     short: '<50%',   min: -1, color: C.danger }
  ];

  /* The one colour every premises is drawn in. */
  var MARK = '#4a7f45';

  function bandIndex(pct) {
    for (var i = 0; i < BANDS.length; i++) if (pct >= BANDS[i].min) return i;
    return BANDS.length - 1;
  }

  /* ---------- Compliance mix ----------
     The map's own bands as the one proportion chart on the page, drawn
     the way the reference draws its own: a full pie, each share's
     percentage in the legend beside it. Recounted whenever the map's
     panels change what is drawn, so the chart and the map can never
     report different premises. */
  var mixEl    = document.getElementById('cMix');
  var mixChart = null;

  if (mixEl && mapped.length) {
    mixChart = new Chart(mixEl, {
      type: 'pie',
      data: {
        labels: BANDS.map(function (b) { return b.label; }),
        datasets: [{
          data: BANDS.map(function () { return 0; }),
          backgroundColor: BANDS.map(function (b) { return b.color; }),
          borderWidth: 0
        }]
      },
      options: {
        maintainAspectRatio: false,
        /* The pie takes whatever the card gives it, so nothing is
           spent on padding the card's own padding already provides. */
        layout: { padding: 2 },
        animation: { duration: 800, easing: 'easeOutQuart' },
        plugins: {
          legend: {
            position: 'right',
            /* Around 15px a row rather than 22: four bands then fit
               the legend into a card this short, and the width they
               no longer take goes to the pie. */
            labels: {
              boxWidth: 8, boxHeight: 8, padding: 7, font: { size: 11 },
              generateLabels: function (chart) {
                var data  = chart.data.datasets[0].data;
                var total = data.reduce(function (a, b) { return a + b; }, 0) || 1;
                return BANDS.map(function (band, i) {
                  return {
                    text: band.short + '  ' + Math.round(data[i] / total * 100) + '%',
                    fillStyle: chart.data.datasets[0].backgroundColor[i],
                    strokeStyle: chart.data.datasets[0].backgroundColor[i],
                    pointStyle: 'circle', index: i,
                    /* Reported rather than assumed, so clicking a band in
                       the legend really does take its slice out - and the
                       entry strikes itself through when it has. */
                    hidden: !chart.getDataVisibility(i)
                  };
                });
              }
            }
          },
          tooltip: {
            callbacks: { label: function (ctx) { return ' ' + ctx.parsed + ' premises'; } }
          }
        }
      }
    });
    window.__charts.cMix = mixChart;
  }

  /* Counts whatever rows it is handed - every mapped premises at first
     load, and only the drawn ones once a panel has narrowed the map. */
  function recountMix(rows) {
    if (!mixChart) return;
    var counts = BANDS.map(function () { return 0; });
    rows.forEach(function (r) { counts[r.bandIx]++; });
    mixChart.data.datasets[0].data = counts;
    mixChart.update();
  }

  if (window.L && mapEl && mapped.length) {
    /* No attribution bar on this map. It is the one widget on a
       one-screen page where every pixel is already spoken for, and
       the credit it carried sat across the corner of the premises
       nearest the bottom edge. The basemap layers still declare
       their attribution (see CoK.addBasemaps) - there is simply no
       control here to print it, and every other map in the app keeps
       its own. */
    var map = L.map('cok-map', { scrollWheelZoom: false, attributionControl: false });

    /* Everything the map draws of its own - the dimming outside the
       city and the city's own outline - goes in a pane of its own
       between the tiles (200) and the markers, which Leaflet draws in
       the overlay pane at 400. Without that the boundary would arrive
       from the network after the markers were already placed and
       would be painted straight over them. */
    map.createPane('cokCity');
    map.getPane('cokCity').style.zIndex = '350';
    map.getPane('cokCity').style.pointerEvents = 'none';

    /* Handed to Leaflet so it stacks and positions them itself, and so
       they travel with the map into the full view. The buttons go up
       first and the panel last, which puts Leaflet's own basemap
       switcher - added between them - in the run of square buttons
       rather than below the panel. */
    function asControl(el) {
      if (!el) return;
      L.DomEvent.disableClickPropagation(el);
      L.DomEvent.disableScrollPropagation(el);
      map.addControl(new (L.Control.extend({
        options: { position: 'topright' },
        onAdd: function () { return el; }
      }))());
    }

    asControl(document.getElementById('map-btns'));

    if (window.CoK.addBasemaps) window.CoK.addBasemaps(map, 'Gray');

    /* Every marker is made once and held in one layer the panels add
       to and take from. Filtering therefore never redraws the map,
       never refetches a tile, and never loses the position the reader
       had panned to. */
    var drawn  = L.layerGroup().addTo(map);
    var recs   = [];
    var bounds = [];

    mapped.forEach(function (p) {
      var lat = parseFloat(p.latitude), lng = parseFloat(p.longitude);
      if (isNaN(lat) || isNaN(lng)) return;

      var pct     = parseFloat(p.compliance) || 0;
      var ix      = bandIndex(pct);
      var hasFine = fined.indexOf(p.entity_id) !== -1;
      var code    = p.type_code || '';

      /* One colour for every premises, and a small dot. Hundreds of
         ringed, banded circles over a grey city read as a rash
         rather than as a map; the standing of a premises is in the
         popup, in the mix beside the map and in the list behind the
         tiles, and the bands are still a filter in the panel. */
      var marker = L.circleMarker([lat, lng], {
        radius: 4, weight: 0, fillColor: MARK, fillOpacity: .9
      })
      .bindPopup(
        '<b>' + p.name + '</b>' +
        (typeNames[code] ? '<br>' + typeNames[code] : '') + '<br>' +
        (p.sector ? p.sector + ', ' : '') + (p.district || '') + '<br>' +
        'Compliance: <strong>' + pct.toFixed(1) + '%</strong><br>' +
        'Inspected ' + p.inspection_date +
        (hasFine ? '<br><strong style="color:#B8860B">Fine outstanding</strong>' : '') +
        '' +
        '<br><a href="/inspect/inspections/' + p.inspection_id + '">Open report</a>'
      );

      recs.push({ marker: marker, type: code, bandIx: ix, at: [lat, lng] });
      bounds.push([lat, lng]);
    });

    /* ---------- The map's own filters ----------
       null means every activity, so a dashboard nobody has touched
       asks nothing of the panel. Bands start all on. */
    var activeTypes = null;
    var activeBands = BANDS.map(function () { return true; });

    var listEl   = document.getElementById('mt-type-list');
    var allEl    = document.getElementById('mt-type-all');
    var narrowEl = document.getElementById('mt-narrow');
    var pickerEl = document.getElementById('mt-type-picker');

    function shownRecs() {
      return recs.filter(function (r) {
        return activeBands[r.bandIx] && (!activeTypes || activeTypes[r.type]);
      });
    }

    function apply() {
      var shown = shownRecs();

      drawn.clearLayers();
      shown.forEach(function (r) { drawn.addLayer(r.marker); });

      /* Nothing drawn at all - no premises in scope carries any
         coordinates - so the mix counts the rows themselves rather
         than sitting empty beside an empty map. */
      recountMix(recs.length ? shown : mapped.map(function (p) {
        return { bandIx: bandIndex(parseFloat(p.compliance) || 0) };
      }));
    }

    /* The activity rows are built from what the map actually holds,
       not from every activity the system offers - a panel listing
       activities with nothing on the map would be a list of empty
       choices. Where only one activity is present there is nothing to
       choose between, and the panel takes itself away. */
    var counts = {};
    recs.forEach(function (r) { counts[r.type] = (counts[r.type] || 0) + 1; });

    var typeKeys = Object.keys(counts).sort(function (a, b) { return counts[b] - counts[a]; });

    if (listEl && typeKeys.length > 1) {
      typeKeys.forEach(function (code) {
        var row = document.createElement('label');
        row.className = 'mt-row';

        var box = document.createElement('input');
        box.type = 'checkbox';
        box.className = 'mt-type';
        box.value = code;
        box.checked = true;

        var name = document.createElement('span');
        name.textContent = typeNames[code] || code || 'Not recorded';

        var n = document.createElement('b');
        n.textContent = counts[code];

        row.appendChild(box);
        row.appendChild(name);
        row.appendChild(n);
        listEl.appendChild(row);
      });
    } else if (pickerEl) {
      /* One activity on the map is not a choice between activities.
         The count above it stays - that figure is about the map, not
         about the picker. */
      pickerEl.hidden = true;
    }

    function syncTypes() {
      var boxes = listEl ? Array.prototype.slice.call(listEl.querySelectorAll('.mt-type')) : [];
      var on = {}, n = 0;

      boxes.forEach(function (b) { if (b.checked) { on[b.value] = true; n++; } });

      activeTypes = (n === boxes.length) ? null : on;

      if (allEl) {
        allEl.checked = n === boxes.length;
        allEl.indeterminate = n > 0 && n < boxes.length;
      }

      /* Exactly one activity drawn? Then offer what the reference's own
         selectors do - the whole page on that activity, its own mean
         compliance and its own checklist failures included. Offered as
         a link rather than done silently, because it reloads every
         other figure on the page too. */
      if (narrowEl) {
        var only = n === 1 ? Object.keys(on)[0] : null;

        if (only && typeUrls[only]) {
          narrowEl.hidden = false;
          narrowEl.href = typeUrls[only];
          narrowEl.textContent = 'Narrow the whole page to ' + (typeNames[only] || only);
        } else {
          narrowEl.hidden = true;
        }
      }

      apply();
    }

    if (allEl) {
      allEl.addEventListener('change', function () {
        var boxes = listEl ? listEl.querySelectorAll('.mt-type') : [];
        Array.prototype.forEach.call(boxes, function (b) { b.checked = allEl.checked; });
        syncTypes();
      });
    }

    var tools = document.getElementById('map-tools');

    if (tools) {
      tools.addEventListener('change', function (e) {
        if (e.target.classList.contains('mt-type')) syncTypes();

        if (e.target.classList.contains('mt-band')) {
          BANDS.forEach(function (b, i) {
            var box = tools.querySelector('.mt-band[value="' + b.key + '"]');
            activeBands[i] = !box || box.checked;
          });
          apply();
        }
      });

      /* The whole panel folds away behind its own button, for a
         reader who wants the map and nothing else on it. */
      var toggle = document.getElementById('map-tools-toggle');

      if (toggle) {
        toggle.addEventListener('click', function () {
          var open = tools.hidden;
          tools.hidden = !open;
          toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
          toggle.classList.toggle('on', open);
        });
      }

      asControl(tools);
    }

    /* Home is the view the map opens at - every located premises in
       scope - rather than whatever the panel has since narrowed it
       to. It is the same call either way, which is what makes the
       button honest: it goes back to exactly where the map began. */
    function goHome() {
      if (bounds.length === 1) map.setView(bounds[0], 15);
      else if (bounds.length) map.fitBounds(bounds, { padding: [40, 40] });
      else map.setView([-1.9441, 30.0619], 12);
    }

    document.getElementById('map-home')?.addEventListener('click', goHome);

    apply();
    goHome();

    map.on('click', function () { map.scrollWheelZoom.enable(); });
    map.on('mouseout', function () { map.scrollWheelZoom.disable(); });

    /* The map is not a Chart.js canvas, so it registers its own
       resize - Leaflet calls it invalidateSize() - under the same
       lookup the full-view frame uses for every chart. Moving the
       map's own div into the frame (rather than drawing a second map)
       is also how the full view can never disagree with the small
       one: there is only ever the one map. */
    window.__charts = window.__charts || {};
    window.__charts['cok-map'] = { resize: function () { map.invalidateSize(); } };

    /* ---------- Where the reader is ----------
       Leaflet asks the browser, the browser asks the person, and the
       answer lands in one of the two handlers below. A refusal is
       told plainly on the button rather than left to look like a
       button that does nothing - and the commonest refusal is not a
       refusal at all but the page being served over plain HTTP,
       which every browser now turns down outright. */
    var locateBtn = document.getElementById('map-locate');
    var hereMark  = null;
    var hereRing  = null;

    if (locateBtn && navigator.geolocation) {
      locateBtn.addEventListener('click', function () {
        locateBtn.classList.add('busy');
        locateBtn.title = 'Finding you…';
        map.locate({ setView: true, maxZoom: 16, enableHighAccuracy: true, timeout: 12000 });
      });

      map.on('locationfound', function (e) {
        locateBtn.classList.remove('busy');
        locateBtn.classList.add('on');
        locateBtn.title = 'Show my location';

        if (hereMark) map.removeLayer(hereMark);
        if (hereRing) map.removeLayer(hereRing);

        /* The dot is where the device thinks it is; the ring is how
           sure it is. Drawn in a different colour from the premises
           for the one reason colour is worth spending here - this
           one point is not an inspection. */
        hereRing = L.circle(e.latlng, {
          radius: e.accuracy || 0, weight: 1,
          color: '#2980B9', fillColor: '#2980B9', fillOpacity: .12
        }).addTo(map);

        hereMark = L.circleMarker(e.latlng, {
          radius: 6, weight: 2, color: '#fff',
          fillColor: '#2980B9', fillOpacity: 1
        }).addTo(map).bindPopup('You are here').openPopup();
      });

      map.on('locationerror', function (e) {
        locateBtn.classList.remove('busy');
        locateBtn.title = window.isSecureContext === false
          ? 'Your browser only shares a location over HTTPS'
          : (e && e.message ? e.message : 'Could not find your location');

        /* Said once, where the reader is looking, rather than in a
           dialog they have to dismiss. */
        locateBtn.classList.add('failed');
        setTimeout(function () { locateBtn.classList.remove('failed'); }, 2500);
      });
    } else if (locateBtn) {
      locateBtn.disabled = true;
      locateBtn.title = 'This browser cannot share a location';
    }

    /* ---------- The city itself ----------
       Kigali in the clear and everywhere else dimmed, which is one
       shape drawn once: a rectangle over the world with the city's
       three districts punched out of it as holes. The districts share
       their borders vertex for vertex in this file, so the three holes
       tile into one city with no seam between them.

       Fetched rather than inlined - it is the same 9KB on every load
       of this page, and the browser caches a file where it cannot
       cache markup. A failure here leaves the map exactly as it was
       without the highlight, which is why nothing below depends on
       it. */
    fetch(cityGeoUrl)
      .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
      .then(function (geo) {
        var holes = [];

        geo.features.forEach(function (f) {
          f.geometry.coordinates.forEach(function (ring) {
            holes.push(ring.map(function (c) { return [c[1], c[0]]; }));
          });
        });

        if (!holes.length) return;

        /* The outer ring stops at Mercator's own limit rather than at
           the pole, which has no place on this projection. */
        var world = [[-85, -180], [-85, 180], [85, 180], [85, -180]];

        L.polygon([world].concat(holes), {
          pane: 'cokCity', interactive: false, stroke: false,
          fillColor: '#8b908b', fillOpacity: .55
        }).addTo(map);

        /* And the city lifted a little out of the grey it sits in,
           with its district borders drawn on it - this page is read
           district by district, so the lines are worth having. */
        L.geoJSON(geo, {
          pane: 'cokCity', interactive: false,
          style: { color: '#5e9a58', weight: 1.2, opacity: .95,
                   fillColor: '#ffffff', fillOpacity: .16 }
        }).addTo(map);
      })
      .catch(function () { /* no highlight, and the map is unharmed */ });
  } else {
    /* No map drawn, but the mix chart still has rows to count. */
    recountMix(mapped.map(function (p) {
      return { bandIx: bandIndex(parseFloat(p.compliance) || 0) };
    }));
  }
})();

/* ═══════ Table rows narrow the page ═══════
   The reference's own table rows filter every other widget when one
   is picked. Here the row carries the same link its name cell does,
   so a click anywhere along it goes exactly where the link goes -
   and a reader who tabs to that link, or opens it in a new tab, is
   never left with a row that answers only to a mouse. */
(function () {
  document.querySelectorAll('tr.rowclick').forEach(function (tr) {
    tr.addEventListener('click', function (e) {
      if (e.target.closest('a')) return;

      /* A row whose destination is a report opens it beside the
         dashboard rather than over it - the reader is working down a
         list and will want the list still there afterwards. */
      if (tr.dataset.blank) window.open(tr.dataset.href, '_blank', 'noopener');
      else window.location = tr.dataset.href;
    });
  });
})();

/* ═══════ Each list's own filters, numbering and export ═══════
   Every list on this page is the same panel drawn twice, so this runs
   once per panel rather than once for a panel it knows by name. The
   controls carry classes and are found inside their own pane; two
   lists cannot share an id.

   The filters narrow the rows already on the page rather than asking
   the server again, which is what lets a panel stay open while a
   reader works: type three letters of a premises name and the table
   answers under the cursor.

   The place selectors feed each other. Each one's options are built
   from the rows that survive every filter except its own, so choosing
   Gasabo leaves only Gasabo's sectors to choose from, and no selector
   ever offers a value that would empty the table. Compliance status
   is not one of them - its two options are fixed, because a tile
   opens this list with that filter already set and a choice that only
   exists once something matches it could not be set at all. */
(function () {
  var panes = document.querySelectorAll('.list-pane');
  if (!panes.length) return;

  Array.prototype.forEach.call(panes, function (pane) { wire(pane); });

  function wire(pane) {
    var rows = Array.prototype.slice.call(pane.querySelectorAll('tbody tr'));
    if (!rows.length) return;

    var el = {
      text:     pane.querySelector('.lf-text'),
      activity: pane.querySelector('.lf-activity'),
      district: pane.querySelector('.lf-district'),
      sector:   pane.querySelector('.lf-sector'),
      cell:     pane.querySelector('.lf-cell'),
      status:   pane.querySelector('.lf-status'),
      from:     pane.querySelector('.lf-from'),
      to:       pane.querySelector('.lf-to')
    };

    var countEl  = pane.querySelector('.lf-count');
    var noneEl   = pane.querySelector('.lf-none');
    var clearEl  = pane.querySelector('.lf-clear');
    var exportEl = pane.querySelector('.lf-export');
    var dataEl   = pane.querySelector('.lf-data');

    /* A pane with no filter row at all - the activities, which are
       five rows and need none - is left as it stands. */
    if (!el.text) return;

    /* The number cells, cached once: they are rewritten on every
       keystroke, and asking the DOM for five hundred of them each
       time is work the browser should not be doing between
       letters. */
    var numCells = rows.map(function (r) {
      return r.querySelector ? r.querySelector('.list-no') : null;
    });

    /* The cascading ones, and only those this panel actually offers:
       the fines list has no activity to choose between, since a fine
       stands against a plot rather than against an inspection type.
       Status is filtered on but never rebuilt. */
    var PLACES = ['activity', 'district', 'sector', 'cell'].filter(function (k) {
      return !!el[k];
    });

    /* The total the header falls back to when nothing is filtered:
       the figure the server counted, which can be larger than the
       rows loaded. Once a filter is on, the header counts what is
       actually on screen instead - a filtered view has no business
       reporting a number it cannot show. */
    var wholeScope = countEl ? countEl.textContent : String(rows.length);

    function current() {
      var f = {
        text:   (el.text.value || '').trim().toLowerCase(),
        status: el.status ? el.status.value : '',
        from:   el.from ? el.from.value : '',
        to:     el.to ? el.to.value : ''
      };

      PLACES.forEach(function (k) { f[k] = el[k].value; });

      return f;
    }

    /* `skip` leaves one filter out, which is how a selector's own
       options are worked out without it narrowing itself to one. */
    function passes(row, f, skip) {
      for (var i = 0; i < PLACES.length; i++) {
        var k = PLACES[i];
        if (k !== skip && f[k] && row.dataset[k] !== f[k]) return false;
      }

      if (f.status && row.dataset.status !== f.status) return false;
      if (f.text && row.dataset.text.indexOf(f.text) === -1) return false;

      /* ISO dates compare as text, which is the whole reason the rows
         carry one alongside the date they show. */
      if (f.from && row.dataset.date < f.from) return false;
      if (f.to   && row.dataset.date > f.to)   return false;

      return true;
    }

    function refill(select, values) {
      var chosen = select.value;
      var all    = select.options[0];

      select.innerHTML = '';
      select.appendChild(all);

      values.forEach(function (v) {
        var o = document.createElement('option');
        o.value = v;
        o.textContent = v;
        select.appendChild(o);
      });

      /* A choice that no longer exists under the other filters is
         dropped rather than silently kept and matching nothing. */
      select.value = values.indexOf(chosen) === -1 ? '' : chosen;
    }

    function apply() {
      var f = current();

      /* Each place selector offers what the other filters leave. */
      PLACES.forEach(function (k) {
        var seen = {}, values = [];

        rows.forEach(function (r) {
          if (!passes(r, f, k)) return;
          var v = r.dataset[k];
          if (v && !seen[v]) { seen[v] = true; values.push(v); }
        });

        refill(el[k], values.sort());
      });

      /* Re-read, since refill may have dropped a stale choice. */
      f = current();

      var shown = 0;

      rows.forEach(function (r, i) {
        var ok = passes(r, f, null);
        r.hidden = !ok;

        if (!ok) return;

        /* Numbered as read, not as loaded: filter to one district and
           the rows run 1, 2, 3 rather than 7, 19, 204. */
        shown++;
        if (numCells[i]) numCells[i].textContent = shown;
      });

      var filtering = !!(f.text || f.status || f.from || f.to)
                      || PLACES.some(function (k) { return !!f[k]; });

      if (countEl) {
        countEl.textContent = filtering ? shown.toLocaleString('en-US') : wholeScope;
      }

      if (noneEl)  noneEl.hidden = shown > 0;
      if (clearEl) clearEl.hidden = !filtering;
    }

    ['text', 'activity', 'district', 'sector', 'cell', 'status', 'from', 'to']
      .forEach(function (k) {
        if (!el[k]) return;
        el[k].addEventListener('input', apply);
        el[k].addEventListener('change', apply);
      });

    function clearAll() {
      el.text.value = '';
      if (el.from)   el.from.value = '';
      if (el.to)     el.to.value = '';
      if (el.status) el.status.value = '';
      PLACES.forEach(function (k) { el[k].value = ''; });
      apply();
    }

    if (clearEl) clearEl.addEventListener('click', clearAll);

    /* ---- Opened with a filter already set ----
       The Compliant tile opens the premises list showing only the
       compliant ones. The frame calls this as it hands the pane over,
       so the list is already narrowed by the time it is seen - and a
       pane opened with no preset is cleared, so it never carries the
       last tile's choice into this one. */
    pane.__preset = function (spec) {
      clearAll();
      if (!spec) return;

      var parts = spec.split(':');
      var field = parts[0];
      var value = parts.slice(1).join(':');

      if (el[field]) {
        el[field].value = value;
        apply();
      }
    };

    /* ---- Export ----
       What is on screen, in the order it is on screen, as a CSV that
       Excel opens directly. The byte-order mark is what makes it open
       directly: without it Excel reads UTF-8 as the local codepage
       and every Rwandan name with an accent in it arrives mangled.

       The values come from the pane's own data block rather than from
       the cells, so the file carries the whole record - case
       reference, telephone, scores, coordinates, every decision - and
       not merely the dozen columns the screen had room for. */
    var full = null;

    if (dataEl) {
      try { full = JSON.parse(dataEl.textContent); } catch (e) { full = null; }
    }

    function csvCell(v) {
      v = v == null ? '' : String(v);
      return /[",\n\r]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
    }

    function exportRows() {
      if (!full) return;

      var lines = [full.cols.map(csvCell).join(',')];

      rows.forEach(function (r) {
        if (r.hidden) return;

        var values = full.rows[r.dataset.id];
        if (!values) return;

        lines.push(values.map(csvCell).join(','));
      });

      var blob = new Blob(['﻿' + lines.join('\r\n')],
                          { type: 'text/csv;charset=utf-8' });
      var url  = URL.createObjectURL(blob);
      var a    = document.createElement('a');
      var stem = (exportEl && exportEl.dataset.name) || 'inspections';

      a.href = url;
      a.download = stem + '-' + new Date().toISOString().slice(0, 10) + '.csv';
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);

      /* Freed on the next tick rather than immediately: some browsers
         have not finished reading the blob when click() returns. */
      setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    }

    if (exportEl) exportEl.addEventListener('click', exportRows);

    apply();
  }
})();


/* ═══════ The headline figures fold away ═══════
   Four tiles across the top of a page built to fit one screen: worth
   having, and worth being able to put away when the map and the
   charts are what is being read. The choice is remembered per
   browser, because a reader who wants them away wants them away
   tomorrow too - and a browser that refuses to remember (private
   windows do) simply opens with them showing. */
(function () {
  var btn = document.getElementById('ops-stats-toggle');
  var row = document.getElementById('ops-stats');
  if (!btn || !row) return;

  var KEY = 'cok.exec.headline';

  function set(open, remember) {
    row.hidden = !open;
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    btn.classList.toggle('on', open);

    if (remember) {
      try { localStorage.setItem(KEY, open ? '1' : '0'); } catch (e) { /* nothing to do */ }
    }

    /* Every card below just changed height. Chart.js watches its own
       container and redraws itself; Leaflet does not, and has to be
       told once the browser has laid the new height out. */
    if (window.__charts && window.__charts['cok-map']) {
      setTimeout(function () { window.__charts['cok-map'].resize(); }, 60);
    }
  }

  var saved = null;
  try { saved = localStorage.getItem(KEY); } catch (e) { /* nothing to do */ }

  set(saved !== '0', false);

  btn.addEventListener('click', function () { set(row.hidden, true); });
})();

/* ═══════ Full view ═══════
   A chart's own canvas is moved into the shared frame rather than
   redrawn there, so the full view can never show different numbers
   from the small one - it is the same chart, only bigger. */
(function () {
  var modal = document.getElementById('chart-modal');
  if (!modal) return;

  var body     = document.getElementById('chart-modal-body');
  var title    = document.getElementById('chart-modal-title');
  var closeBtn = document.getElementById('chart-modal-close');

  var homeParent = null, homeNext = null, openEl = null, openKey = null;

  function resizeOpenChart() {
    var chart = openKey && window.__charts ? window.__charts[openKey] : null;
    if (chart) chart.resize();
  }

  /* Whatever the button names, not only a chart: the element with
     that id is moved into the frame as it stands. A chart is the
     common case and gets resized once it arrives; a list is just
     markup and needs nothing. Either way the frame shows the one
     that was already on the page rather than a second copy of it. */
  function open(btn) {
    var key = btn.dataset.chart;
    var el  = document.getElementById(key);
    if (!el) return;

    openEl     = el;
    openKey    = key;
    homeParent = el.parentElement;
    homeNext   = el.nextSibling;

    title.textContent = btn.dataset.title || '';
    body.appendChild(el);

    /* A panel that filters itself is told what to show before it is
       shown - and told to show everything when no preset is named, so
       it never opens still carrying the last tile's choice. */
    if (typeof el.__preset === 'function') el.__preset(btn.dataset.preset || '');

    modal.classList.add('on');
    document.documentElement.style.overflow = 'hidden';
    resizeOpenChart();
  }

  function dismiss() {
    if (!openEl) return;
    if (homeNext) homeParent.insertBefore(openEl, homeNext);
    else homeParent.appendChild(openEl);
    modal.classList.remove('on');
    document.documentElement.style.overflow = '';
    resizeOpenChart();
    openEl = null;
    openKey = null;
  }

  document.querySelectorAll('.chart-expand').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      open(btn);
    });
  });

  closeBtn.addEventListener('click', dismiss);
  modal.addEventListener('click', function (e) { if (e.target === modal) dismiss(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal.classList.contains('on')) dismiss();
  });

  /* A chart resized while its canvas sits off in the modal would
     otherwise report the modal's own size back to the small card the
     moment it returns - asked again, in its real home, once shown. */
  window.addEventListener('resize', function () {
    if (modal.classList.contains('on')) resizeOpenChart();
  });
})();
</script>
@endsection

@push('styles')
{{-- Esri's own face, where the machine has it; Nunito Sans is the
     closest free stand-in and carries Windows, where Avenir Next is
     never installed. Both are listed in --f-head below. --}}
<link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
  /* ═══════ The reference's own skin ═══════
     ArcGIS Dashboards' light theme as that dashboard states it: a
     grey-green page, panels one shade lighter outlined in a third
     rather than shadowed, near-black green-grey text, and the header
     green that also marks a selection. Avenir Next at 14px is Esri's
     own type. All of it scoped to this page by living in its own
     pushed block - no other screen moves with it. */
  body{
    --esri-page:#d9dcd9; --esri-el:#f3f6f3; --esri-line:#d3d6d3;
    --esri-text:#343734; --esri-green:#7bb974; --esri-greenDark:#5e9a58;

    --f-head:'Avenir Next','Avenir Next LT Pro','Nunito Sans','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Avenir Next','Avenir Next LT Pro','Nunito Sans','Segoe UI',Helvetica,Arial,sans-serif;

    --ink:var(--esri-text); --body-text:#4c504c; --tertiary:#6b6f6b;
    --canvas:#e8ebe8; --white:var(--esri-el); --border:var(--esri-line);

    --topbar-h:48px; --scope-h:32px;

    font-size:14px; background:var(--esri-page);
  }
  .content{background:var(--esri-page)}

  /* ═══════ Header ═══════
     The reference's header, which the app's own topbar becomes here
     rather than a second bar being stacked under it: white on green,
     title and subtitle on one line (the reference calls that
     subtitlePlacement "sameLine"). The menu toggle stays, so the real
     sidebar - and every other screen - is still one click away.
     --topbar-h drives the sidebar's own offset too, so setting it
     here keeps both in step. */
  .topbar{background:var(--esri-green);padding:0 14px;box-shadow:none;border-bottom:0}
  .topbar .brand>div{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
  .topbar .brand h1{font-size:16px;font-weight:700;letter-spacing:0;color:#fff}
  .topbar .brand p{font-size:11.5px;font-weight:600;letter-spacing:.6px;
                   color:rgba(255,255,255,.88)}
  .topbar .mark{width:26px;height:26px;background:rgba(255,255,255,.2);font-size:10px}
  .topbar .mark-img{width:28px;height:28px}
  .menu-toggle{border-color:rgba(255,255,255,.55);color:#fff;padding:6px 10px}
  .menu-toggle:hover{background:rgba(255,255,255,.18);color:#fff}
  .menu-toggle .bars i{background:#fff}
  .menu-toggle .lbl{display:none}
  .tb-right .who,.tb-right .tb-box,.tb-right a.tb-btn{display:none}

  /* overflow-y:auto rather than hidden - the sizing below is tuned to
     need no scrollbar on a normal desktop screen, but a scrollbar
     that only sometimes appears beats data silently clipped away on
     a shorter one. */
  .content{padding:7px 9px;height:calc(100vh - var(--topbar-h));overflow-y:auto}

  /* ═══════ Scope strip ═══════
     What the page is narrowed to, and a link off each narrowing to
     drop it. Reads as one line of the header's own family, not as a
     filter panel - the reference has no filter panel and this is not
     one, only the way back from a bar, a row or the map's own
     activity list. */
  .ops-scope{display:flex;align-items:center;justify-content:space-between;gap:12px;
             flex-wrap:wrap;min-height:var(--scope-h);margin:0 0 7px;
             background:var(--esri-el);border:1px solid var(--esri-line);padding:0 10px}
  .sc-set{display:flex;align-items:center;gap:7px;flex-wrap:wrap;min-height:30px}
  .sc-label{font-family:var(--f-head);font-size:9.5px;font-weight:700;letter-spacing:.9px;
            text-transform:uppercase;color:var(--tertiary)}
  .sc-fixed{font-family:var(--f-head);font-size:12.5px;font-weight:600;color:var(--esri-text)}
  .sc-fixed+.sc-fixed::before,.sc-chip+.sc-fixed::before{content:'·';margin-right:7px;color:var(--tertiary)}
  .sc-chip{display:inline-flex;align-items:center;gap:6px;text-decoration:none;
           font-family:var(--f-head);font-size:12px;font-weight:600;color:#fff;
           background:var(--esri-green);padding:3px 9px;transition:background .15s}
  .sc-chip:hover{background:var(--esri-greenDark)}
  .sc-chip i{font-style:normal;font-size:14px;line-height:1;opacity:.85}
  .sc-clear{font-family:var(--f-head);font-size:11px;font-weight:700;letter-spacing:.7px;
            text-transform:uppercase;color:var(--esri-greenDark);text-decoration:none;
            border-bottom:1px solid transparent;white-space:nowrap}
  .sc-clear:hover{border-bottom-color:var(--esri-greenDark)}
  .sc-right{display:flex;align-items:center;gap:10px;flex-shrink:0}
  .sc-btn{width:24px;height:24px;display:inline-flex;align-items:center;justify-content:center;
          padding:0;cursor:pointer;background:var(--esri-el);color:var(--tertiary);
          border:1px solid var(--esri-line);transition:all .15s}
  .sc-btn svg{width:12px;height:12px;fill:currentColor;display:block}
  .sc-btn:hover{border-color:var(--esri-green);background:#eaf3e6;color:var(--esri-greenDark)}
  .sc-btn.on{background:var(--esri-green);border-color:var(--esri-green);color:#fff}


  /* ═══════ Cards ═══════
     The reference's panels: the element fill, a 1px outline in the
     outline colour, no shadow, and the tight padding a one-screen
     layout needs. Captions are the reference's own 18px bold. */
  .card{position:relative;background:var(--esri-el);padding:7px 10px;margin:0 0 8px;
        border:1px solid var(--esri-line);box-shadow:none}
  .card>h3,.card-head h3{font-size:18px;font-weight:700;line-height:1.25;color:var(--esri-text)}
  .card>h3{margin:0 0 6px;padding-right:28px}
  .card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;
             flex-wrap:wrap;margin-bottom:16px}
  .card-head h3{margin-bottom:2px}
  .card-head .desc{margin-bottom:0;max-width:62ch}

  /* ═══════ Stat tiles ═══════ */
  .stats{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));margin-bottom:18px}
  .stat{background:var(--white);padding:18px 20px;box-shadow:var(--shadow-sm);
        border-left:4px solid var(--border)}
  .stat.t{border-left-color:var(--primary)} .stat.g{border-left-color:var(--success)}
  .stat.y{border-left-color:var(--warning)} .stat.r{border-left-color:var(--danger)}
  .stat b{display:block;font-family:var(--f-head);font-size:27px;font-weight:800;color:var(--ink);
          line-height:1.1;font-variant-numeric:tabular-nums}
  .stat span{display:block;font-family:var(--f-head);font-size:10px;font-weight:600;letter-spacing:.6px;
             text-transform:uppercase;color:var(--tertiary);margin-top:6px;line-height:1.5}
  .card .stats .stat{box-shadow:none;background:var(--canvas)}

  .mini-stats{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(120px,1fr))}
  .mini-stat{background:var(--canvas);padding:14px 16px;border-left:3px solid var(--border);text-align:center}
  .mini-stat.r{border-left-color:var(--danger)}
  .mini-stat b{display:block;font-family:var(--f-head);font-size:23px;font-weight:800;color:var(--ink)}
  .mini-stat span{display:block;font-family:var(--f-head);font-size:9.5px;font-weight:600;letter-spacing:.6px;
                  text-transform:uppercase;color:var(--tertiary);margin-top:4px}

  /* ═══════ Charts ═══════ */
  .chart-grid{display:grid;gap:18px;grid-template-columns:1fr}
  @media(min-width:900px){.chart-grid{grid-template-columns:repeat(2,1fr)}}
  .chart-box{position:relative;height:250px}
  .donut-wrap{position:relative}

  /* ═══════ Full view ═══════ */
  /* The card's own corner, not the chart's: inside the chart box it
     stood over the first bar or the top of the pie, and sat at a
     different height on every card depending on how tall that card's
     chart happened to be. */
  .chart-expand{position:absolute;top:5px;right:5px;z-index:5;width:24px;height:24px;
                display:flex;align-items:center;justify-content:center;padding:0;
                border:1px solid var(--esri-line);background:var(--esri-el);color:var(--tertiary);
                cursor:pointer;transition:all .15s}
  .chart-expand svg{width:12px;height:12px;fill:currentColor;display:block}
  .chart-expand:hover{border-color:var(--esri-green);color:var(--esri-greenDark);background:#eaf3e6}

  /* Above Leaflet, whose controls sit at 1000 - see .map-wrap below
     for why that number matters here at all. */
  /* The full view fills the window. A chart opened "full" into a
     card two thirds the size of the screen was never full, and a
     twelve-column table in one was worse - it is the one place on
     this page where space is not scarce, so it takes all of it. */
  .chart-modal{display:none;position:fixed;inset:0;z-index:1200;background:rgba(20,24,28,.72);
               padding:0}
  .chart-modal.on{display:flex;align-items:stretch;justify-content:stretch}
  .chart-modal-card{background:var(--esri-el);width:100%;max-width:none;height:100vh;
                     display:flex;flex-direction:column;box-shadow:none}
  .chart-modal-head{display:flex;align-items:center;justify-content:space-between;gap:14px;
                     padding:8px 14px;background:var(--esri-green);flex-shrink:0}
  .chart-modal-head span{font-family:var(--f-head);font-size:14px;font-weight:700;color:#fff}
  .chart-modal-head button{border:0;background:none;font-size:24px;line-height:1;
                            color:#fff;cursor:pointer;padding:0 6px;opacity:.9}
  .chart-modal-head button:hover{opacity:1}
  .chart-modal-body{flex:1;position:relative;padding:14px 16px;min-height:0;overflow:auto}
  .chart-modal-body canvas{max-height:100%}

  /* ═══════ Snapshot grid ═══════
     The same arrangement ArcGIS Dashboards' own reference examples
     use, kept to roughly the same proportions: indicators and a mix
     chart across the top, a category breakdown beside the map, the
     map's own summary beneath it, a trend and the day's worst catches
     stacked to the right. A plain stack below 900px, since 8 widgets
     this way cannot both fit one screen and stay readable at phone
     width - the reference dashboard's own mobile view gives up on
     that too. The real arrangement, one screen, no scroll, from
     900px up: with no filter bar and a thin topbar there is little
     chrome left to account for. */
  /* Tight gaps throughout: every pixel between two cards is a pixel
     the map does not have, and the map is the one thing on this page
     that is worth more the bigger it is. */
  .ops-grid{display:flex;flex-direction:column;gap:8px}
  .ops-left,.ops-lower,.ops-mapcol,.ops-right{display:flex;flex-direction:column;gap:8px;min-width:0}
  .ops-indicators{display:grid;gap:8px;grid-template-columns:repeat(auto-fit,minmax(140px,1fr))}

  /* ═══════ Indicators ═══════
     The reference's indicator widget: its caption at the top in the
     same 18px bold every other panel uses, and the figure itself
     centred and large underneath. Plain text colour, not a band
     colour - the reference keeps its colour for the map, the one pie
     and the category bars, and so does this. */
  .ops-indicators .stat{display:flex;flex-direction:column;background:var(--esri-el);
        border:1px solid var(--esri-line);box-shadow:none;padding:7px 12px 10px;min-height:0}
  .ops-indicators .stat span{order:-1;font-family:var(--f-head);font-size:14.5px;font-weight:700;
        letter-spacing:0;text-transform:none;color:var(--esri-text);margin:0;line-height:1.25}
  .ops-indicators .stat b{flex:1;display:flex;align-items:center;justify-content:center;
        font-size:40px;font-weight:600;color:var(--esri-text);line-height:1}

  /* Every chart card fills its own card, rather than holding a fixed
     chart height with whatever is left over showing as white space.
     The right column is two cards now, not three, so this is what
     keeps both of them squared off against the map column beside
     them. */
  .geo-card,.ops-mix,.ops-trend{display:flex;flex-direction:column}
  .geo-card .chart-box{flex:1;min-height:220px}
  .ops-mix .chart-box,.ops-trend .chart-box{flex:1;height:auto;min-height:200px}

  /* The donut wrapper is the mix's own chart box; it has to be able
     to shrink with it, or the canvas inside keeps a height the card
     no longer has. */
  .donut-wrap{min-height:0}

  @media(min-width:900px){
    /* One screen: the viewport less the header, the content padding,
       and the scope strip with its own gap. */
    .ops-grid{flex-direction:row;align-items:stretch;
              height:calc(100vh - var(--topbar-h) - 14px - var(--scope-h) - 7px);
              min-height:480px}
    .ops-left{flex:0 0 67.5%;max-width:67.5%}
    .ops-right{flex:1;min-width:260px}
    .ops-indicators{flex:0 0 auto}
    .ops-lower{flex-direction:row;align-items:stretch;flex:1;min-height:0}
    .ops-lower .geo-card{flex:0 0 25%;max-width:25%}
    .geo-card,.geo-card .chart-box,.ops-mapcol{min-height:0}
    .ops-mapcol{flex:1}
    .map-card{display:flex;flex-direction:column;flex:0 0 70%;min-height:0}
    .map-card .map-wrap{flex:1;min-height:0}
    .map-card .map-wrap #cok-map{height:100%}
    /* Under the map there is money and nothing else. */
    .ops-fines{flex:1;min-height:0}
    .ops-fines .card{min-height:0;overflow-y:auto}
    /* The share the danger panel held is given back to these two
       rather than left as a gap at the foot of the column. The trend
       takes the larger half: it carries two axes, six labels and a
       legend, where the mix is one pie and its own legend. */
    .ops-mix{flex:45;min-height:0}
    .ops-trend{flex:55;min-height:0}

    /* One screen means the column's height is fixed and the cards
       divide it, so every chart box here has to be free to shrink -
       a floor of its own would push the card past its share, and the
       whole page would gain a scrollbar on a shorter screen. The
       floors above stay for the stacked layout under 900px, where
       nothing constrains the height and a chart would otherwise
       collapse to nothing. */
    .geo-card .chart-box,.ops-mix .chart-box,.ops-trend .chart-box{min-height:0}
  }

  /* ═══════ Fines ═══════
     Three figures across the band under the map, built like the
     headline tiles at the top of the page: the caption above, the
     amount large in the middle, and one quiet line of context under
     it. Each opens the register on the rows it counts. */
  .ops-fines{display:grid;gap:8px;grid-template-columns:repeat(3,1fr)}

  .fine-card{position:relative;display:flex;flex-direction:column;
             padding:8px 12px 10px}
  .fine-card .stat-open{top:6px;right:6px}

  .fine-cap{font-family:var(--f-head);font-size:13.5px;font-weight:700;color:var(--esri-text);
            line-height:1.25}
  .fine-card>b{flex:1;display:flex;align-items:center;justify-content:center;gap:5px;
               font-family:var(--f-head);font-size:28px;font-weight:600;line-height:1;
               color:var(--esri-text);font-variant-numeric:tabular-nums;
               padding:6px 0;min-width:0;overflow:hidden}
  .fine-card>b small{font-size:10px;font-weight:700;letter-spacing:.7px;color:var(--tertiary);
                     align-self:flex-end;padding-bottom:3px}
  /* The quiet line under each figure is the way into the register:
     the button opens the rows this page holds, the line opens every
     fine the City has. */
  .fine-note{font-family:var(--f-head);font-size:10px;font-weight:600;letter-spacing:.5px;
             text-transform:uppercase;color:var(--tertiary);text-align:center;line-height:1.3;
             text-decoration:none;border-bottom:1px solid transparent;align-self:center}
  a.fine-note:hover{color:var(--esri-greenDark);border-bottom-color:var(--esri-greenDark)}
  .fine-cap{padding-right:24px}

  /* The two halves of the total, told apart by a line of colour at
     the foot rather than by colouring the figures themselves. */
  .fine-card.paid{border-bottom:3px solid var(--success)}
  .fine-card.owed{border-bottom:3px solid var(--warning)}

  @media(max-width:899px){.ops-fines{grid-template-columns:1fr}}

  /* ═══════ Map ═══════ */
  /* z-index:0 rather than nothing: it makes the map's own box a
     stacking context, which keeps everything Leaflet draws inside it
     inside it. Leaflet gives its controls z-index 1000 and its
     attribution the same, and a plain position:relative parent is
     not a stacking context - so without this those controls are
     stacked against the whole page and paint over whatever sits
     above the map, the full-view frame included. */
  .map-wrap{position:relative;z-index:0}
  #cok-map{height:430px;width:100%;background:var(--canvas)}

  /* ═══════ Map tools ═══════
     The reference's legend and its selector, docked in the map's own
     corner the way its map tools are, rather than printed as a strip
     underneath it. */
  .map-tools{position:absolute;top:110px;right:8px;z-index:450;width:188px;
             max-height:62vh;overflow-y:auto;font-family:var(--f-head)}
  /* Handed to Leaflet as one of the map's own controls (see the
     script), which positions and stacks it itself and carries it
     along when the map is moved into the full view. The absolute
     placement above is what holds it in the corner until then - and
     if Leaflet never loaded at all. */
  .map-tools.leaflet-control{position:static;z-index:auto;margin:6px 10px 0;clear:both;
                             max-height:calc(100% - 140px)}
  /* Leaflet's corner holds no height of its own, so a panel taller
     than the map was cut off at its edge rather than scrolling
     inside it - the max-height above has nothing to measure against
     until the corner has one. The corner ignores pointer events
     (Leaflet's own rule); only the control inside it takes them, so
     filling the height costs the map no clicks. */
  #cok-map .leaflet-top.leaflet-right{height:100%}
  /* ---- The panel ----
     One panel now, with a section each for what is drawn and what
     the colours mean, instead of a stack of two that each needed
     their own header and their own fold. */
  .map-tools{background:var(--esri-el);border:1px solid var(--esri-line);
             box-shadow:0 1px 4px rgb(0 0 0 / 14%);padding:7px 9px 8px}
  .mt-sec+.mt-sec{margin-top:7px;padding-top:7px;border-top:1px solid var(--esri-line)}
  .mt-sec h4{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.9px;
             text-transform:uppercase;color:var(--esri-text);margin:0 0 3px}
  .mt-row{display:flex;align-items:center;gap:7px;padding:4px 0;cursor:pointer;
          font-size:12px;font-weight:600;color:var(--esri-text);line-height:1.3}
  .mt-row.mt-static{cursor:default;color:var(--body-text)}
  .mt-row input{margin:0;accent-color:var(--esri-greenDark);flex-shrink:0;cursor:pointer}
  .mt-row i{display:inline-block;width:11px;height:11px;border-radius:50%;flex-shrink:0}
  .mt-row span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mt-row b{font-size:11px;font-weight:700;color:var(--tertiary);font-variant-numeric:tabular-nums}
  .mt-every{border-bottom:1px solid var(--esri-line);margin-bottom:3px;padding-bottom:5px}
  .mt-link{display:block;margin-top:6px;padding-top:6px;border-top:1px solid var(--esri-line);
           font-size:11px;font-weight:700;color:var(--esri-greenDark);text-decoration:none;
           line-height:1.35}
  .mt-link:hover{text-decoration:underline}

  /* ---- The buttons ----
     Square, symbol only, stacked as one bar in the map's corner -
     the shape Leaflet gives its own zoom control, so the basemap
     switcher that Leaflet adds between them belongs to the same run
     of buttons rather than looking like a stray. */
  .map-btns{position:absolute;top:8px;right:8px;z-index:450;
            display:flex;flex-direction:column;background:var(--esri-el);
            border:1px solid var(--esri-line);box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  .map-btns.leaflet-control{position:static;z-index:auto;margin:10px 10px 0;clear:both}
  .map-btns button{width:30px;height:30px;display:flex;align-items:center;justify-content:center;
                   padding:0;border:0;background:none;cursor:pointer;color:var(--esri-text);
                   transition:background .15s,color .15s}
  .map-btns button+button{border-top:1px solid var(--esri-line)}
  .map-btns button svg{width:15px;height:15px;fill:currentColor;display:block}
  .map-btns button:hover{background:#eaf3e6;color:var(--esri-greenDark)}
  .map-btns button.on{background:var(--esri-green);color:#fff}
  .map-btns button.busy{background:#eaf3e6;color:var(--esri-greenDark);opacity:.7}
  .map-btns button.failed{background:#FDECEA;color:#C62828}
  .map-btns button:disabled{opacity:.45;cursor:not-allowed}

  /* Leaflet's basemap switcher, squared off to match the buttons it
     now sits among. */
  #cok-map .leaflet-control-layers{background:var(--esri-el);border:1px solid var(--esri-line);
                                   border-radius:0;box-shadow:0 1px 4px rgb(0 0 0 / 14%);
                                   margin:6px 10px 0}
  #cok-map .leaflet-control-layers-toggle{width:28px;height:28px;background-size:17px 17px}

  /* Leaflet's zoom control, the same. */
  #cok-map .leaflet-bar{border:1px solid var(--esri-line);border-radius:0;
                        box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  #cok-map .leaflet-bar a{border-radius:0;color:var(--esri-text);background:var(--esri-el);
                          width:28px;height:28px;line-height:28px}
  #cok-map .leaflet-bar a:hover{background:#eaf3e6;color:var(--esri-greenDark)}

  @media(max-width:699px){.map-tools{width:150px}}

  /* The map card carries the map and nothing else, so it gives up
     its own padding: the map runs to the card's outline, the way the
     reference's map widget does. The branch with no coordinates to
     draw keeps the padding, having words in it rather than a map. */
  .map-card{padding:0}
  .map-blank{padding:9px 12px}
  .map-btns .chart-expand{position:static;width:30px;height:30px;border:0;background:none;
                          color:var(--esri-text)}
  .map-btns .chart-expand svg{width:15px;height:15px}
  .map-btns .chart-expand:hover{background:#eaf3e6;color:var(--esri-greenDark)}

  /* In the full view the map is already as big as it goes. */
  .chart-modal-body #cok-map{height:100%}
  .chart-modal-body .map-expand{display:none}

  /* ═══════ Off-page panels ═══════
     Rendered with the page, shown only once the shared frame takes
     one in. The list fills the frame and scrolls inside it, with its
     own header staying put as it does. */
  .offstage{display:none}
  .list-pane{display:flex;flex-direction:column;height:100%;min-height:0}
  /* In the full-window frame the panel has the whole height to use,
     so the table takes what the filters and the count line leave. */
  .chart-modal-body .list-pane{height:100%}
  .list-head{display:flex;align-items:baseline;gap:8px;flex-wrap:wrap;margin-bottom:10px;
             font-family:var(--f-head);font-size:12.5px;color:var(--esri-text)}
  .list-head b{font-size:17px;font-weight:700;font-variant-numeric:tabular-nums}
  .list-head span{font-weight:600}
  .list-note{color:var(--tertiary);font-size:11.5px}
  /* One row that stays one row: nothing wraps, and a frame too
     narrow to hold every control scrolls it sideways rather than
     stacking into a second line and stealing the table's height. */
  .list-filters{display:flex;align-items:center;gap:6px;flex-wrap:nowrap;overflow-x:auto;
                margin-bottom:10px;padding-bottom:10px;
                border-bottom:1px solid var(--esri-line)}
  .list-filters>*{flex:0 0 auto}
  .list-filters input,.list-filters select{font-family:var(--f-head);font-size:12px;
        color:var(--esri-text);background:var(--esri-el);border:1px solid var(--esri-line);
        padding:4px 6px;height:28px}
  .list-filters select{max-width:124px}
  .list-filters input[type="date"]{width:120px}
  .list-filters input:focus,.list-filters select:focus{outline:2px solid var(--esri-green);
        outline-offset:-2px}
  .list-filters .lf-grow{flex:1 1 150px;min-width:120px}
  .lf-dates{display:flex;align-items:center;gap:5px;font-family:var(--f-head);font-size:11.5px;
            color:var(--tertiary)}
  .lf-clear{font-family:var(--f-head);font-size:11px;font-weight:700;letter-spacing:.6px;
            text-transform:uppercase;color:var(--esri-greenDark);background:none;border:0;
            cursor:pointer;padding:4px 2px;white-space:nowrap}
  .lf-clear:hover{text-decoration:underline}
  .lf-export{display:inline-flex;align-items:center;gap:6px;height:28px;padding:0 10px;
             margin-left:auto;cursor:pointer;white-space:nowrap;
             font-family:var(--f-head);font-size:11px;font-weight:700;letter-spacing:.6px;
             text-transform:uppercase;color:#fff;background:var(--esri-greenDark);
             border:1px solid var(--esri-greenDark);transition:background .15s}
  .lf-export svg{width:12px;height:12px;fill:currentColor;display:block}
  .lf-export:hover{background:var(--esri-green)}

  .list-wrap{flex:1;min-height:0;overflow:auto}
  /* Twelve columns do not fit a frame this wide at a readable size,
     so the table keeps its width and the wrapper scrolls. */
  .list-tbl{min-width:1180px;border-collapse:collapse}
  /* The column titles carry weight now: dark on a tinted ground with
     the header green beneath them, rather than the pale grey caps
     they were, which a reader had to hunt for. */
  .list-wrap thead th{position:sticky;top:0;z-index:1;background:#e4eee1;
        color:var(--esri-text);font-weight:800;font-size:10.5px;letter-spacing:.8px;
        border-bottom:2px solid var(--esri-green);white-space:nowrap}
  .list-wrap td{vertical-align:middle;padding:6px 10px}
  .list-wrap th{padding:7px 10px}
  .list-wrap td small{display:block;font-size:11px;color:var(--tertiary);margin-top:1px}
  .list-upi{font-variant-numeric:tabular-nums;white-space:nowrap;color:var(--body-text)}

  /* A column each for the things that would otherwise set the
     table's width for it: the counter stays narrow, and a long
     premises name is cut with its full text kept on the title. */
  .list-no-h,.list-no{width:46px}
  .list-no{color:var(--tertiary);font-variant-numeric:tabular-nums;font-size:11.5px}
  .list-owner,.list-name{max-width:230px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .list-name a{font-weight:700;color:var(--esri-text);text-decoration:none}
  .list-name a:hover{color:var(--esri-greenDark);text-decoration:underline}
  .list-tbl .num{font-variant-numeric:tabular-nums}
  .list-tbl td.num:not(.list-no){font-weight:700}

  /* The record, one click further than the report. */
  .list-act{width:64px;text-align:right}
  .row-view{display:inline-block;padding:3px 10px;font-family:var(--f-head);font-size:10.5px;
            font-weight:700;letter-spacing:.6px;text-transform:uppercase;text-decoration:none;
            color:var(--esri-greenDark);border:1px solid var(--esri-line);background:var(--esri-el);
            transition:all .15s}
  .row-view:hover{background:var(--esri-green);border-color:var(--esri-green);color:#fff}

  /* The two verdict columns, as pills - the same tones the rest of
     the platform gives a band. */
  .pill{display:inline-block;padding:3px 9px;font-family:var(--f-head);font-size:10.5px;
        font-weight:700;letter-spacing:.3px;white-space:nowrap}
  .pill.good{background:#E8F5E9;color:#2E7D32} .pill.fair{background:#E3F2FD;color:#1565C0}
  .pill.weak{background:#FFF3E0;color:#E65100} .pill.poor{background:#FDECEA;color:#C62828}

  /* The tile's own button, smaller than a card's: it stands in a
     corner barely 20px clear of the figure beside it. */
  .ops-indicators .stat{position:relative}
  .stat-open{top:4px;right:4px;width:20px;height:20px}
  .stat-open svg{width:10px;height:10px}
  /* The caption keeps clear of the button rather than running under
     it on a narrow tile. */
  .ops-indicators .has-open span{padding-right:22px}

  /* ═══════ Tables ═══════
     The reference's own table: medium scale, a 3px rule under the
     header, 1px gridlines, no striping, and its selection green on
     the row picked. A row carries the same link its name cell does
     (see the script), so the whole row is clickable. */
  .esri-tbl{font-size:13px}
  .esri-tbl th{background:var(--esri-el);border-bottom:3px solid var(--esri-line);
               padding:6px 9px;font-size:11px}
  .esri-tbl td{padding:6px 9px;border-bottom:1px solid var(--esri-line)}
  .esri-tbl td a{text-decoration:none;color:var(--esri-text)}
  tr.rowclick{cursor:pointer}
  tr.rowclick:hover td{background:#eaf3e6}
  tr.late td{background:#FDECEA}

  @media(max-width:699px){
    .card{padding:18px 16px}
    .chart-box{height:230px}
  }

  @media print{.chart-expand,.chart-modal{display:none!important}}
</style>
@endpush
