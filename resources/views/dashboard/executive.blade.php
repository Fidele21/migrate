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

  /* One link per slice of the compliance mix, in the order the chart
     draws them. The slice the page already stands on carries the link
     that drops it, so clicking the same slice twice is in and out
     again rather than a dead click. */
  $bandUrls = collect(array_keys(\App\Services\InspectionStats::BANDS))
      ->map(fn ($key) => $withFilter(['band' => ($filters['band'] ?? null) === $key ? null : $key]))
      ->all();

@endphp

{{-- One screen, laid out as the Esri reference lays its own out, and
     skinned the same way (see the style block). The green bar above is
     that dashboard's header: title and subtitle on one line, white on
     green.

     Under it, the one piece of chrome the page keeps: the filter, on
     a single line - activity, then where, then when. Every pixel it
     takes is a pixel off the map and the charts, which are what the
     page is for. --}}
@php
  /* The buttons carry short names; the full one rides along as the
     title. "Wastewater Management Inspection" spelled out on a filter
     row costs the width three other choices need. Config's own short
     name is the default, trimmed further here only where the row
     cannot afford it. */
  $typeShorts = [];
  foreach (config('inspection_types.groups') as $group) {
      foreach ($group['types'] as $code => $t) {
          $typeShorts[$code] = $t['short'] ?? $t['name'];
      }
  }

  $typeShorts = array_merge($typeShorts, [
      'petrol'      => 'Petrol Station',
      'waste_water' => 'Wastewater',
  ]);

  /* How many ways the page is narrowed, counting only what this
     account is free to widen again - a DEA's own district is not a
     filter they chose, so it is not one they can clear. */
  $activeCount = collect([
      $cityWide ? $district : null,
      $filters['sector'] ?? null,
      $filters['cell'] ?? null,
      $typeName,
      $bandName,
      $filters['period'] ?? null,
  ])->filter()->count();
@endphp

<div class="ops-filters">
  {{-- One line, three groups: what is being looked at, where, and
       when. Activity is a run of links rather than a control -
       choosing one is a page load either way, and each carries the
       rest of the scope with it through $withFilter. They sit inside
       the form only so that the whole filter is one flex line; links
       submit nothing. --}}
  <form method="get" class="of-bar" id="exec-filters">
    {{-- The activity rides along with every change made to the
         right: a GET form submits only its own fields and would
         otherwise drop it. --}}
    <input type="hidden" name="type" value="{{ $filters['type'] }}">
    @if($filters['corridor'] ?? null)<input type="hidden" name="corridor" value="1">@endif

    <nav class="of-seg" aria-label="Activity">
      <a class="{{ ! $filters['type'] && ! ($filters['corridor'] ?? null) ? 'on' : '' }}"
         href="{{ $withFilter(['type' => null, 'corridor' => null]) }}"
         title="Every activity">All</a>

      {{-- Every activity that stands on its own. --}}
      @foreach($plainTypes as $code => $name)
        <a class="{{ $filters['type'] === $code && ! ($filters['corridor'] ?? null) ? 'on' : '' }}"
           href="{{ $withFilter(['type' => $code, 'corridor' => null]) }}"
           title="{{ $name }}">{{ $typeShorts[$code] ?? $name }}</a>
      @endforeach

      {{-- And one entry per grouped activity. Hygiene Inspection holds
           every hygiene activity - the six chapters of the hygiene
           instructions and wastewater management - and seven buttons
           for them here would crowd out the four choices that were
           already on this row. So the group gets one button standing
           for all of them, and its members are offered on their own
           row underneath once it is the one in use. --}}
      @foreach($typeGroups as $token => $group)
        <a class="{{ $activeGroup === $token && ! ($filters['corridor'] ?? null) ? 'on' : '' }}"
           href="{{ $withFilter(['type' => $token, 'corridor' => null]) }}"
           title="{{ $group['blurb'] ?? $group['label'] }}">{{ $group['short'] }}</a>
      @endforeach

      {{-- Not a type of its own - a construction inspection the
           officer also flagged as standing on a main corridor. See
           the note on InspectionStats::base(). --}}
      <a class="{{ ($filters['corridor'] ?? null) ? 'on' : '' }}"
         href="{{ $withFilter(['type' => 'construction', 'corridor' => 1]) }}"
         title="Construction inspections on a main corridor">Main Corridor</a>
    </nav>

    <span class="of-div" aria-hidden="true"></span>

    @if($cityWide)
      <select class="of-sel {{ $district ? 'on' : '' }}" name="district" id="district" aria-label="District">
        <option value="">All districts</option>
        @foreach(array_keys(config('kigali')) as $d)
          <option value="{{ $d }}" @selected($district === $d)>{{ $d }}</option>
        @endforeach
      </select>
    @else
      {{-- Stated, not offered: a DEA cannot widen past their own
           district, so the control that would pretend otherwise is
           not drawn at all. --}}
      <span class="of-fixed" title="Your district">{{ $scopeName }}</span>
    @endif

    {{-- Sector and cell are offered whole-city until a district is
         picked, so neither waits on one - see
         DashboardController::locationOptions(). --}}
    <select class="of-sel {{ ($filters['sector'] ?? null) ? 'on' : '' }}"
            name="sector" id="sector" aria-label="Sector">
      <option value="">All sectors</option>
      @foreach($sectorOptions as $s)
        <option value="{{ $s }}" @selected(($filters['sector'] ?? null) === $s)>{{ $s }}</option>
      @endforeach
    </select>

    <select class="of-sel {{ ($filters['cell'] ?? null) ? 'on' : '' }}"
            name="cell" id="cell" aria-label="Cell">
      <option value="">All cells</option>
      @foreach($cellOptions as $c)
        <option value="{{ $c }}" @selected(($filters['cell'] ?? null) === $c)>{{ $c }}</option>
      @endforeach
    </select>

    <div class="date-field of-date">
      <button type="button" class="date-btn of-datebtn {{ ($filters['period'] ?? null) ? 'on' : '' }}"
              id="date-btn" aria-expanded="false" aria-controls="date-pop">
        <span>{{ $periodLabel }}</span><i>&#9662;</i>
      </button>

      {{-- A range and nothing else. The named periods - today, this
           quarter, the financial year - were a second way of saying
           what two dates already say, and the list they needed was
           taller than the map's own panel. Either end on its own is
           still a range: "since March" and "up to March" are both
           things a reader asks for, and executiveScope() names
           whichever it is given. --}}
      <div class="date-pop" id="date-pop">
        <div class="dp-custom">
          <div class="dp-group">Date range</div>
          <div class="dp-row">
            <label for="from">From</label>
            <input type="date" name="from" id="from" max="{{ date('Y-m-d') }}"
                   value="{{ $filters['from'] ?? '' }}">
          </div>
          <div class="dp-row">
            <label for="to">To</label>
            <input type="date" name="to" id="to" max="{{ date('Y-m-d') }}"
                   value="{{ $filters['to'] ?? '' }}">
          </div>
          <button type="button" class="btn btn-primary btn-sm dp-apply" id="date-apply">Apply range</button>

          {{-- The way back. Without it a reader who has set a range
               can only widen again by dropping every other filter
               too. --}}
          <button type="button" class="dp-clear" id="date-clear">All time</button>
        </div>
      </div>

      <input type="hidden" name="period" id="period" value="{{ $filters['period'] ?? '' }}">
    </div>

    <div class="of-right">
      {{-- The one filter with no control of its own: it is set by
           clicking a slice of the compliance mix, so it says so here
           and carries its own way out. Without this a reader who
           clicked a slice could only widen again by clearing
           everything. --}}
      @if($bandName)
        <a class="of-band" href="{{ $withFilter(['band' => null]) }}"
           title="Show every compliance band again">{{ $bandName }}<i>&times;</i></a>
      @endif

      @if($activeCount)
        <a class="of-clear" href="{{ route('dashboard') }}"
           title="Drop every filter">Clear <i>{{ $activeCount }}</i></a>
      @endif

      {{-- The way into My Box, which is where a Chief Inspector, a
           Senior Inspector or a Director does their actual work:
           this page says how the city stands, that box holds what is
           waiting on them. The topbar's own My Box button is hidden
           on this page (see the style block), so without this the
           three roles that now read this screen would have no way to
           their pile from it. The count is the box's own - see
           Document::scopeAwaitingAction(). --}}
      @php
        /* Each reason spelled out, so the number says what it is
           made of rather than only that something is there. */
        $inboxWhy = collect($inbox['reasons'])
            ->map(fn ($n, $why) => $n . ' ' . $why)
            ->implode(' · ');
      @endphp

      <a href="{{ route('mybox') }}" class="of-inbox {{ $inbox['total'] ? 'live' : '' }}"
         title="{{ $inbox['total'] ? 'My Box — ' . $inboxWhy : 'My Box — nothing is waiting on you' }}">
        <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1.4 2.2h13.2v7.1h-3.6a2.6 2.6 0 0 1-5.2 0H1.4zM1.4 10.7h3.1a4 4 0 0 0 7 0h3.1v3.1H1.4z"/>
        </svg>
        <span>Inbox</span>
        @if($inbox['total'])<i>{{ $inbox['total'] }}</i>@endif
      </a>

      {{-- The four headline figures fold away behind this, and the
           choice is remembered: a reader who wants the map and the
           charts at full height should not have to put the tiles away
           again on every visit. It lives out here rather than on the
           row itself, because a button inside something that can be
           hidden cannot bring it back. --}}
      <button type="button" id="ops-stats-toggle" class="sc-btn" aria-controls="ops-stats"
              aria-expanded="true" title="Headline figures" aria-label="Headline figures">
        <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1.2 8.8h3.1v6H1.2zM6.4 4.3h3.2v10.5H6.4zM11.7 1.2h3.1v13.6h-3.1z"/>
        </svg>
      </button>

      <noscript><button type="submit" class="btn btn-secondary btn-sm">Apply</button></noscript>
    </div>
  </form>

  {{-- The members of whichever grouped activity is in use.

       Drawn only then, so the row costs nothing on the way in: a
       reader who has not asked about hygiene is not shown seven
       activities of it. "All" is the group itself, which is the state
       the row appears in - so the way back out of one member is on
       the same row as the way into the next, and neither needs the
       whole filter cleared. --}}
  @if($activeGroup)
    @php $members = \App\Services\ActivityFilter::members($activeGroup); @endphp

    <nav class="of-sub" aria-label="{{ $typeGroups[$activeGroup]['label'] }}">
      <span class="of-sub-lbl">{{ $typeGroups[$activeGroup]['label'] }}</span>

      <a class="{{ $filters['type'] === $activeGroup ? 'on' : '' }}"
         href="{{ $withFilter(['type' => $activeGroup, 'corridor' => null]) }}"
         title="{{ $typeGroups[$activeGroup]['blurb'] ?? 'All of them together' }}">All</a>

      @foreach($members as $code => $name)
        <a class="{{ $filters['type'] === $code ? 'on' : '' }}"
           href="{{ $withFilter(['type' => $code, 'corridor' => null]) }}"
           title="{{ $liveTypes[$code] ?? $name }}">{{ $name }}</a>
      @endforeach
    </nav>
  @endif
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
        <b data-count="{{ $overview['entities'] }}">0</b>
        <span>{{ $petrolPanels ? 'Stations' : 'Premises' }}</span>
        <button type="button" class="chart-expand stat-open" data-chart="list-premises"
                title="List every premises" aria-label="List every premises">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
          </svg>
        </button>
      </div>

      {{-- Occupied buildings: how much follow-up work was done. One
           tile, and it counts visits - what that work moved is the
           card below, where the three outcomes stand together and
           each opens its own buildings. A tile counting only the ones
           that came up would be the same question answered twice,
           with the half that matters most left off. --}}
      @if($followUpPanels)
        <div class="stat t has-open">
          <b data-count="{{ $followUpPanels['visits']->count() }}">0</b><span>Follow-ups made</span>
          <button type="button" class="chart-expand stat-open" data-chart="list-followups"
                  title="List every follow-up visit" aria-label="List every follow-up visit">
            <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
              <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
            </svg>
          </button>
        </div>
      @endif

      @if($petrolPanels)
        <div class="stat r has-open">
          <b data-count="{{ $petrolPanels['stations']->count() }}">0</b>
          <span>For closure</span>
          {{-- The stations behind the figure, with the ground each is
               flagged on. The only place they are listed now - the
               right-hand card carried a second copy of the same rows
               with less room to say anything about them. --}}
          <button type="button" class="chart-expand stat-open" data-chart="list-closures"
                  title="List every station for permanent closure"
                  aria-label="List every station for permanent closure">
            <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
              <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
            </svg>
          </button>
        </div>
      @endif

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
      @endif

      {{-- The Summary. Where every other tile here is one figure, this
           one opens a panel of them: each inspection type read through
           its own named findings - sites on an expired permit, sites
           with no insurance - rather than through the measures every
           type has in common. See TypeSummary.

           The tile keeps the figure it has always carried, which is
           how many activities the scope holds any work for at all -
           the one number that says whether the panel behind it has
           anything in it before a reader opens it. --}}
      <div class="stat y has-open">
        <b data-count="{{ $liveWithWork->count() }}">0</b><span>The Summary</span>
        <button type="button" class="chart-expand stat-open" data-chart="list-summary"
                data-title="The Summary — each inspection type on its own terms"
                title="Open the Summary" aria-label="Open the Summary">
        <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
        </svg>
        </button>
      </div>
    </div>

    <div class="ops-lower">
      {{-- Every full-view button now stands in its own card's corner
           rather than over the chart drawing area, so it covers no
           bar and no slice, and a reader finds it in the same place on
           every card. --}}
      <section class="card geo-card">
        {{-- Narrowed to petrol, this slot answers the question only
             petrol raises: on what grounds must a station close. The
             location breakdown it otherwise holds is still reachable -
             the map beside it is the same places - and the grounds for
             closure are not reachable anywhere else on the screen. --}}
        @if($petrolPanels)
          <button type="button" class="chart-expand" data-chart="petrol-grounds"
                  data-title="Grounds for closure, and the criteria most failed"
                  title="Full view" aria-label="Full view">
            <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
              <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
            </svg>
          </button>
          <h3>Why stations must close</h3>
          {{-- The wrapper stands whether or not there is anything in
               it: the full-view button finds its panel by this id, and
               a button that silently did nothing on an empty scope
               would be worse than no button at all. --}}
          <div class="why-scroll" id="petrol-grounds">
          @if(collect($petrolPanels['breakdown']['bars'])->sum('failed'))
              @foreach($petrolPanels['breakdown']['bars'] as $bar)
                <div class="why-row">
                  <div class="why-label" title="{{ $bar['label'] }}">{{ $bar['label'] }}</div>
                  <div class="why-track">
                    <div class="why-fill" style="width:{{ $bar['pct'] }}%;background:{{ $bar['colour'] }}"></div>
                  </div>
                  <div class="why-val">
                    <b>{{ $bar['failed'] }}</b><i>/{{ $bar['assessed'] }}</i>
                  </div>
                </div>
              @endforeach

              @if(array_sum($petrolPanels['breakdown']['combinations']))
                <div class="why-combos">
                  @foreach($petrolPanels['breakdown']['combinations'] as $n => $count)
                    @if($count)
                      <div class="combo">
                        <b>{{ $count }}</b>
                        <span>{{ $n }} {{ Str::plural('ground', $n) }}</span>
                      </div>
                    @endif
                  @endforeach
                </div>
              @endif

              {{-- Below the grounds for closure, the ordinary checks
                   most stations fail - counted by station, so "nine
                   stations lack an extinguisher" and not "nine
                   answers said no". The column scrolls, so this costs
                   the screen nothing. --}}
              @if($petrolPanels['criteria']->count())
                @php $worst = max(1, (int) $petrolPanels['criteria']->max('premises_failed')); @endphp
                <h3 class="sub-h3">Criteria most failed</h3>
                @foreach($petrolPanels['criteria'] as $c)
                  @php $failed = (int) ($c->premises_failed ?? 0); @endphp
                  <div class="why-row">
                    <div class="why-label"
                         title="{{ trim(($c->section_title ?? '') . ' — ' . ($c->label ?? ''), ' —') }}">
                      {{ $c->label ?? '—' }}
                    </div>
                    <div class="why-track">
                      <div class="why-fill" style="width:{{ round(100 * $failed / $worst) }}%;background:#C2541C"></div>
                    </div>
                    <div class="why-val"><b>{{ $failed }}</b></div>
                  </div>
                @endforeach
              @endif
          @else
            <div class="empty" style="padding:18px 8px">
              <b>No siting failure</b>
              <span>No station in scope failed a siting check.</span>
            </div>
          @endif
          </div>
        @elseif($district && count($sectors))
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

                {{-- Finding one premises among several hundred dots.
                     An executive asked about a specific place arrives
                     knowing its name, its owner or its UPI, and the
                     map is where they are already looking - so the
                     search is a button on it rather than a trip to
                     the register. --}}
                <button type="button" id="map-find-toggle" aria-controls="map-find"
                        aria-expanded="false" title="Find a premises"
                        aria-label="Find a premises">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M6.9 1.3a5.6 5.6 0 1 0 3.4 10.05l3.2 3.2 1.25-1.25-3.2-3.2A5.6 5.6 0 0 0 6.9 1.3zm0 1.8a3.8 3.8 0 1 1 0 7.6 3.8 3.8 0 0 1 0-7.6z"/>
                  </svg>
                </button>

                <button type="button" id="map-tools-toggle" aria-controls="map-tools"
                        aria-expanded="false" title="Activities and legend"
                        aria-label="Activities and legend">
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
              {{-- Its own panel beside the legend's, because it
                   answers a different question: not "what is drawn"
                   but "where is this one". Matching is done against
                   the rows the map already holds - name, owner and
                   UPI all came down with them - so typing costs no
                   request. --}}
              <div class="map-find" id="map-find" hidden>
                <label class="mf-lab" for="map-find-q">Find a premises</label>
                <input type="search" id="map-find-q" autocomplete="off"
                       placeholder="Name, owner or UPI">
                <div class="mf-hits" id="map-find-hits"></div>
              </div>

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

                {{-- A key and a filter at once: the swatch is the
                     colour that band is drawn in on the map, and the
                     box beside it takes that band off the map. --}}
                <section class="mt-sec">
                  <h4>Legend</h4>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="good" checked>
                    <i style="background:#4CAF50"></i><span>85% and above</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="fair" checked>
                    <i style="background:#8BC34A"></i><span>70 to 84%</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="weak" checked>
                    <i style="background:#F39C12"></i><span>50 to 69%</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="poor" checked>
                    <i style="background:#E74C3C"></i><span>Below 50%</span>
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

          {{-- Each card carries the button the headline tiles carry,
               in the same corner: the rows behind the figure.

               One panel for all three, because the three figures are
               three readings of a single set of fines - but each card
               opens it already narrowed to its own, so Paid shows the
               fines money has come in against and Outstanding the
               ones still owing. The panel holds amount, paid and
               outstanding as columns either way, so the figure a
               reader clicked is a column they can add up. --}}
          <div class="card fine-card">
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
            <button type="button" class="chart-expand stat-open" data-chart="list-fines"
                    data-preset="status:Paid"
                    title="List the fines this money came from"
                    aria-label="List the fines this money came from">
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
            <button type="button" class="chart-expand stat-open" data-chart="list-fines"
                    data-preset="status:Owing"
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
      {{-- In petrol mode the frame takes the whole block - pie and
           the readable legend beside it - rather than the canvas
           alone, so the full view carries the numbers too. The chart
           is registered under both ids for that reason; see
           resizeOpenChart(). --}}
      <button type="button" class="chart-expand"
              data-chart="{{ $petrolPanels ? 'mix-full' : 'cMix' }}"
              data-title="{{ $petrolPanels ? 'Deliberation status' : 'Compliance mix' }}"
              title="Full view" aria-label="Full view">
        <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
        </svg>
      </button>
      {{-- Narrowed to petrol this is no longer a score mix: it is what
           each visit decided, permanent closure included, which is a
           score band's conclusion and not a score band. --}}
      <h3>{{ $petrolPanels ? 'Deliberation status' : 'Compliance mix' }}</h3>

      @if($petrolPanels)
        @php $delibTotal = collect($petrolPanels['deliberation'])->sum('count'); @endphp

        {{-- A proportional bar rather than a pie.
             Four outcomes in a column this narrow gave a pie no radius
             worth drawing once a legend stood beside it, and a canvas
             fighting its own aspect ratio is what "does not fit"
             looks like. A bar takes whatever width it is given, is
             crisp at any size, scales into the full view without
             being redrawn, and still answers the one question a
             proportion chart is for - how much of the whole. --}}
        <div class="mix-full" id="mix-full">
          @if($delibTotal)
            <div class="mix-bar" role="img"
                 aria-label="Deliberation outcomes across {{ $delibTotal }} stations">
              @foreach($petrolPanels['deliberation'] as $key => $band)
                @if($band['count'])
                  <span class="mb-seg" data-band="{{ $key }}"
                        style="flex:{{ $band['count'] }};background:{{ $band['colour'] }}"
                        title="{{ $band['label'] }} — {{ $band['count'] }} of {{ $delibTotal }}">
                    <i>{{ $band['count'] }}</i>
                  </span>
                @endif
              @endforeach
            </div>
          @endif

          {{-- Every figure stated outright: a reader should not have to
               hover anything to learn that nine stations must close,
               and the colour key the map is read by should not be
               behind a tooltip either. --}}
          <div class="mix-key" id="mix-key">
            @foreach($petrolPanels['deliberation'] as $key => $band)
              <div class="mk-row{{ $band['count'] ? '' : ' mk-zero' }}" data-band="{{ $key }}"
                   title="{{ $band['note'] }}">
                <i class="mk-dot" style="background:{{ $band['colour'] }}"></i>
                <span class="mk-label">{{ $band['label'] }}</span>
                <b class="mk-n">{{ $band['count'] }}</b>
                <span class="mk-pct">{{ $delibTotal ? round(100 * $band['count'] / $delibTotal) : 0 }}%</span>
              </div>
            @endforeach
          </div>
        </div>
      @else
        <div class="chart-box donut-wrap">
          <canvas id="cMix"></canvas>
        </div>
      @endif
    </section>

    {{-- Narrowed to petrol, this slot carries the two things the
         closure decision rests on: how siting scores against
         operations, and which stations are flagged. The six-month
         trend is a figure about the whole scope, and a reader who has
         come down to petrol is asking about particular stations. --}}
    @if($petrolPanels)
      <section class="card ops-trend petrol-right">
        <button type="button" class="chart-expand" data-chart="petrol-closures"
                data-title="Siting against operations, and the stations for closure"
                title="Full view" aria-label="Full view">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
          </svg>
        </button>
        <h3>Siting vs operations</h3>

        @php
          /* The scope these two drill through with, so the criteria
             behind a figure are the same premises the figure counted.
             The keys AnalysisController::filters() actually reads. */
          $analysisQ = array_filter([
              'district' => $filters['district'] ?? null,
              'sector'   => $filters['sector'] ?? null,
              'cell'     => $filters['cell'] ?? null,
              'period'   => $filters['period'] ?? null,
              'from'     => $filters['from'] ?? null,
              'to'       => $filters['to'] ?? null,
          ]);
        @endphp

        <div class="petrol-stack" id="petrol-closures">
        {{-- Each half opens its own criteria, the way the petrol
             category page's two gauges do - a figure a reader cannot
             get behind is a figure they cannot act on. --}}
        <div class="gap-pair">
          <a class="gap-one"
             href="{{ route('analysis.group', ['code' => 'petrol', 'group' => 'siting'] + $analysisQ) }}"
             title="Siting &amp; Design — every criterion behind this figure">
            <span>Siting <i class="gap-go">&rsaquo;</i></span>
            <b>{{ $petrolPanels['gap']['siting'] }}<i>%</i></b>
            <div class="gap-track"><div class="gap-fill siting"
                 style="width:{{ max(0, min(100, $petrolPanels['gap']['siting'])) }}%"></div></div>
          </a>
          <a class="gap-one"
             href="{{ route('analysis.group', ['code' => 'petrol', 'group' => 'operations'] + $analysisQ) }}"
             title="Operations &amp; Equipment — every criterion behind this figure">
            <span>Operations <i class="gap-go">&rsaquo;</i></span>
            <b>{{ $petrolPanels['gap']['operations'] }}<i>%</i></b>
            <div class="gap-track"><div class="gap-fill ops"
                 style="width:{{ max(0, min(100, $petrolPanels['gap']['operations'])) }}%"></div></div>
          </a>
        </div>

        @php
          $spread = $petrolPanels['gap']['operations'] - $petrolPanels['gap']['siting'];
        @endphp
        @if($spread > 0)
          <div class="gap-read">
            Stations run {{ $spread }} points better than they are sited. Operations can be
            corrected; where a station stands cannot.
          </div>
        @elseif($spread < 0)
          <div class="gap-read">
            Siting scores {{ abs($spread) }} points above operations, so what is failing here
            is how these stations are run rather than where they stand.
          </div>
        @endif

        {{-- The stations themselves are not listed here. They were,
             and that was a second copy of the rows the "For closure"
             tile now opens - in a column too narrow to say why any of
             them is flagged. One list, with its reasons, reached from
             the figure it belongs to. --}}
        </div>
      </section>

    @endif

    {{-- Narrowed to occupied buildings, this slot answers the question
         that activity is run for: the City writes to an owner, goes
         back, and either something was done or it was not.

         A proportional bar and its key, for the same reasons the petrol
         mix above is drawn that way - three outcomes in a column this
         narrow give a pie no radius worth having, and every figure is
         stated outright rather than left behind a tooltip. Each row of
         the key opens the buildings behind it: a count of buildings
         that did not improve is only useful if somebody can be sent to
         them. --}}
    @if($followUpPanels)
      <section class="card ops-trend fu-card">
        <button type="button" class="chart-expand" data-chart="fu-outcome"
                data-title="What the follow-ups achieved" title="Full view" aria-label="Full view">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
          </svg>
        </button>
        <h3>After the follow-up</h3>

        @php
          $fuTotal = $followUpPanels['premises']->count();

          /* Which list each row of the key opens. "Fell" and "No
             change" are one list - a building that went backwards and
             one that did not budge are both buildings the follow-up
             failed to move, which is the question being asked - and
             the list says which of the two each row is. */
          $fuPane = [
              'improved'  => 'list-risen',
              'unchanged' => 'list-stalled',
              'declined'  => 'list-stalled',
          ];
        @endphp

        <div class="fu-stack" id="fu-outcome">
          @if($fuTotal)
            <div class="mix-bar" role="img"
                 aria-label="Movement across {{ $fuTotal }} {{ Str::plural('building', $fuTotal) }} revisited">
              @foreach($followUpPanels['mix'] as $key => $m)
                @if($m['count'])
                  <span class="mb-seg" data-band="{{ $key }}"
                        style="flex:{{ $m['count'] }};background:{{ $m['colour'] }}"
                        title="{{ $m['label'] }} — {{ $m['count'] }} of {{ $fuTotal }}">
                    <i>{{ $m['count'] }}</i>
                  </span>
                @endif
              @endforeach
            </div>

            <div class="mix-key fu-key">
              @foreach($followUpPanels['mix'] as $key => $m)
                <button type="button"
                        class="mk-row chart-expand fu-open{{ $m['count'] ? '' : ' mk-zero' }}"
                        data-chart="{{ $fuPane[$key] }}"
                        title="{{ $m['label'] }} — list the buildings">
                  <i class="mk-dot" style="background:{{ $m['colour'] }}"></i>
                  <span class="mk-label">{{ $m['label'] }}</span>
                  <b class="mk-n">{{ $m['count'] }}</b>
                  <span class="mk-pct">{{ round(100 * $m['count'] / $fuTotal) }}%</span>
                </button>
              @endforeach
            </div>

            {{-- How far they moved, which is the half a count leaves
                 out: twelve buildings "risen" is a different finding
                 at two points than at twenty-five. The two means are
                 kept apart on purpose - averaged together they would
                 report that nothing happened. --}}
            <div class="fu-read">
              @if($followUpPanels['gained'] !== null)
                The buildings that came up gained
                <b>{{ $followUpPanels['gained'] }}</b> points on average.
              @endif
              @if($followUpPanels['lost'] !== null)
                Those that went backwards lost
                <b>{{ $followUpPanels['lost'] }}</b>.
              @endif
              @if($followUpPanels['gained'] === null && $followUpPanels['lost'] === null)
                Every building revisited scored exactly what it scored before.
              @endif
            </div>
          @else
            <div class="empty" style="padding:24px 10px">
              <b>No follow-up in this scope</b>
              <span>No building here has been inspected more than once
                    within the period chosen.</span>
            </div>
          @endif
        </div>
      </section>
    @endif

    {{-- The trend stands in both views. It was given up when the
         station list held this column; with the list moved to the
         tile that opens it, the space is better spent on the one
         chart showing whether enforcement is moving - and on petrol
         it is the same question, over petrol alone. Drawn once
         outside the branch, so the two cannot drift. --}}
    <section class="card ops-trend">
      <button type="button" class="chart-expand" data-chart="cTrend"
              data-title="{{ $petrolPanels ? 'Petrol stations — last 6 months' : 'Trend — last 6 months' }}"
              title="Full view" aria-label="Full view">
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
  {{-- Empty until asked for. Each of these lists is whole - every
       inspection, every premises, every fine the scope holds - and a
       city-wide year is thousands of rows apiece. Carried by the page
       they were ten megabytes of markup and over a minute to build,
       for panels most readers never open; fetched on the first click
       they cost the page nothing and the reader one request. See
       DashboardController::executiveList(). --}}
  @php
    /* A panel is a second request, and it reads the scope the same
       way the page did - so every part of the scope has to travel
       with it, the custom range, the band and the corridor flag
       included. The fines panel takes the whole scope too: the three
       cards above it now answer to the activity, so the rows behind
       them have to as well, or a figure would open a list that does
       not add up to it. */
    $paneWhere = array_filter([
        'band'     => $filters['band'] ?? null,
        'district' => $filters['district'] ?? null,
        'sector'   => $filters['sector'] ?? null,
        'cell'     => $filters['cell'] ?? null,
        'period'   => $filters['period'] ?? null,
        'from'     => $filters['from'] ?? null,
        'to'       => $filters['to'] ?? null,
    ], fn ($v) => $v !== null && $v !== '');

    $paneScope = array_filter([
        'type'     => $filters['type'] ?? null,
        'corridor' => $filters['corridor'] ?? null,
    ], fn ($v) => $v !== null && $v !== '') + $paneWhere;
  @endphp

  <div id="list-inspections" class="list-pane"
       data-src="{{ route('dashboard.list', ['pane' => 'inspections'] + $paneScope) }}"></div>

  <div id="list-premises" class="list-pane"
       data-src="{{ route('dashboard.list', ['pane' => 'premises'] + $paneScope) }}"></div>

  <div id="list-fines" class="list-pane"
       data-src="{{ route('dashboard.list', ['pane' => 'fines'] + $paneScope) }}"></div>

  {{-- ═══════ The Summary ═══════
       The unit's own summary sheet: a card per activity, then one
       table per inspection type, each read through its own named
       findings and broken down by place.

       An empty shell here, filled on the first click. The panel is
       five tables of eleven columns over however many places, and it
       carries filters of its own that re-fetch it - so it is built
       when a reader asks for it and rebuilt when they narrow it,
       rather than drawn into every page load for a panel most
       readers never open. See dashboard/partials/summary-panel. --}}
  <div id="list-summary" class="list-pane"
       data-src="{{ route('dashboard.list', ['pane' => 'summary-panel'] + $paneScope) }}"></div>

  {{-- The rows behind whichever Summary figure was clicked. One shell
       for all of them rather than one per column: eleven columns
       across however many types would be eleven empty panels on the
       page, each with its own request waiting to happen, where a
       reader opens one. The figure names its own rows and the frame
       fetches them - see the note on data-src in the modal script. --}}
  <div id="list-summary-col" class="list-pane"></div>

  {{-- Every station facing permanent closure, with the ground each
       is flagged on. Opened from the "For closure" tile, and the one
       place these rows are listed: a station told to close and not
       told why is not a finding anybody can act on, and the ground is
       the first thing its owner will contest. Rendered with the page
       rather than fetched, because this list is tens of rows at most
       - unlike the inspection and premises lists beside it. --}}
  @if($petrolPanels)
    <div id="list-closures" class="list-pane">
      <div class="list-head">
        <b>{{ $petrolPanels['stations']->count() }}</b>
        <span>{{ Str::plural('station', $petrolPanels['stations']->count()) }}
              for permanent closure</span>
        <span class="list-note">{{ $scopeName }}{{ $periodLabel ? ' · ' . $periodLabel : '' }}</span>
      </div>

      @if($petrolPanels['stations']->count())
        <div class="list-wrap">
          <table class="esri-tbl list-tbl">
            <thead>
              <tr>
                <th class="num list-no-h">#</th>
                <th>Station</th>
                <th>UPI</th>
                <th>District</th>
                <th>Sector</th>
                <th>Ground for permanent closure</th>
                <th class="num">Compliance</th>
                <th class="list-act"></th>
              </tr>
            </thead>
            <tbody>
              @foreach($petrolPanels['stations'] as $s)
                <tr class="rowclick" data-href="{{ route('inspection.show', $s->inspection_id) }}">
                  <td class="num list-no">{{ $loop->iteration }}</td>
                  <td class="list-name"><b>{{ $s->name ?: '—' }}</b></td>
                  <td>{{ $s->upi ?: '—' }}</td>
                  <td>{{ $s->district ?: '—' }}</td>
                  <td>{{ $s->sector ?: '—' }}</td>
                  <td>
                    @forelse($petrolPanels['reasons'][$s->inspection_id] ?? [] as $reason)
                      <span class="ground">{{ $reason }}</span>
                    @empty
                      {{-- Flagged by the band check but with no ground
                           recorded against it. Said plainly rather
                           than left blank, because a blank reads as
                           "none" when it means "not recorded". --}}
                      <span class="ground-none">Not recorded</span>
                    @endforelse
                  </td>
                  <td class="num">{{ round((float) $s->compliance, 1) }}%</td>
                  <td class="list-act">
                    <a class="row-view" href="{{ route('inspection.show', $s->inspection_id) }}"
                       title="Open this station's inspection">Open</a>
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @else
        <div class="empty" style="padding:34px 20px">
          <b>No station is for permanent closure</b>
          <span>Nothing in this scope failed a siting ground.</span>
        </div>
      @endif
    </div>
  @endif

  {{-- The occupied-building follow-ups: the work done, and what it
       moved. Three lists, because they answer three questions a
       reader asks separately - what follow-up visits were made, which
       buildings came up, and which did not.

       Rendered with the page rather than fetched, as the closure list
       beside them is: the figures on the card are counted from these
       same rows, so the work of building them is already done, and
       fetching them again would only risk a panel disagreeing with
       the tile that opened it. --}}
  @if($followUpPanels)
    @php
      /* The scope line, which travels with the file as its own
         subtitle: a printed list that does not say which period it
         covers is a list nobody can file. */
      $fuNote = 'Period: ' . $followUpPanels['period']
              . ($district ? ' - ' . $district . ' District' : '');
    @endphp

    {{-- Every follow-up inspection, against the one it answered. Per
         inspection and not per building: a building revisited three
         times is three pieces of work, and this is the list that says
         so. --}}
    <div id="list-followups" class="list-pane">
      @include('dashboard.partials.followup-rows', [
          'rows'       => $followUpPanels['visits'],
          'caption'    => 'follow-up ' . Str::plural('inspection', $followUpPanels['visits']->count())
                              . ' to ' . $followUpPanels['premises']->count() . ' '
                              . Str::plural('building', $followUpPanels['premises']->count()),
          'note'       => $fuNote,
          'exportName' => 'Occupied building follow-ups status',
          'emptyTitle' => 'No follow-up in this scope',
          'emptyLine'  => 'No building here has been inspected more than once within the period chosen.',
      ])
    </div>

    <div id="list-risen" class="list-pane">
      @include('dashboard.partials.followup-rows', [
          'rows'       => $followUpPanels['risen'],
          'caption'    => Str::plural('building', $followUpPanels['risen']->count())
                              . ' whose compliance rose after the follow-up',
          'note'       => $fuNote,
          'exportName' => 'Occupied buildings risen after follow-up',
          'emptyTitle' => 'No building has risen',
          'emptyLine'  => 'Nothing revisited in this scope scored better than it did before.',
      ])
    </div>

    <div id="list-stalled" class="list-pane">
      @include('dashboard.partials.followup-rows', [
          'rows'       => $followUpPanels['stalled'],
          'caption'    => Str::plural('building', $followUpPanels['stalled']->count())
                              . ' no better after the follow-up',
          'note'       => $fuNote,
          'exportName' => 'Occupied buildings not risen after follow-up',
          'emptyTitle' => 'Every building revisited came up',
          'emptyLine'  => 'None of them scored the same or worse than before.',
      ])
    </div>
  @endif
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
/* ═══════ The filter ═══════
   Its own script rather than the shared one in layouts/app.blade.php:
   that bar fills sector and cell from the district chosen above them
   and leaves both disabled until there is one, which is exactly what
   this page is not to do. Here the lists arrive whole from the server
   (see DashboardController::locationOptions()) and every change simply
   reloads the page with them. */
(function () {
  var form = document.getElementById('exec-filters');
  if (!form) return;

  var district = document.getElementById('district');
  var sector   = document.getElementById('sector');
  var cell     = document.getElementById('cell');
  var period   = document.getElementById('period');
  var fromEl   = document.getElementById('from');
  var toEl     = document.getElementById('to');

  /* Empty controls are switched off a moment before the form goes, so
     the address bar carries what is actually being filtered on rather
     than a run of empty pairs - and so a link copied from it says
     plainly what it shows. */
  function submit() {
    Array.prototype.forEach.call(form.elements, function (el) {
      if (el.name && ! el.value) el.disabled = true;
    });

    form.submit();
  }

  /* A cell sits in a sector and a sector in a district, so changing
     the wider one drops the narrower: a district carrying a sector
     from somewhere else would report an empty city. */
  if (district) {
    district.addEventListener('change', function () {
      if (sector) sector.value = '';
      if (cell) cell.value = '';
      submit();
    });
  }

  if (sector) {
    sector.addEventListener('change', function () {
      if (cell) cell.value = '';
      submit();
    });
  }

  if (cell) cell.addEventListener('change', submit);

  /* ---- Period ---- */
  var btn = document.getElementById('date-btn');
  var pop = document.getElementById('date-pop');

  if (btn && pop) {
    function close() {
      pop.classList.remove('on');
      btn.setAttribute('aria-expanded', 'false');
    }

    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      btn.setAttribute('aria-expanded', pop.classList.toggle('on'));
    });

    pop.addEventListener('click', function (e) { e.stopPropagation(); });

    /* The browser draws its own date picker outside the popover, so a
       click in it would otherwise close the popover before a date
       could be chosen. */
    pop.querySelectorAll('input[type=date]').forEach(function (el) {
      ['click', 'mousedown', 'focus'].forEach(function (ev) {
        el.addEventListener(ev, function (e) { e.stopPropagation(); });
      });
    });

    document.addEventListener('click', close);
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') close();
    });

    /* The way back to every date there is: both ends cleared and the
       period with them, so nothing is left behind to narrow on. */
    var clear = document.getElementById('date-clear');

    if (clear) {
      clear.addEventListener('click', function () {
        if (period) period.value = '';
        if (fromEl) fromEl.value = '';
        if (toEl) toEl.value = '';
        submit();
      });
    }

    /* Enter in either date field is the same as pressing Apply - the
       form must not submit itself raw, or it would go without
       period=custom and the two dates would be ignored. */
    pop.querySelectorAll('input[type=date]').forEach(function (el) {
      el.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        var apply = document.getElementById('date-apply');
        if (apply) apply.click();
      });
    });

    var apply = document.getElementById('date-apply');

    if (apply) {
      apply.addEventListener('click', function () {
        /* Either end on its own is a range; neither end is not. */
        if ((! fromEl || ! fromEl.value) && (! toEl || ! toEl.value)) {
          close();
          return;
        }

        if (period) period.value = 'custom';
        submit();
      });
    }
  }
})();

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

  /* This page's own chart type and its own palette.
     Inter at 13px, near-black for the text that labels an axis, and a
     gridline light enough to recede behind the marks now that the
     panel under them is white.

     The app's shared palette is kept as the base and then overridden
     here, rather than being edited globally: every other screen goes
     on using the lighter blues and greens it was drawn with. What
     these replace is a set that was mixed from three sources - Esri's
     categorical ramp, Bootstrap's alert colours and Material's -
     which put a 1.3:1 yellow and a 1.9:1 lime on a white panel and
     left two of the six indistinguishable from each other.

     The six below sit in one lightness band, hold their chroma, and
     every adjacent pair separates for protanopia, deuteranopia and
     tritanopia as well as for normal vision. */
  var C = Object.assign({}, window.CoK, {
    grid: '#e3e7e4',
    primary: '#1F6FA8', primaryDark: '#17567F',
    success: '#2E7D32', warning: '#C77F0A', danger: '#B0233C',
    secondary: '#C9A227', tertiary: '#8A7B5F',
    blue: '#1F6FA8', green: '#2E7D32', gold: '#C77F0A', red: '#B0233C', teal: '#00897B'
  });

  Chart.defaults.font.family = getComputedStyle(document.body)
    .getPropertyValue('--f-head').trim() || 'Arial, sans-serif';
  Chart.defaults.font.size = 13;
  Chart.defaults.color = '#141916';
  Chart.defaults.plugins.tooltip.backgroundColor = '#141916';
  Chart.defaults.plugins.tooltip.titleFont = { family: Chart.defaults.font.family, weight: '700' };
  Chart.defaults.plugins.legend.labels.padding = 10;

  /* The categorical ramp: identity, in a fixed order, never cycled
     into a seventh hue. Anchored on the City's green and stepping
     round the wheel from it. */
  var CATS = ['#2E7D32', '#1F6FA8', '#C2541C', '#7A4E9E', '#B0233C', '#00897B'];

  /* A compliance band is a state, not an identity, so it keeps its own
     four tones rather than taking four slots out of CATS above - the
     same green meaning both "Gasabo" and "85% and above" on one screen
     is how a colour stops carrying anything.

     Ordered the way the scale is: two steps of green separated by
     lightness, then amber, then the crimson. The band's own green and
     amber are a pair that deuteranopia brings close, which is why no
     band is ever drawn on this page without its name and its figure
     printed beside it - see the key rows and the pills. */
  var BANDS = { good: '#226B27', fair: '#4CA254', weak: '#C77F0A', poor: '#B0233C' };

  var bandColour = function (v) {
    return v >= 85 ? BANDS.good : v >= 70 ? BANDS.fair : v >= 50 ? BANDS.weak : BANDS.poor;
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
      backgroundColor: '#9aa29d', maxBarThickness: 44, order: 2, yAxisID: 'y'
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

  /* Built from the route rather than written out: the page lives at
     /inspections/{id} and nowhere else, and a path typed into a
     string here is a 404 nobody sees until they click a dot. */
  var inspectionUrl = @json(url('/inspections'));
  var cityGeoUrl = @json(asset('geo/kigali.json'));
  var mapEl     = document.getElementById('cok-map');

  /* The four bands, stated once: the map's own colours, the legend
     panel's own rows, and the mix chart's own slices all read from
     here, so none of the three can drift from the other two. */
  /* Narrowed to petrol the scale is not a score scale at all. What a
     petrol visit decides is an enforcement outcome, and one of those
     outcomes - permanent closure, for a station sited where none may
     operate - is not reachable from a percentage however low. So the
     band set is swapped rather than relabelled, and the one band that
     is not a score range is marked as such: see ComplianceBand, which
     both this and the server-side tally read.

     Ordered by descending min, because bandIndex() below returns the
     first band whose floor the score clears. The siting band carries
     no min and is matched on the row instead. */
  var PETROL_BANDS = @json((bool) $petrolPanels);

  var BANDS = PETROL_BANDS ? [
    { key: 'permanent', label: @json(\App\Support\ComplianceBand::BANDS['permanent']['label']),
      short: @json(\App\Support\ComplianceBand::BANDS['permanent']['short']),
      min: null, siting: true,
      color: @json(\App\Support\ComplianceBand::BANDS['permanent']['colour']) },
    { key: 'compliant', label: @json(\App\Support\ComplianceBand::BANDS['compliant']['label']),
      short: @json(\App\Support\ComplianceBand::BANDS['compliant']['short']),
      min: {{ \App\Support\ComplianceBand::BANDS['compliant']['min'] }},
      color: @json(\App\Support\ComplianceBand::BANDS['compliant']['colour']) },
    { key: 'improve', label: @json(\App\Support\ComplianceBand::BANDS['improve']['label']),
      short: @json(\App\Support\ComplianceBand::BANDS['improve']['short']),
      min: {{ \App\Support\ComplianceBand::BANDS['improve']['min'] }},
      color: @json(\App\Support\ComplianceBand::BANDS['improve']['colour']) },
    { key: 'temporary', label: @json(\App\Support\ComplianceBand::BANDS['temporary']['label']),
      short: @json(\App\Support\ComplianceBand::BANDS['temporary']['short']),
      min: -1,
      color: @json(\App\Support\ComplianceBand::BANDS['temporary']['colour']) }
  ] : [
    /* Two names each: the full one the tooltip and the map's own
       legend panel use, and a short one for the pie's legend, which
       stands in a column narrow enough that "85% and above   33%"
       would take the width the pie itself needs. */
    { key: 'good', label: '85% and above', short: '85%+',   min: 85, color: BANDS.good },
    { key: 'fair', label: '70 to 84%',     short: '70-84%', min: 70, color: BANDS.fair },
    { key: 'weak', label: '50 to 69%',     short: '50-69%', min: 50, color: BANDS.weak },
    { key: 'poor', label: 'Below 50%',     short: '<50%',   min: -1, color: BANDS.poor }
  ];

  /* The deliberation counts for the whole scope, straight from the
     server's own tally - the same one the tile above the map and the
     closure list are built from. Declared here, beside the band set
     it is ordered by, because both the pie's initial data and the
     recount below read it. */
  /* A siting violation is a property of the visit, not of its score,
     so the row has to be asked and not just the percentage. Callers
     that hold only a number still work - they simply cannot land in
     the siting band, which is correct: a bare score never could. */
  function bandIndex(pct, row) {
    if (PETROL_BANDS && row && (row.has_siting_violation === true
        || row.has_siting_violation === 1 || row.has_siting_violation === '1')) {
      return 0;
    }

    for (var i = 0; i < BANDS.length; i++) {
      if (BANDS[i].min !== null && pct >= BANDS[i].min) return i;
    }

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

  /* One link per slice, built server-side so each carries the rest of
     the scope with it - and so the slice the page already stands on
     carries the link that drops it again. */
  var bandUrls = @json($bandUrls);

  /* Which slice, if any, the page is already standing on - the chart
     says so in its own tooltip rather than leaving a reader to guess
     what a second click would do. */
  var bandKeys = @json(array_keys(\App\Services\InspectionStats::BANDS));
  var bandNow  = @json($filters['band'] ?? null);

  function isBand(ix) { return bandKeys[ix] === bandNow; }

  /* Petrol replaces this chart with a proportional bar in the
     markup, so there is no canvas to find and this never runs
     there - which is why nothing below is petrol-aware. The
     band set above still is: the map reads it. */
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
            callbacks: {
              label: function (ctx) { return ' ' + ctx.parsed + ' premises'; },
              footer: function (items) {
                return bandUrls[items[0].dataIndex] && isBand(items[0].dataIndex)
                  ? 'Click to show every band again'
                  : 'Click to narrow the page to this band';
              }
            }
          }
        },

        /* A slice narrows the whole page to its own band, the way a
           bar on the charts beside it does - tiles, map, charts and
           the lists the tiles open, all on the one scope. Clicking
           the band the page already stands on widens it again, and
           the chip in the filter line says which one is in force. */
        onClick: function (evt, items) {
          if (! items.length) return;

          var url = bandUrls[items[0].index];
          if (url) window.location = url;
        }
      }
    });

    mixEl.style.cursor = 'pointer';
    window.__charts.cMix = mixChart;
  }

  /* Counts whatever rows it is handed - every mapped premises at first
     load, and only the drawn ones once a panel has narrowed the map. */
  function recountMix(rows) {
    /* Narrowed to petrol this is not a summary of what is plotted, it
       is a summary of what was decided - and a station with no
       coordinates was still decided. Counting the markers instead
       would drop those, leaving a bar and a legend that disagreed
       with the tile beside them and the list below. Both are rendered
       from the server's own tally and left alone here, so hiding a
       colour on the map cannot rewrite the record of what was found. */
    if (PETROL_BANDS) return;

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
      var ix      = bandIndex(pct, p);
      var hasFine = fined.indexOf(p.entity_id) !== -1;
      var code    = p.type_code || '';

      /* The band the premises falls in, which is the one thing a
         reader wants off the map at a glance. Small, but with a thin
         white ring: at this size on a grey basemap the ring is what
         separates one dot from the next and keeps the colour
         readable where premises crowd together. */
      var marker = L.circleMarker([lat, lng], {
        radius: 5, weight: 1.5, color: '#fff', opacity: .9,
        fillColor: BANDS[ix].color, fillOpacity: 1
      })
      .bindPopup(
        '<b>' + p.name + '</b>' +
        (typeNames[code] ? '<br>' + typeNames[code] : '') + '<br>' +
        (p.sector ? p.sector + ', ' : '') + (p.district || '') + '<br>' +
        'Compliance: <strong>' + pct.toFixed(1) + '%</strong><br>' +
        'Inspected ' + p.inspection_date +
        (hasFine ? '<br><strong style="color:#B8860B">Fine outstanding</strong>' : '') +
        '' +
        '<br><a href="' + inspectionUrl + '/' + p.inspection_id + '">Open report</a>'
      );

      /* The row itself travels with the marker: the search panel and
         the mix's own list both read from these, and neither should
         have to go looking for the premises a dot stands for. The
         haystack is built once here rather than on every keystroke. */
      recs.push({
        marker: marker, type: code, bandIx: ix, at: [lat, lng], row: p,
        hay: ((p.name || '') + ' ' + (p.upi || '') + ' ' + (p.owner || '')).toLowerCase()
      });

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
        return { bandIx: bandIndex(parseFloat(p.compliance) || 0, p) };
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

    /* ---------- Finding one premises ----------
       Name, owner or UPI, matched against the rows the map already
       holds. A hit pans to the dot and opens it, which is the
       answer to the question a search on a map is actually asking:
       not "does this exist" but "where is it". */
    var findPanel = document.getElementById('map-find');
    var findInput = document.getElementById('map-find-q');
    var findHits  = document.getElementById('map-find-hits');
    var findBtn   = document.getElementById('map-find-toggle');

    if (findPanel && findInput && findHits) {
      var LIMIT = 12;

      function show(rec) {
        /* A dot a panel has filtered off the map cannot be panned to,
           so the panel gives way: the premises asked for is put back
           before the map is moved to it. */
        if (! drawn.hasLayer(rec.marker)) drawn.addLayer(rec.marker);

        map.setView(rec.at, Math.max(map.getZoom(), 16));
        rec.marker.openPopup();
      }

      function search() {
        var q = findInput.value.trim().toLowerCase();

        findHits.innerHTML = '';

        if (q.length < 2) {
          if (q.length) findHits.innerHTML = '<p class="mf-note">Two letters or more</p>';
          return;
        }

        var hits = recs.filter(function (r) { return r.hay.indexOf(q) !== -1; });

        if (! hits.length) {
          findHits.innerHTML = '<p class="mf-note">Nothing here by that name</p>';
          return;
        }

        hits.slice(0, LIMIT).forEach(function (r) {
          var b = document.createElement('button');
          b.type = 'button';
          b.className = 'mf-hit';

          var where = [r.row.sector, r.row.district].filter(Boolean).join(', ');

          b.innerHTML = '<b></b><span></span>';
          b.querySelector('b').textContent = r.row.name || 'Not named';
          b.querySelector('span').textContent =
            (r.row.upi ? r.row.upi + ' · ' : '') + (r.row.owner || where || '');

          b.addEventListener('click', function () { show(r); });
          findHits.appendChild(b);
        });

        if (hits.length > LIMIT) {
          var more = document.createElement('p');
          more.className = 'mf-note';
          more.textContent = (hits.length - LIMIT) + ' more - keep typing';
          findHits.appendChild(more);
        }
      }

      findInput.addEventListener('input', search);

      /* Enter takes the first hit, which is what a reader who typed a
         whole UPI expects and saves them a second gesture. */
      findInput.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        var first = findHits.querySelector('.mf-hit');
        if (first) first.click();
      });

      if (findBtn) {
        findBtn.addEventListener('click', function () {
          var open = findPanel.hidden;
          findPanel.hidden = !open;
          findBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
          findBtn.classList.toggle('on', open);
          if (open) findInput.focus();
        });
      }

      asControl(findPanel);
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
          color: C.primaryDark, fillColor: C.primaryDark, fillOpacity: .12
        }).addTo(map);

        hereMark = L.circleMarker(e.latlng, {
          radius: 6, weight: 2, color: '#fff',
          fillColor: C.primaryDark, fillOpacity: 1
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
          fillColor: '#8d948f', fillOpacity: .55
        }).addTo(map);

        /* And the city lifted a little out of the grey it sits in,
           with its district borders drawn on it - this page is read
           district by district, so the lines are worth having. */
        L.geoJSON(geo, {
          pane: 'cokCity', interactive: false,
          style: { color: '#2E7D32', weight: 1.2, opacity: .95,
                   fillColor: '#ffffff', fillOpacity: .16 }
        }).addTo(map);
      })
      .catch(function () { /* no highlight, and the map is unharmed */ });
  } else {
    /* No map drawn, but the mix chart still has rows to count. */
    recountMix(mapped.map(function (p) {
      return { bandIx: bandIndex(parseFloat(p.compliance) || 0, p) };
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
  wire(document);
  window.__wireRowClicks = wire;

  function wire(root) {
  root.querySelectorAll('tr.rowclick').forEach(function (tr) {
    tr.addEventListener('click', function (e) {
      if (e.target.closest('a')) return;

      /* A row whose destination is a report opens it beside the
         dashboard rather than over it - the reader is working down a
         list and will want the list still there afterwards. */
      if (tr.dataset.blank) window.open(tr.dataset.href, '_blank', 'noopener');
      else window.location = tr.dataset.href;
    });
  });
  }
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

  /* What each format arrives as, for naming the saved file. The
     server says the same thing in its own Content-Disposition - see
     TableExport::FORMATS - and a browser will not read that back off
     a blob, so it is stated here too. Excel opens the CSV directly;
     the byte-order mark the server writes is what makes it do so
     rather than reading UTF-8 as the local codepage and mangling
     every Rwandan name with an accent in it. */
  var EXT = { excel: 'csv', pdf: 'pdf', word: 'docx' };

  /* A panel that already holds its rows is wired now; one that is
     still an empty shell is wired by the frame, once its rows have
     arrived. */
  Array.prototype.forEach.call(panes, function (pane) {
    if (!pane.dataset.src) wire(pane);
  });

  window.__wireListPane = wire;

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
    var menuEl   = pane.querySelector('.lf-exp-menu');
    var sayEl    = pane.querySelector('.lf-exp-say');
    var dataEl   = pane.querySelector('.lf-data');

    /* The scope line beside the count, which travels with the file as
       its own subtitle: a printed list that does not say which
       district and which period it covers is a list nobody can file. */
    var noteEl   = pane.querySelector('.list-note');

    /* One request at a time: a PDF of two thousand rows takes a
       moment, and three clicks would build it three times. */
    var busy  = false;
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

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

      /* Split rather than compared: a fine that has been part paid
         is money received and money still owed at once, so its row
         answers to both. Delimited tokens, because a plain substring
         test would match "Compliant" inside "Not compliant". */
      if (f.status && (row.dataset.status || '').split('|').indexOf(f.status) === -1) return false;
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
       What is on screen, in the order it is on screen, as a
       spreadsheet, a PDF or a Word document - whichever is chosen
       from the button.

       The values come from the pane's own data block rather than from
       the cells, so the file carries the whole record - case
       reference, telephone, scores, coordinates, every decision - and
       not merely the dozen columns the screen had room for. The rows
       are posted up and the file comes back built, because a PDF and
       a .docx are not things a browser can write; see
       DashboardController::exportPane(). */
    var full = null;

    if (dataEl) {
      try { full = JSON.parse(dataEl.textContent); } catch (e) { full = null; }
    }

    /* Said in the menu the reader is looking at rather than in a
       dialog they have to dismiss, and cleared when they next open
       it, so a stale complaint never greets the next attempt. */
    function say(words) {
      if (!sayEl) return;
      sayEl.textContent = words || '';
      sayEl.hidden = !words;
    }

    function visibleRows() {
      var out = [];

      rows.forEach(function (r) {
        if (r.hidden) return;

        var values = full.rows[r.dataset.id];
        if (values) out.push(values);
      });

      return out;
    }

    function send(format, btn) {
      if (busy) return;

      if (!full) {
        say('This list carries no export data.');
        return;
      }

      var payload = visibleRows();

      if (!payload.length) { say('Nothing to export - every row is filtered out.'); return; }
      if (payload.length > 5000) {
        say('Too many rows for one file. Narrow the list, then export.');
        return;
      }

      busy = true;
      say('');
      exportEl.classList.add('busy');
      btn.classList.add('on');

      /* Sent as JSON, not as a form.

         A cell is not a string - it is a line, or a stack of lines,
         each with its own colour, which is how "put right" and "still
         to comply" keep their green and red all the way into the PDF.
         FormData has no idea of that: append() calls String() on
         whatever it is given, so every one of those cells arrived at
         the server as the literal text "[object Object]" and that is
         what was printed. JSON carries the shape; Laravel reads a
         JSON body into the request exactly as it reads a form. */
      fetch('{{ url('dashboard/export') }}/' + format, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-TOKEN': token
        },
        body: JSON.stringify({
          title: exportEl.dataset.title || 'List',
          note:  (noteEl && noteEl.textContent.trim()) || '',
          cols:  full.cols,
          rows:  payload
        })
      })
        .then(function (r) { return r.ok ? r.blob() : Promise.reject(r.status); })
        .then(function (blob) {
          var url = URL.createObjectURL(blob);
          var a   = document.createElement('a');

          /* The server names the file in its own header; this is the
             fallback for a browser that will not read one back off a
             blob, which is all of them. */
          a.href = url;
          a.download = (exportEl.dataset.title || 'list')
                       .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')
                     + '-' + new Date().toISOString().slice(0, 10)
                     + '.' + (EXT[format] || 'csv');

          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);

          /* Freed on the next tick rather than immediately: some
             browsers have not finished reading the blob when click()
             returns. */
          setTimeout(function () { URL.revokeObjectURL(url); }, 1000);

          closeMenu();
        })
        .catch(function () {
          say('That file could not be built. Try again, or choose another format.');
        })
        .then(function () {
          busy = false;
          exportEl.classList.remove('busy');
          btn.classList.remove('on');
        });
    }

    function openMenu(open) {
      if (!menuEl) return;

      menuEl.hidden = !open;
      exportEl.setAttribute('aria-expanded', open ? 'true' : 'false');

      if (!open) return;

      say('');

      /* Placed from the button, since the menu is fixed rather than
         absolute - see the style note. Flipped above the button where
         there is no room below it, so the formats are never off the
         bottom of the window. */
      var at   = exportEl.getBoundingClientRect();
      var tall = menuEl.offsetHeight || 112;
      var room = window.innerHeight - at.bottom;

      menuEl.style.left = Math.max(6, Math.min(
        at.right - menuEl.offsetWidth, window.innerWidth - menuEl.offsetWidth - 6
      )) + 'px';

      menuEl.style.top = (room > tall + 8 ? at.bottom + 3 : at.top - tall - 3) + 'px';
    }

    function closeMenu() { openMenu(false); }

    if (exportEl && menuEl) {
      exportEl.addEventListener('click', function (e) {
        e.stopPropagation();
        openMenu(menuEl.hidden);
      });

      /* A fixed menu does not travel with what it was placed against,
         so it is put away rather than left pointing at nothing. */
      window.addEventListener('resize', closeMenu);
      window.addEventListener('scroll', closeMenu, true);

      menuEl.querySelectorAll('[data-format]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
          e.stopPropagation();
          send(btn.dataset.format, btn);
        });
      });

      /* A menu left standing over the table after the reader has gone
         back to reading it is a menu in the way. */
      document.addEventListener('click', function (e) {
        if (!menuEl.hidden && !pane.querySelector('.lf-exp').contains(e.target)) closeMenu();
      });

      document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || menuEl.hidden) return;

        /* Escape closes the menu and nothing else. The full-view frame
           listens for the same key on the same node, and a reader
           putting a menu away did not ask for the panel behind it to
           be shut as well. This listener is registered first, so
           stopping the rest of them here is what keeps the frame
           open. */
        e.stopImmediatePropagation();
        closeMenu();
      });
    }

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

    /* A panel can itself carry a button into another one - the
       follow-up card's key rows open the buildings behind each
       outcome - and the frame holds one thing at a time. Whatever is
       in it goes home first, or it would be left in the frame with
       nothing to put it back. */
    if (openEl && openEl !== el) dismiss();

    /* One panel serving several figures: the Summary's numbers each
       name their own rows, and the shell they share is re-pointed
       before it is opened. Re-pointed means re-fetched, so the
       "fetched once" mark comes off with it - otherwise the second
       figure a reader clicked would show the first one's list. The
       numbers sit inside another panel, so this has to run even when
       the shell is already the open one. */
    if (btn.dataset.src && btn.dataset.src !== el.dataset.src) {
      el.dataset.src    = btn.dataset.src;
      el.dataset.loaded = '';
      el.innerHTML      = '';
    }

    title.textContent = btn.dataset.title || '';

    if (openEl === el) { load(el, btn.dataset.preset || ''); return; }

    openEl     = el;
    openKey    = key;
    homeParent = el.parentElement;
    homeNext   = el.nextSibling;

    body.appendChild(el);
    modal.classList.add('on');

    /* A panel that still has to be fetched says so while it is, then
       settles into the same state a page-rendered one opens in. */
    load(el, btn.dataset.preset || '');
    document.documentElement.style.overflow = 'hidden';
    resizeOpenChart();
  }

  /* ---- Fetching a panel ----
     Once per panel per page: the rows are whole lists and the scope
     they were asked for cannot change without the page itself
     reloading, so there is nothing to re-fetch. A failure says so in
     the panel rather than leaving an empty frame. */
  function load(el, preset) {
    function settle() {
      if (typeof el.__preset === 'function') el.__preset(preset);
      resizeOpenChart();
    }

    if (!el.dataset.src || el.dataset.loaded) { settle(); return; }

    el.dataset.loaded = '1';
    el.innerHTML = '<div class="list-loading">Loading…</div>';

    fetch(el.dataset.src, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.ok ? r.text() : Promise.reject(r.status); })
      .then(function (html) {
        el.innerHTML = html;

        /* The rows are new to the page, so everything that reads rows
           has to be told about them: the panel's own filters, and the
           click that opens a row. */
        if (window.__wireListPane) window.__wireListPane(el);
        if (window.__wireRowClicks) window.__wireRowClicks(el);

        /* A fetched panel may itself hold figures that open further
           panels - the Summary's do - and those buttons were not on
           the page when the click handlers were bound. */
        wireExpanders(el);
        if (window.__wireSummary) window.__wireSummary(el);

        settle();
      })
      .catch(function () {
        el.dataset.loaded = '';
        el.innerHTML = '<div class="empty" style="padding:34px 20px">'
                     + '<b>That list could not be loaded</b>'
                     + '<span>Close this and try again.</span></div>';
      });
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

  /* Bound once per button, wherever it came from: the page's own, and
     any that arrive later inside a fetched panel. The mark is what
     keeps a panel re-fetched three times from binding its figures
     three times over. */
  function wireExpanders(root) {
    (root || document).querySelectorAll('.chart-expand').forEach(function (btn) {
      if (btn.dataset.wired) return;
      btn.dataset.wired = '1';

      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        open(btn);
      });
    });
  }

  wireExpanders(document);
  window.__wireExpanders = wireExpanders;

  /* Replacing a panel's contents in place - the Summary does it on
     every filter change - and rewiring whatever arrived. The panel
     stays where it is, which matters: it is sitting inside the modal
     frame at the time, and re-fetching it through load() would have
     to put it back first. */
  window.__refetchPane = function (pane, url) {
    pane.dataset.src    = url;
    pane.dataset.loaded = '1';
    pane.classList.add('is-busy');

    fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.ok ? r.text() : Promise.reject(r.status); })
      .then(function (html) {
        pane.innerHTML = html;
        pane.classList.remove('is-busy');
        wireExpanders(pane);
        if (window.__wireListPane)  window.__wireListPane(pane);
        if (window.__wireRowClicks) window.__wireRowClicks(pane);
        if (window.__wireSummary)   window.__wireSummary(pane);
      })
      .catch(function () {
        pane.classList.remove('is-busy');
        pane.innerHTML = '<div class="empty" style="padding:34px 20px">'
                       + '<b>That could not be loaded</b>'
                       + '<span>Close this and try again.</span></div>';
      });
  };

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

/* ═══════ The Summary's own controls ═══════
   The panel carries filters, a row of activity cards and an export,
   and all three work the same way: they settle on a scope and ask the
   server for the panel again under it.

   They have to. Narrowing five tables of eleven columns cannot be done
   in the browser from the figures already drawn - a count is not a set,
   and there is nothing on the page to re-count. Every other list on
   this page filters in place because it holds its own rows; this one
   holds totals, so it goes back for them.

   Run against whatever has just arrived, because the panel replaces
   its own contents and the controls inside it are new each time. */
(function () {
  window.__wireSummary = function (root) {
    var panel = root.querySelector ? root.querySelector('.sum-panel') : null;
    if (!panel) return;

    var pane = root.closest ? (root.closest('.list-pane') || root) : root;
    var form = panel.querySelector('.sum-filters');
    if (!form) return;

    /* The scope the panel was read under, as the filters state it.
       Empty values are dropped rather than sent blank: a stale
       "sector=" in the query string is a sector nobody chose. */
    function scopeFrom(overrides) {
      var q = new URLSearchParams();

      Array.prototype.forEach.call(form.elements, function (el) {
        if (!el.name || el.type === 'submit' || el.type === 'button') return;
        if (el.value !== '' && el.value != null) q.set(el.name, el.value);
      });

      Object.keys(overrides || {}).forEach(function (k) {
        if (overrides[k] === null || overrides[k] === '') q.delete(k);
        else q.set(k, overrides[k]);
      });

      /* Two dates and nothing between them is not a range - the
         period marker only means anything alongside one. */
      if (!q.get('from') && !q.get('to')) q.delete('period');

      return q;
    }

    function reload(overrides) {
      var q = scopeFrom(overrides);
      window.__refetchPane(pane, form.dataset.src + (q.toString() ? '?' + q : ''));
    }

    form.addEventListener('change', function (e) {
      if (e.target.classList.contains('sf-c')) reload();
    });

    form.addEventListener('submit', function (e) { e.preventDefault(); });

    var clear = panel.querySelector('.sf-clear');
    if (clear) {
      clear.addEventListener('click', function () {
        window.__refetchPane(pane, form.dataset.src);
      });
    }

    /* A card narrows the Summary to its activity, and the card
       already chosen clears it again - so a reader is never stuck in
       one activity with no way back but the Clear button. A card
       reading zero narrows to nothing and is left inert. */
    panel.querySelectorAll('.sum-card').forEach(function (card) {
      if (card.classList.contains('nil')) return;

      card.addEventListener('click', function () {
        reload({ type: card.classList.contains('on') ? '' : card.dataset.type });
      });
    });

    wireExport(panel, pane);
  };

  /* ---- The Summary as a file ----
     Every table at once, each under its own heading, read off the
     screen rather than queried again - so the file and the panel can
     never disagree about what was being looked at. The server takes
     these as sections; see DashboardController::exportPane(). */
  function wireExport(panel, pane) {
    var wrap = panel.querySelector('.lf-exp');
    if (!wrap) return;

    var btn  = wrap.querySelector('.lf-export');
    var menu = wrap.querySelector('.lf-exp-menu');
    var say  = wrap.querySelector('.lf-exp-say');
    var busy = false;

    var EXT = { excel: 'csv', pdf: 'pdf', word: 'docx' };
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    function openMenu(open) {
      menu.hidden = !open;
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');

      if (!open) return;

      say.hidden = true;

      /* Placed from the button, because the menu is fixed rather than
         absolute: the filter row scrolls sideways and so clips its own
         children, which would cut a menu hanging below it off at the
         row's height. Flipped above the button where there is no room
         under it. */
      var at   = btn.getBoundingClientRect();
      var tall = menu.offsetHeight || 112;
      var room = window.innerHeight - at.bottom;

      menu.style.left = Math.max(6, Math.min(
        at.right - menu.offsetWidth, window.innerWidth - menu.offsetWidth - 6
      )) + 'px';

      menu.style.top = (room > tall + 8 ? at.bottom + 3 : at.top - tall - 3) + 'px';
    }

    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      openMenu(menu.hidden);
    });

    document.addEventListener('click', function (e) {
      if (!wrap.contains(e.target)) openMenu(false);
    });

    /* A fixed menu does not travel with what it was placed against,
       so it is put away rather than left pointing at nothing. */
    if (pane) pane.addEventListener('scroll', function () { openMenu(false); }, true);
    window.addEventListener('resize', function () { openMenu(false); });

    /* Each table on the panel as one section: its heading, its column
       titles, and a row per place with the figures as plain numbers.
       The tone travels with the cell so the file carries the same
       green and red the screen does. */
    function sections() {
      return Array.prototype.map.call(panel.querySelectorAll('.sum-block'), function (block) {
        var table = block.querySelector('table');
        if (!table) return null;

        var heading = (block.querySelector('.sum-h') || {}).childNodes;
        var name    = heading && heading.length ? heading[0].textContent.trim() : '';

        var cols = Array.prototype.map.call(
            table.querySelectorAll('thead th'),
            function (th) { return th.textContent.trim(); });

        var rows = Array.prototype.map.call(table.querySelectorAll('tbody tr'), function (tr) {
          return Array.prototype.map.call(tr.children, function (cell) {
            var text = cell.textContent.trim();
            var tone = cell.classList.contains('sum-good') ? 'good'
                     : cell.classList.contains('sum-bad')  ? 'bad'
                     : cell.classList.contains('sum-warn') ? 'warn'
                     : null;

            return tone ? { t: text, c: tone } : text;
          });
        });

        return { heading: name, cols: cols, rows: rows };
      }).filter(Boolean);
    }

    menu.querySelectorAll('button[data-format]').forEach(function (choice) {
      choice.addEventListener('click', function () {
        if (busy) return;

        var blocks = sections();

        if (!blocks.length) {
          say.hidden = false;
          say.textContent = 'There is nothing in this summary to export.';
          return;
        }

        busy = true;
        say.hidden = true;
        choice.classList.add('on');

        var format = choice.dataset.format;
        var body   = new FormData();

        body.append('_token', token);
        body.append('title', btn.dataset.title || 'Inspection Summary');
        body.append('note', panel.dataset.scope || '');

        blocks.forEach(function (s, i) {
          body.append('sections[' + i + '][heading]', s.heading);

          s.cols.forEach(function (c, j) {
            body.append('sections[' + i + '][cols][' + j + ']', c);
          });

          s.rows.forEach(function (row, r) {
            row.forEach(function (cell, c) {
              var key = 'sections[' + i + '][rows][' + r + '][' + c + ']';
              if (typeof cell === 'string') body.append(key, cell);
              else {
                body.append(key + '[t]', cell.t);
                body.append(key + '[c]', cell.c);
              }
            });
          });
        });

        fetch('{{ route('dashboard.export', ['format' => 'FORMAT']) }}'.replace('FORMAT', format),
              { method: 'POST', body: body })
          .then(function (r) { return r.ok ? r.blob() : Promise.reject(r.status); })
          .then(function (blob) {
            var url = URL.createObjectURL(blob);
            var a   = document.createElement('a');

            a.href = url;
            a.download = (btn.dataset.title || 'summary').toLowerCase().replace(/[^a-z0-9]+/g, '-')
                       + '-' + new Date().toISOString().slice(0, 10) + '.' + (EXT[format] || 'csv');

            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);

            openMenu(false);
          })
          .catch(function () {
            say.hidden = false;
            say.textContent = 'That file could not be built. Try a narrower scope.';
          })
          .finally(function () {
            busy = false;
            choice.classList.remove('on');
          });
      });
    });
  }
})();
</script>
@endsection

@push('styles')
{{-- Inter, because this page is almost entirely numbers. It was drawn
     for screen interfaces, its figures are the same width as each other
     (tabular by design, which is why columns of them line up below),
     and it carries every machine the unit uses - Avenir Next, the face
     this layout was modelled on, is installed on none of them. --}}
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  /* ═══════ The page's own skin ═══════
     The ArcGIS light theme this layout was modelled on, retuned so
     that it is read rather than admired:

       panels are white - properly white, not the reference's grey-green
       #f3f6f3, which on a bright screen made every panel look slightly
       switched off and left the figures on it looking grey too

       the ground behind them is a light neutral grey, one clear step
       down from the panels, so a panel's edge is read as an edge
       without needing a shadow

       the text is near-black and the figures themselves are solid
       black - see --esri-figure, which every number on this page wears

       the green is the City's own, taken down to a weight that white
       type can actually sit on: the reference's #7bb974 carried white
       at 2.2:1, which is below any legibility floor there is

     All of it scoped to this page by living in its own pushed block -
     no other screen moves with it. */
  body{
    --esri-page:#e8ebe9; --esri-el:#ffffff; --esri-line:#ccd3cf;
    --esri-text:#141916; --esri-green:#2E7D32; --esri-greenDark:#1B5E20;

    /* The figures. Solid black, and only ever on a number - a label in
       black too would leave nothing for the number to stand out
       against. */
    --esri-figure:#000000;

    /* A tint of the green, for a hovered or chosen control. Three
       steps of the one hue rather than the yellow-green tints that
       belonged to the lighter green above. */
    --esri-tint:#e7f1e8; --esri-tintOn:#d6e8d8; --esri-tintDeep:#dceadd;

    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;

    --ink:var(--esri-text); --body-text:#3a423e; --tertiary:#5b645f;
    --canvas:#eef0ee; --white:var(--esri-el); --border:var(--esri-line);

    /* --scope-h is the filter's own height: one 28px line, its 4px
       padding top and bottom, and its 1px border. The grid below
       subtracts it from the viewport, so the two are changed
       together or not at all. */
    --topbar-h:48px; --scope-h:32px;

    font-size:14px; background:var(--esri-page);

    /* Inter's own text figures are proportional; a dashboard needs the
       tabular set, or a column of numbers steps left and right by a
       pixel a row and stops reading as a column. Set once here rather
       than remembered at each of the dozen places a figure is drawn. */
    font-variant-numeric:tabular-nums;
    -webkit-font-smoothing:antialiased;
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

  /* ═══════ The filter ═══════
     One outlined line: activity, a hairline, then where and when.
     --scope-h is what the grid below subtracts from the viewport (see
     .ops-grid), so the two must be kept in step - the panel is one
     28px line plus its own padding and border, and the 7px below it
     is the margin the grid's own calc already allows for.

     --primary is retuned to the page's own green here so the date
     popover and its Apply button - styled globally in
     layouts/app.blade.php, where --primary is the app's blue - read
     as part of this page rather than as a borrowed component. */
  .ops-filters{--primary:var(--esri-greenDark);
               background:var(--esri-el);border:1px solid var(--esri-line);
               margin:0 0 6px;padding:2px 7px}
  .of-bar{display:flex;align-items:center;gap:6px;min-height:26px;flex-wrap:nowrap}
  .of-fixed{font-family:var(--f-head);font-size:11.5px;font-weight:700;color:var(--esri-text);
            white-space:nowrap;flex-shrink:0;padding:0 2px}

  /* Activity, as one segmented control rather than seven loose
     buttons: shared borders, so the group reads as a single choice
     with one answer lit. It is the one part allowed to scroll when
     the line runs out of room - the controls to its right are each a
     single word wide and have nowhere to go. */
  .of-seg{display:flex;align-items:center;min-width:0;overflow-x:auto;overflow-y:hidden;
          scrollbar-width:none}
  .of-seg::-webkit-scrollbar{display:none}
  .of-seg a{position:relative;flex-shrink:0;white-space:nowrap;text-decoration:none;
            font-family:var(--f-head);font-size:11.5px;font-weight:600;
            color:var(--esri-text);background:var(--esri-page);
            border:1px solid var(--esri-line);margin-left:-1px;padding:3px 9px;
            line-height:1.15;transition:background .15s,color .15s,border-color .15s}
  .of-seg a:first-child{margin-left:0}
  .of-seg a:hover{background:var(--esri-tint);color:var(--esri-greenDark);
                  border-color:var(--esri-green);z-index:1}
  .of-seg a.on{background:var(--esri-green);border-color:var(--esri-green);
               color:#fff;z-index:2}

  /* A hairline between what is being looked at and where it is being
     looked for - the two halves of the line answer different
     questions. */
  .of-div{width:1px;height:16px;background:var(--esri-line);flex-shrink:0}

  /* The chapters of a grouped activity, on a second line under the
     first and only while that group is the one in use. Lighter than
     the row above it - it narrows a choice already made rather than
     making one - and it scrolls for the same reason the row above
     does: a group of this many will not fit on a narrow screen. */
  .of-sub{display:flex;align-items:center;gap:0;min-width:0;
          margin:3px 0 1px;padding-top:3px;border-top:1px solid var(--esri-line);
          overflow-x:auto;overflow-y:hidden;scrollbar-width:none}
  .of-sub::-webkit-scrollbar{display:none}
  .of-sub-lbl{font-family:var(--f-head);font-size:10px;font-weight:700;
              letter-spacing:.6px;text-transform:uppercase;color:var(--esri-sub,#5b645f);
              white-space:nowrap;flex-shrink:0;padding-right:8px}
  .of-sub a{position:relative;flex-shrink:0;white-space:nowrap;text-decoration:none;
            font-family:var(--f-head);font-size:11px;font-weight:600;
            color:var(--esri-text);background:transparent;
            border:1px solid transparent;padding:2px 8px;line-height:1.15;
            transition:background .15s,color .15s,border-color .15s}
  .of-sub a:hover{background:var(--esri-tint);color:var(--esri-greenDark);
                  border-color:var(--esri-green)}
  .of-sub a.on{background:var(--esri-green);border-color:var(--esri-green);color:#fff}

  .of-sel{font-family:var(--f-head);font-size:11.5px;font-weight:600;color:var(--esri-text);
          background:var(--esri-page);border:1px solid var(--esri-line);
          height:22px;padding:0 3px;max-width:128px;flex-shrink:0;cursor:pointer}
  .of-sel:hover{border-color:var(--esri-green)}
  .of-sel:focus{outline:none;border-color:var(--esri-green)}
  .of-sel.on{background:var(--esri-green);border-color:var(--esri-green);color:#fff}

  /* The popover keeps the app's own styling; only the button that
     opens it is brought down to this line's height. */
  .of-date{flex-shrink:0}
  .of-datebtn{height:22px;min-width:0;width:auto;padding:0 7px;gap:6px;
              font-family:var(--f-head);font-size:11.5px;font-weight:600;
              background:var(--esri-page);border-color:var(--esri-line);color:var(--esri-text)}
  .of-datebtn:hover{border-color:var(--esri-green)}
  .of-datebtn.on{background:var(--esri-green);border-color:var(--esri-green);color:#fff}
  .of-datebtn.on i{color:#fff}

  /* The popover holds one thing now - two dates - so it needs none
     of the height the preset list wanted. */
  .ops-filters .date-pop{width:208px;max-height:none;overflow:visible}
  .dp-clear{display:block;width:100%;margin-top:6px;padding:5px 0;border:0;background:none;
            font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.7px;
            text-transform:uppercase;color:var(--tertiary);cursor:pointer}
  .dp-clear:hover{color:var(--esri-greenDark)}

  .of-right{display:flex;align-items:center;gap:8px;flex-shrink:0;margin-left:auto}

  /* The way to My Box. Quiet while the box is empty and lit the
     moment anything is waiting, so a reviewer can tell at a glance
     without reading the number. */
  .of-inbox{display:inline-flex;align-items:center;gap:5px;white-space:nowrap;
            font-family:var(--f-head);font-size:11px;font-weight:700;letter-spacing:.5px;
            text-transform:uppercase;text-decoration:none;color:var(--tertiary);
            background:var(--esri-page);border:1px solid var(--esri-line);
            height:22px;padding:0 7px;transition:all .15s}
  .of-inbox svg{width:11px;height:11px;fill:currentColor;display:block}
  .of-inbox:hover{border-color:var(--esri-green);color:var(--esri-greenDark);background:var(--esri-tint)}
  .of-inbox.live{background:var(--esri-green);border-color:var(--esri-green);color:#fff}
  .of-inbox.live:hover{background:var(--esri-greenDark);border-color:var(--esri-greenDark);color:#fff}
  .of-inbox i{display:inline-flex;align-items:center;justify-content:center;
              min-width:15px;height:15px;padding:0 3px;font-style:normal;font-size:9.5px;
              background:#fff;color:var(--esri-greenDark)}
  /* The band a slice of the mix put the page on, and the way off it. */
  .of-band{display:inline-flex;align-items:center;gap:6px;white-space:nowrap;
           font-family:var(--f-head);font-size:11px;font-weight:700;color:#fff;
           background:var(--esri-green);border:1px solid var(--esri-green);
           padding:2px 7px;text-decoration:none}
  .of-band:hover{background:var(--esri-greenDark);border-color:var(--esri-greenDark)}
  .of-band i{font-style:normal;font-size:13px;line-height:1;opacity:.85}
  .of-clear{display:inline-flex;align-items:center;gap:5px;
            font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.7px;
            text-transform:uppercase;color:var(--esri-greenDark);text-decoration:none;
            white-space:nowrap}
  .of-clear:hover{text-decoration:underline}
  .of-clear i{display:inline-flex;align-items:center;justify-content:center;
              min-width:15px;height:15px;padding:0 3px;font-style:normal;font-size:9.5px;
              background:var(--esri-green);color:#fff}

  .sc-btn{width:24px;height:24px;display:inline-flex;align-items:center;justify-content:center;
          padding:0;cursor:pointer;background:var(--esri-page);color:var(--tertiary);
          border:1px solid var(--esri-line);transition:all .15s}
  .sc-btn svg{width:11px;height:11px;fill:currentColor;display:block}
  .sc-btn:hover{border-color:var(--esri-green);background:var(--esri-tint);color:var(--esri-greenDark)}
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
  .stat b{display:block;font-family:var(--f-head);font-size:27px;font-weight:800;color:var(--esri-figure);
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
  .chart-expand:hover{border-color:var(--esri-green);color:var(--esri-greenDark);background:var(--esri-tint)}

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
  /* The figure itself. Heavier and tighter than the reference drew it:
     at 40px, Inter's semibold on white read as grey from a metre away
     - which is the distance this page is actually looked at from. */
  .ops-indicators .stat b{flex:1;display:flex;align-items:center;justify-content:center;
        font-size:42px;font-weight:800;letter-spacing:-1px;
        color:var(--esri-figure);line-height:1}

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

    /* The headline figures stay on one row, whatever the scope puts in
       it.

       Four tiles for most of the page, five once an activity is chosen
       and its mean can be taken - and six for the two activities that
       carry a figure of their own: a petrol station's "For closure" and
       an occupied building's "Follow-ups made". Six would not fit at
       auto-fit's 140px floor in a column two thirds of a 1280px screen,
       so the sixth wrapped onto a second row, and that row came out of
       the map's height rather than out of white space.

       A column per tile instead, each free to shrink - the figure and
       the caption scale with the width so six read as comfortably as
       four, down to a floor at the narrow end. Below 900px the page is
       a plain stack and the grid above goes on wrapping, which is right
       there: six of these at phone width is not one row anybody can
       read. */
    .ops-indicators{flex:0 0 auto;grid-template-columns:none;
                    grid-auto-flow:column;grid-auto-columns:minmax(0,1fr)}
    .ops-indicators .stat{padding:7px 10px 9px}
    .ops-indicators .stat span{font-size:clamp(11.5px,0.95vw,14.5px)}
    .ops-indicators .stat b{font-size:clamp(26px,2.6vw,42px);letter-spacing:-0.5px}
    .ops-lower{flex-direction:row;align-items:stretch;flex:1;min-height:0}
    .ops-lower .geo-card{flex:0 0 25%;max-width:25%}
    .geo-card,.geo-card .chart-box,.ops-mapcol{min-height:0}
    .ops-mapcol{flex:1;gap:4px}
    .map-card{display:flex;flex-direction:column;flex:0 0 80%;min-height:0}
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
    /* Narrowed to petrol the right column holds three cards, not
       two. The siting pair is four numbers and a line of reading, so
       it takes its own height and leaves the rest to the pie above
       and the trend below - which are the two that use room. */
    .ops-right .petrol-right{flex:0 0 auto}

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
  .ops-fines{display:grid;gap:4px;grid-template-columns:repeat(3,1fr)}

  .fine-card{position:relative;display:flex;flex-direction:column;
             padding:4px 9px 5px}
  .fine-card .stat-open{top:3px;right:3px}

  .fine-cap{font-family:var(--f-head);font-size:11px;font-weight:700;color:var(--esri-text);
            line-height:1.2}
  .fine-card>b{flex:1;display:flex;align-items:center;justify-content:center;gap:5px;
               font-family:var(--f-head);font-size:19px;font-weight:600;line-height:1;
               color:var(--esri-text);font-variant-numeric:tabular-nums;
               padding:2px 0;min-width:0;overflow:hidden}
  .fine-card>b small{font-size:10px;font-weight:700;letter-spacing:.7px;color:var(--tertiary);
                     align-self:flex-end;padding-bottom:3px}
  /* The quiet line under each figure is the way into the register:
     the button opens the rows this page holds, the line opens every
     fine the City has. */
  .fine-note{font-family:var(--f-head);font-size:9px;font-weight:600;letter-spacing:.4px;
             text-transform:uppercase;color:var(--tertiary);text-align:center;line-height:1.3;
             text-decoration:none;border-bottom:1px solid transparent;align-self:center}
  a.fine-note:hover{color:var(--esri-greenDark);border-bottom-color:var(--esri-greenDark)}
  .fine-cap{padding-right:20px}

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
  .mt-row i{display:inline-block;width:11px;height:11px;border-radius:50%;flex-shrink:0;
            box-shadow:0 0 0 1.5px #fff,0 0 0 2px rgb(0 0 0 / 12%)}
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
  .map-btns button:hover{background:var(--esri-tint);color:var(--esri-greenDark)}
  .map-btns button.on{background:var(--esri-green);color:#fff}
  .map-btns button.busy{background:var(--esri-tint);color:var(--esri-greenDark);opacity:.7}
  .map-btns button.failed{background:#f8e3e7;color:#8E1B2F}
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
  #cok-map .leaflet-bar a:hover{background:var(--esri-tint);color:var(--esri-greenDark)}

  /* ---- Find a premises ----
     The legend's own panel, in the same corner and the same skin, so
     the map carries one kind of panel rather than two. */
  .map-find{position:absolute;top:110px;right:8px;z-index:451;width:216px;
            font-family:var(--f-head);background:var(--esri-el);
            border:1px solid var(--esri-line);box-shadow:0 1px 4px rgb(0 0 0 / 14%);
            padding:7px 9px 8px}
  .map-find.leaflet-control{position:static;z-index:auto;margin:6px 10px 0;clear:both}
  .mf-lab{display:block;font-size:10.5px;font-weight:700;letter-spacing:.9px;
          text-transform:uppercase;color:var(--esri-text);margin-bottom:4px}
  #map-find-q{width:100%;height:26px;padding:0 7px;font-family:var(--f-body);font-size:12px;
              color:var(--esri-text);background:#fff;border:1px solid var(--esri-line)}
  #map-find-q:focus{outline:none;border-color:var(--esri-green)}
  .mf-hits{max-height:40vh;overflow-y:auto;margin-top:5px}
  .mf-hit{display:block;width:100%;text-align:left;border:0;background:none;cursor:pointer;
          padding:5px 6px;border-top:1px solid var(--esri-line);line-height:1.3}
  .mf-hit:first-child{border-top:0}
  .mf-hit:hover{background:var(--esri-tint)}
  .mf-hit b{display:block;font-size:11.5px;font-weight:700;color:var(--esri-text);
            overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mf-hit span{display:block;font-size:10.5px;font-weight:600;color:var(--tertiary);
               overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mf-note{font-size:10.5px;font-weight:600;color:var(--tertiary);padding:5px 6px;margin:0}

  @media(max-width:699px){.map-tools{width:150px}.map-find{width:176px}}

  /* The map card carries the map and nothing else, so it gives up
     its own padding: the map runs to the card's outline, the way the
     reference's map widget does. The branch with no coordinates to
     draw keeps the padding, having words in it rather than a map. */
  .map-card{padding:0}
  .map-blank{padding:9px 12px}
  .map-btns .chart-expand{position:static;width:30px;height:30px;border:0;background:none;
                          color:var(--esri-text)}
  .map-btns .chart-expand svg{width:15px;height:15px}
  .map-btns .chart-expand:hover{background:var(--esri-tint);color:var(--esri-greenDark)}

  /* In the full view the map is already as big as it goes. */
  .chart-modal-body #cok-map{height:100%}
  .chart-modal-body .map-expand{display:none}

  /* ═══════ Off-page panels ═══════
     Rendered with the page, shown only once the shared frame takes
     one in. The list fills the frame and scrolls inside it, with its
     own header staying put as it does. */
  .offstage{display:none}
  .list-loading{padding:34px 20px;text-align:center;font-family:var(--f-head);
                font-size:13px;font-weight:600;color:var(--tertiary)}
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
  /* While the file is being built. A PDF of two thousand rows takes a
     moment, and a button that looks idle invites a second click. */
  .lf-export.busy{opacity:.65;cursor:progress}

  /* The three formats, under the button that offers them. A
     spreadsheet is what a case is followed up in, a PDF is what gets
     tabled and signed off, and a Word document is what gets pasted
     into a report - so the choice is the reader's, not ours. */
  .lf-exp{flex:0 0 auto}
  /* Fixed, and placed from the button's own position by the script.

     Not absolute: the filter row scrolls sideways on a narrow screen,
     which makes it a scroll container - and a container that clips one
     axis clips the other, so a menu hanging below the row was cut off
     at the row's own height. Fixed takes it out of that box
     altogether, which is also what lets it hang over the table while
     the panel is in the full-view frame. */
  .lf-exp-menu{position:fixed;z-index:1200;min-width:142px;
               background:var(--esri-el);border:1px solid var(--esri-line);
               box-shadow:0 4px 14px rgba(0,0,0,.14);padding:3px}
  .lf-exp-menu button{display:flex;align-items:center;justify-content:space-between;gap:10px;
                      width:100%;padding:6px 9px;border:0;background:none;cursor:pointer;
                      font-family:var(--f-head);font-size:12px;font-weight:700;
                      color:var(--esri-text);text-align:left}
  .lf-exp-menu button:hover{background:var(--esri-tint);color:var(--esri-greenDark)}
  .lf-exp-menu button:focus-visible{outline:2px solid var(--esri-green);outline-offset:-2px}
  .lf-exp-menu button.on{background:var(--esri-green);color:#fff}
  .lf-exp-menu button i{font-style:normal;font-size:10px;font-weight:600;color:var(--tertiary)}
  .lf-exp-menu button:hover i,.lf-exp-menu button.on i{color:inherit}
  .lf-exp-say{margin:3px;padding:6px 8px;background:#f8e3e7;color:#8E1B2F;
              font-size:11px;line-height:1.4;max-width:200px}

  .list-wrap{flex:1;min-height:0;overflow:auto}
  /* Twelve columns do not fit a frame this wide at a readable size,
     so the table keeps its width and the wrapper scrolls. */
  .list-tbl{min-width:1180px;border-collapse:collapse}
  /* The column titles carry weight now: dark on a tinted ground with
     the header green beneath them, rather than the pale grey caps
     they were, which a reader had to hunt for. */
  .list-wrap thead th{position:sticky;top:0;z-index:1;background:var(--esri-tint);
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

  /* ═══════ The Summary ═══════
     The unit's own summary sheet. Unlike every other list on this page
     it is read across as well as down, and it is five tables rather
     than one - so the panel scrolls as a whole and each table scrolls
     sideways within it. Eleven named findings do not fit a frame at a
     size anybody can read, and shrinking them until they do is how a
     figure stops being checked.

     The colour says what kind of figure a column holds, not how large
     it is: the scope itself and what complied in green, what did not
     in red, what stands between them in amber, each named finding in
     the gold the unit's own sheet uses, and a plain population count
     in grey. */
  #list-summary{overflow:auto;padding:0 2px 10px}
  .sum-panel{display:flex;flex-direction:column;gap:2px}
  .sum-panel.is-busy,.list-pane.is-busy{opacity:.45;pointer-events:none}

  /* ---- The filter row ----
     One row, and it stays one row: on a narrow screen it scrolls
     sideways rather than stacking, exactly as every list panel's own
     filter row does. A row that wrapped to three lines would push the
     tables down the panel and move the controls under the cursor
     every time the window changed width. */
  .sum-filters{position:sticky;top:0;z-index:4;display:flex;align-items:center;gap:6px;
        flex-wrap:nowrap;overflow-x:auto;padding:8px 2px 9px;margin-bottom:6px;
        background:var(--esri-el);border-bottom:1px solid var(--esri-line)}
  .sum-filters>*{flex:0 0 auto}
  .sum-filters .sf-c{height:28px;padding:0 7px;border:1px solid var(--esri-line);
        background:var(--white);color:var(--esri-text);
        font-family:var(--f-body);font-size:12px}
  /* Capped so that one long activity name - "Hygiene in Factories,
     Workshops, Garages & Car Washes" - cannot take the width the
     other five controls need. */
  .sum-filters select.sf-c{max-width:150px}
  .sum-filters input[type="date"].sf-c{width:124px}
  .sum-filters .sf-c:focus{outline:2px solid var(--esri-green);outline-offset:-1px}
  .sf-date{display:flex;align-items:center;gap:4px;white-space:nowrap;
        font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.7px;
        text-transform:uppercase;color:var(--tertiary)}
  .sf-clear{height:28px;padding:0 10px;border:1px solid var(--esri-line);background:var(--white);
        font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.7px;
        text-transform:uppercase;color:var(--tertiary);cursor:pointer;white-space:nowrap}
  .sf-clear:hover{color:var(--esri-greenDark);border-color:var(--esri-green)}
  /* The scope line gives up its width first: it repeats what the
     controls beside it already say, so it is the one thing on the row
     that can be shortened rather than scrolled to. */
  .sf-scope{flex:0 1 auto;min-width:0;margin-left:auto;padding-left:4px;
        font-size:11px;color:var(--tertiary);
        white-space:nowrap;overflow:hidden;text-overflow:ellipsis}

  /* ---- Every activity ---- */
  .sum-h{display:flex;align-items:baseline;gap:9px;margin:14px 0 7px;
         font-family:var(--f-head);font-size:14px;font-weight:800;letter-spacing:.2px;
         color:var(--esri-text)}
  .sum-h i{font-style:normal;font-size:11px;font-weight:700;color:var(--tertiary)}

  .sum-cards{display:grid;gap:6px;grid-template-columns:repeat(auto-fill,minmax(132px,1fr))}
  .sum-card{display:flex;flex-direction:column;gap:2px;padding:9px 11px;text-align:left;
        border:1px solid var(--esri-line);background:var(--white);cursor:pointer;
        transition:border-color .15s,background .15s}
  .sum-card b{font-family:var(--f-head);font-size:26px;font-weight:800;line-height:1;
              letter-spacing:-.5px;color:var(--esri-figure);font-variant-numeric:tabular-nums}
  .sum-card span{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.3px;
                 color:var(--tertiary);line-height:1.3}
  .sum-card:hover{border-color:var(--esri-green);background:var(--esri-tint)}
  .sum-card.on{border-color:var(--esri-greenDark);background:var(--esri-tintOn);box-shadow:inset 0 -3px 0 var(--esri-greenDark)}
  /* Nothing in scope: still shown, so a reader can see the question
     was asked, but it narrows to nothing and does not pretend to be a
     control. */
  .sum-card.nil{cursor:default;opacity:.5}
  .sum-card.nil:hover{border-color:var(--esri-line);background:var(--white)}

  /* ---- A table ---- */
  .sum-block{margin-bottom:6px}
  .sum-wrap{overflow-x:auto;border:1px solid var(--esri-line);background:var(--white)}
  .sum-tbl{border-collapse:collapse;width:100%;font-size:12px}
  .sum-tbl th{padding:6px 8px;text-align:center;vertical-align:bottom;
              font-family:var(--f-head);font-size:10.5px;font-weight:800;letter-spacing:.2px;
              line-height:1.3;white-space:normal;min-width:76px;max-width:118px}
  .sum-tbl td{border:1px solid var(--esri-line)}

  /* The place column: the one thing read down rather than across, so
     it stays put while the findings scroll under the cursor. */
  .sum-tbl th.sum-place,.sum-tbl td.sum-place{position:sticky;left:0;z-index:2;
        min-width:124px;max-width:160px;text-align:left;white-space:nowrap;
        background:var(--esri-tint);border-right:2px solid var(--esri-green)}
  .sum-tbl tbody th.sum-place{padding:6px 10px;font-size:11.5px;font-weight:700;
        color:var(--esri-text)}
  .sum-tbl thead th.sum-place{z-index:3}

  /* "All" above the places it is made of, and set apart: it is the
     line a reader quotes, and a total that looks like one more
     district gets read as one more district. */
  .sum-tbl tr.sum-all td,.sum-tbl tr.sum-all th{border-bottom:2px solid var(--esri-green)}
  .sum-tbl tr.sum-all .sum-num{font-size:21px}
  .sum-tbl tr.sum-all th.sum-place{background:var(--esri-tintDeep)}

  /* The figure is the control. A number drawn as text and a number
     that opens its rows must not look alike, so the whole cell is the
     target and it says so on hover. */
  .sum-cell{padding:0;text-align:center}
  .sum-num{position:static;width:100%;height:100%;min-height:34px;z-index:auto;
           display:flex;align-items:center;justify-content:center;padding:4px 6px;
           border:0;background:none;cursor:pointer;
           font-family:var(--f-head);font-size:16px;font-weight:800;
           font-variant-numeric:tabular-nums;color:var(--esri-figure);
           text-decoration:underline;text-decoration-color:rgba(0,0,0,.22);
           text-underline-offset:3px;transition:background .15s}
  .sum-num:hover{background:rgba(0,0,0,.09);border-color:transparent;
                 color:var(--esri-text);text-decoration-color:currentColor}
  .sum-num:focus-visible{outline:2px solid var(--esri-greenDark);outline-offset:-2px}
  .sum-nil{display:flex;align-items:center;justify-content:center;min-height:34px;
           font-family:var(--f-head);font-size:15px;font-weight:600;color:#9aa29d}

  .sum-tbl th.sum-total{background:var(--esri-green);color:#fff}
  .sum-tbl td.sum-total{background:#e4f1e5}
  .sum-tbl th.sum-good{background:#8ab83f;color:#17330f}
  .sum-tbl td.sum-good{background:#eef5e2}
  .sum-tbl th.sum-warn{background:#d9941a;color:#33200a}
  .sum-tbl td.sum-warn{background:#fbefdb}
  .sum-tbl th.sum-bad{background:#B0233C;color:#fff}
  .sum-tbl td.sum-bad{background:#f8e3e7}
  .sum-tbl th.sum-plain{background:#c9a227;color:#332806}
  .sum-tbl td.sum-plain{background:#f8f1da}
  /* A population count, not a finding - grey, so it is never read as
     one more thing gone wrong. */
  .sum-tbl th.sum-flat{background:#75837b;color:#fff}
  .sum-tbl td.sum-flat{background:#edf0ee}

  .sum-empty{padding:22px 16px;border:1px solid var(--esri-line);background:var(--white);
             text-align:center}
  .sum-empty b{display:block;font-family:var(--f-head);font-size:13px;color:var(--esri-text)}
  .sum-empty span{display:block;margin-top:3px;font-size:11.5px;color:var(--tertiary)}

  @media (max-width:760px){
    .sf-scope{display:none}
    .sum-filters{gap:5px}
  }

  /* The two verdict columns, as pills - the same tones the rest of
     the platform gives a band. */
  .pill{display:inline-block;padding:3px 9px;font-family:var(--f-head);font-size:10.5px;
        font-weight:700;letter-spacing:.3px;white-space:nowrap}
  .pill.good{background:#e4f1e5;color:#1B5E20} .pill.fair{background:#e3edf5;color:#17567F}
  .pill.weak{background:#fbeee3;color:#9C3F12} .pill.poor{background:#f8e3e7;color:#8E1B2F}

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
  tr.rowclick:hover td{background:var(--esri-tint)}
  tr.late td{background:#f8e3e7}

  /* ═══════ Petrol stations ═══════
     These take over the slots the location chart and the trend hold
     otherwise, so they inherit that layout's heights and have to
     scroll inside the card rather than grow it - the page is one
     screen and must stay one screen. */

  /* ---- Deliberation status: pie beside a legend that states every
     figure outright, so nothing has to be hovered or clicked to be
     read, and the map's colour key is always in view. ---- */
  .mix-full{flex:1;display:flex;flex-direction:column;gap:7px;min-height:0}

  /* The proportion, as one bar across the card. Segments are flexed
     by their own count, so the widths are the shares and no number
     has to be turned into a percentage to draw them. */
  .mix-bar{display:flex;height:26px;flex:0 0 auto;overflow:hidden;
           background:var(--esri-page)}
  .mb-seg{display:flex;align-items:center;justify-content:center;min-width:0;
          transition:flex-grow .3s ease}
  .mb-seg i{font-style:normal;font-family:var(--f-head);font-size:11px;font-weight:800;
            color:#fff;text-shadow:0 1px 2px rgba(0,0,0,.35);padding:0 2px}
  /* A sliver too narrow for its own figure drops it rather than
     spilling it over the neighbouring colour. */
  .mb-seg{container-type:inline-size}
  @container (max-width: 22px){ .mb-seg i{display:none} }

  .mix-key{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px;
           justify-content:center}
  .mk-row{display:grid;grid-template-columns:9px 1fr auto auto;gap:6px;
          align-items:center;padding:4px 5px;background:var(--esri-page)}
  .mk-dot{width:9px;height:9px;border-radius:50%;display:block}
  .mk-label{font-size:10.5px;line-height:1.2;color:var(--esri-text);min-width:0;
            overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mk-n{font-family:var(--f-head);font-size:13px;font-weight:800;color:var(--esri-text)}
  .mk-pct{font-family:var(--f-head);font-size:10px;font-weight:700;color:var(--tertiary);
          min-width:3.2ch;text-align:right}
  /* Kept in place rather than removed - the key is read against the
     map, and a missing row would be a missing colour. */
  .mk-zero{opacity:.45}

  /* Why they close - a rate per ground, in the narrow 25% column */
  .why-scroll{flex:1;min-height:0;overflow-y:auto}
  .why-row{display:grid;grid-template-columns:1fr auto;gap:2px 7px;
           align-items:center;padding:3px 0}
  .why-label{font-size:11.5px;color:var(--esri-text);min-width:0;
             overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .why-track{grid-column:1;height:10px;background:var(--esri-page);min-width:0}
  .why-val{grid-column:2;grid-row:1 / span 2;text-align:right;white-space:nowrap}
  .why-val b{font-family:var(--f-head);font-size:15px;font-weight:800;color:var(--esri-text)}
  .why-val i{font-style:normal;font-size:10.5px;color:var(--tertiary)}
  .why-fill{height:100%}

  .why-combos{display:flex;gap:4px;flex-wrap:wrap;margin-top:9px;
              padding-top:8px;border-top:1px solid var(--esri-line)}
  .combo{flex:1 1 52px;background:var(--esri-page);padding:5px 6px;text-align:center}
  .combo b{display:block;font-family:var(--f-head);font-size:16px;font-weight:800;
           color:var(--esri-text);line-height:1.1}
  .combo span{font-size:9.5px;color:var(--body-text);line-height:1.3;display:block}

  /* The siting/operations pair, and the flagged stations under it -
     the right-hand column when the page is narrowed to petrol. */
  .petrol-right{overflow:hidden}
  .sub-h3{margin:10px 0 5px;padding-top:9px;
          border-top:1px solid var(--esri-line);flex:0 0 auto}
  /* The card rule sets h3 to 18px; a divider heading inside one sits
     a step below the card's own title. */
  .card .sub-h3{font-size:13px}
  .petrol-right h3 em{font-style:normal;font-size:13px;font-weight:700;
                      color:#8E1B2F;margin-left:5px}

  .gap-pair{display:grid;gap:8px;grid-template-columns:1fr 1fr;flex:0 0 auto}
  /* Each half is a link to its own criteria, so it has to read as
     one: the whole tile lights, not just the word. */
  a.gap-one{display:block;padding:6px 8px;text-decoration:none;
            background:var(--esri-page);border-left:3px solid transparent;
            transition:background .15s,border-color .15s}
  a.gap-one:hover{background:var(--esri-tint);border-left-color:var(--esri-green)}
  a.gap-one:focus-visible{outline:2px solid var(--esri-green);outline-offset:1px}
  .gap-go{font-style:normal;font-size:13px;line-height:1;color:var(--tertiary);
          vertical-align:-1px}
  a.gap-one:hover .gap-go{color:var(--esri-greenDark)}
  .gap-one span{display:block;font-family:var(--f-head);font-size:10px;font-weight:700;
                letter-spacing:.7px;text-transform:uppercase;color:var(--tertiary)}
  .gap-one b{display:block;font-family:var(--f-head);font-size:23px;font-weight:800;
             color:var(--esri-text);line-height:1.15}
  .gap-one b i{font-style:normal;font-size:13px;font-weight:700;color:var(--tertiary)}
  .gap-track{height:8px;background:var(--esri-page);margin-top:4px}
  .gap-fill{height:100%}
  .gap-fill.siting{background:#B0233C}
  .gap-fill.ops{background:var(--esri-green)}
  .gap-read{margin-top:8px;font-size:11px;line-height:1.5;color:var(--body-text);flex:0 0 auto}

  /* The grounds a station is flagged on, in the closure list. Pills
     rather than a comma list: a station failing three grounds is
     three separate findings, and each has to be countable by eye. */
  .ground{display:inline-block;margin:1px 3px 1px 0;padding:2px 7px;
          background:#f8e3e7;color:#8E1B2F;
          font-family:var(--f-head);font-size:10.5px;font-weight:700;
          letter-spacing:.2px;white-space:nowrap}
  .ground-none{font-size:11px;font-style:italic;color:var(--tertiary)}

  /* ═══════ Occupied buildings — after the follow-up ═══════
     The movement bar reuses the petrol mix's own bar and key, so the
     two cards are read the same way. What is added here is that each
     key row is itself the way into its list: a count of buildings a
     follow-up did not move is only useful if somebody can be sent to
     them. */
  .fu-card{overflow:hidden}
  .fu-stack{flex:1;display:flex;flex-direction:column;gap:8px;min-height:0}

  /* A key row that opens a list. It carries .chart-expand because
     that is what the frame binds its click to - see the script - so
     the corner-button geometry that class otherwise sets has to be
     undone, exactly as the map's own button stack undoes it. */
  .fu-key .chart-expand{position:static;width:auto;height:auto;z-index:auto;
                        text-align:left;cursor:pointer}
  button.fu-open{border:0;border-left:3px solid transparent;font:inherit}
  button.fu-open:hover{background:var(--esri-tint);border-left-color:var(--esri-green)}
  button.fu-open:focus-visible{outline:2px solid var(--esri-green);outline-offset:1px}
  /* A row with nothing in it is still shown - the key is read against
     the bar - but it is not a list worth opening. */
  button.fu-open.mk-zero{cursor:default}
  button.fu-open.mk-zero:hover{background:var(--esri-page);border-left-color:transparent}

  .fu-read{flex:0 0 auto;font-size:11px;line-height:1.5;color:var(--body-text)}
  .fu-read b{font-family:var(--f-head);font-size:12.5px;font-weight:800;color:var(--esri-text)}

  /* The date a percentage was recorded on, under it. A before-and-
     after pair says nothing without them: "68% then 81%" is a
     different finding over three weeks than over two years. */
  .fu-when{display:block;font-style:normal;font-weight:400;font-size:10px;
           color:var(--tertiary);letter-spacing:.2px}
  /* Not a verdict on the building - only a statement that nothing
     moved - so its own flat grey rather than a band's colour. */
  .pill.flat{background:#eceeed;color:#55605b}

  /* ---- What changed ----
     The criteria that account for the movement, one pill each. Up and
     down rather than tick and cross, so the cell is read the same way
     as the movement pill beside it: the arrow says which way this
     particular requirement went.

     The column is the widest on the row and the only one holding
     sentences, so it takes a fixed share and each pill clips to one
     line with its full wording in the title. A cell that wrapped to
     four lines would set the height of every row in the table. */
  .list-chg-h{min-width:260px}
  .list-chg{max-width:340px;vertical-align:top}

  /* ---- The six-column follow-up table ----
     Four columns held one word each - building, UPI, district,
     sector - beside two holding whole paragraphs, which on a printed
     page is a table nobody can read. Everything naming the premises
     is one cell now, laid out as a record card. */
  .fu-tbl td{vertical-align:top}
  .fu-ent-h{min-width:200px}
  .fu-score-h{min-width:92px}
  .fu-move-h{min-width:110px}

  .fu-ent{max-width:240px}
  .fu-f{display:block;font-size:11.5px;line-height:1.35;margin:1px 0;
        color:var(--esri-text)}
  .fu-f i{display:block;font-style:normal;font-size:9.5px;font-weight:700;
          letter-spacing:.4px;text-transform:uppercase;color:var(--tertiary)}
  /* The premises' own name is what a reader looks for first. */
  .fu-f-name{font-family:var(--f-head);font-size:13px;font-weight:800;
             margin:3px 0}
  .fu-f em{display:block;font-style:normal}

  /* The two scores, each over the date it was recorded on. */
  .fu-score{white-space:nowrap;font-variant-numeric:tabular-nums}
  .fu-score a,.fu-score b{font-family:var(--f-head);font-size:15px;font-weight:800;
                          color:var(--esri-text);text-decoration:none}
  .fu-score a:hover{color:var(--esri-greenDark);text-decoration:underline}

  /* Tinted the way the exported cell is, so the screen and the file
     are read the same way. */
  .fu-move.good{background:#f1f7f2}
  .fu-move.poor{background:#fbf0f2}
  .fu-move.flat{background:#f3f5f4}

  /* The line that says what happened, above the criteria it happened
     to. This is the whole of the readability fix: an arrow left the
     reader to work out that up meant the item now passes, and a
     reader who has to work something out will get it wrong
     eventually. */
  .chg-cap{display:block;margin:5px 0 2px;padding:2px 7px;
           font-family:var(--f-head);font-size:10px;font-weight:800;
           letter-spacing:.5px;text-transform:uppercase}
  .chg-cap:first-child{margin-top:0}
  .chg-cap.fixed{background:#2E7D32;color:#fff}
  .chg-cap.lapsed{background:#B0233C;color:#fff}

  /* Wrapped, not clipped. These are numbered findings an officer
     works from, and one cut off at the column edge is one nobody can
     act on - so the cell grows and the row with it. The hanging
     indent keeps the wrapped half clear of its own number. */
  .chg{display:block;max-width:100%;margin:1px 0 1px 9px;
       padding:2px 7px 2px 17px;text-indent:-10px;
       font-size:10.5px;line-height:1.45;white-space:normal}
  .chg.fixed{background:#e4f1e5;color:#1B5E20}
  .chg.lapsed{background:#f8e3e7;color:#8E1B2F}
  .chg-none{font-size:11px;font-style:italic;color:var(--tertiary)}
  /* Nothing outstanding - a finding in its own right, and the one a
     reader scanning the "Rest to comply" column is looking for. */
  .chg-clear{display:inline-block;padding:2px 7px;font-style:normal;
             background:#e4f1e5;color:#1B5E20;
             font-family:var(--f-head);font-size:10.5px;font-weight:700}
  /* Not a neutral note but a warning about the record: the movement
     beside it is measured against a visit that scored nothing, so it
     should not be read until that record is finished. Amber rather
     than red - nothing is wrong with the building, something is
     missing from the file. */
  .chg-warn{display:inline-block;padding:2px 7px;font-style:normal;
            background:#fbeee3;color:#9C3F12;cursor:help;
            font-family:var(--f-head);font-size:10.5px;font-weight:700}

  .chart-modal-body .list-chg{max-width:520px}
  .chart-modal-body .chg{font-size:12px;padding:3px 9px}

  /* ---- Full view ----
     The frame is the whole window, so these panels stop being a
     narrow column and are laid out for the width they are given:
     the bar lists in columns, the station list in a grid, and
     everything at a size meant for reading rather than glancing.
     Scoped to the frame so the small cards are untouched. */
  .chart-modal-body #petrol-grounds,
  .chart-modal-body #petrol-closures{max-height:none;overflow:visible}

  .chart-modal-body #petrol-grounds{columns:2;column-gap:34px}
  .chart-modal-body #petrol-grounds > *{break-inside:avoid}
  .chart-modal-body .why-row{grid-template-columns:minmax(180px,1fr) auto;
                             padding:5px 0}
  .chart-modal-body .why-label{font-size:13px;white-space:normal}
  .chart-modal-body .why-track{height:13px}
  .chart-modal-body .why-val b{font-size:17px}
  .chart-modal-body .sub-h3{font-size:15px;margin-top:16px}
  .chart-modal-body .combo b{font-size:21px}
  .chart-modal-body .combo span{font-size:11px}

  .chart-modal-body .gap-pair{max-width:560px}
  .chart-modal-body .gap-one b{font-size:34px}
  .chart-modal-body .gap-read{font-size:13px;max-width:70ch}

  /* Full view: the bar grows and the figures come up with it. The
     same markup at a readable size - nothing is redrawn, so the full
     view cannot disagree with the card. */
  .chart-modal-body .mix-full{gap:22px;height:auto;max-width:1100px}
  .chart-modal-body .mix-bar{height:72px}
  .chart-modal-body .mb-seg i{font-size:20px}
  .chart-modal-body .mix-key{gap:5px}
  .chart-modal-body .mk-row{padding:11px 14px;
                            grid-template-columns:15px 1fr auto auto;gap:12px}
  .chart-modal-body .mk-dot{width:15px;height:15px}
  .chart-modal-body .mk-label{font-size:16px;white-space:normal}
  .chart-modal-body .mk-n{font-size:24px}
  .chart-modal-body .mk-pct{font-size:14px;min-width:4.5ch}

  /* The siting pair opens its criteria from the full view too. */
  .chart-modal-body a.gap-one{padding:14px 16px}
  .chart-modal-body .gap-one span{font-size:12px}

  /* The follow-up card at the size the frame gives it. Its bar and
     key are the mix's, so they come up with the rules above; what is
     left is the card's own stack and the sentence under it. */
  .chart-modal-body #fu-outcome{gap:22px;height:auto;max-width:1100px}
  .chart-modal-body .fu-read{font-size:14px;max-width:70ch}
  .chart-modal-body .fu-read b{font-size:16px}

  @media(max-width:699px){
    .card{padding:18px 16px}
    .chart-box{height:230px}
    .gap-pair{grid-template-columns:1fr 1fr}
    .why-scroll{max-height:240px}
    .chart-modal-body #petrol-grounds{columns:1}
  }

  @media print{.chart-expand,.chart-modal{display:none!important}}

  /* ═══════ The figures ═══════
     Every number this page states, in solid black against the white
     panel it sits on - the one thing a reader came here to read. Its
     caption stays in text colour beside it: two blacks would leave the
     figure nothing to stand out from.

     Gathered in one rule rather than written into each of the dozen
     components that draw a number, so "the figures are black" is a
     line somebody can find and change rather than a property to be
     hunted for. Last in the sheet because each of those components
     sets its own colour above, and this is the one that must win. */
  .ops-indicators .stat b,
  .stat b,
  .sum-card b,
  .sum-num,
  .sum-tbl tr.sum-all .sum-num,
  .mk-n,
  .why-val b,
  .combo b,
  .gap-one b,
  .fu-read b,
  .fu-score a,
  .fu-score b{color:var(--esri-figure)}

  /* The figure's own hover keeps it black - the cell tints, the number
     does not change colour under the cursor. */
  .sum-num:hover{color:var(--esri-figure)}
</style>
@endpush
