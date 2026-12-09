{{--
  The One Stop Center's dashboard, as a panel.

  Lifted out of osc/portal.blade.php so that the executive dashboard can
  draw the same screen when it is narrowed to Desk Review, rather than a
  second page imitating this one. Every figure, every chart and the map
  come from App\Services\OscRegister on both pages, so a desk review
  counted here and counted there is the same desk review.

  What the caller supplies:

    kpis       the indicator tiles, in the order they are drawn, each
               ['n', 'label', 'tone'] and one way underneath the figure:
               'url' for a page, or 'pane' for the shared full-view
               frame - ['chart', 'src', 'title', 'open']. Neither draws
               the figure with no way underneath it at all, which is
               what a reader who cannot open the Center's own register
               gets. See the note above the row
    issues     whether to draw the issues-by-district bars. The portal
               draws them; the executive screen does not carry the
               issue strand at all - see the note on its own tiles
    gridId     the element the script measures the window against
    figures, outcomes, byDistrict, map, standings, oldest
               straight off OscRegister

  The page around it brings its own chrome - the portal has a tab band
  and the Center's own filter bar, the executive dashboard has its
  activity row - and its own @push('styles') and @push('scripts'), where
  it includes dashboard-skin and dashboard-script beside this.
--}}

@php
  $gridId = $gridId ?? 'osc-grid';
  $issues = $issues ?? true;

  $answered = max(0, $figures['incompliant'] - $figures['owed']);

  /* The ring's own total, both segments, so the figure in the middle
     is a share of the ring the reader is looking at. */
  $reviewed  = array_sum($outcomes);
  $clearPct  = $reviewed ? round($outcomes['compliant'] / $reviewed * 100) : null;
  $answerPct = $figures['incompliant'] ? round($answered / $figures['incompliant'] * 100) : null;
@endphp

  <div class="ops-grid" id="{{ $gridId }}">
    <div class="ops-left">

      {{-- Every tile opens the rows behind it, and the whole tile is
           the control either way - a figure nobody can get underneath
           is a figure nobody can act on.

           Two ways of getting underneath one, because the two screens
           that draw this panel reach their rows differently:

             url    a page. The Center's own review register, narrowed
                    to the tab that holds exactly what the tile counted
             pane   the dashboard's shared full-view frame, with the
                    rows fetched into it - for a figure that has no tab
                    on that register to point at, and for a reader who
                    does not hold the Center's screens at all

           A pane tile carries the frame's own corner mark so it reads
           as "this opens a list" rather than as a link somewhere, and
           the mark is decoration: the button is the tile around it, and
           a button inside a button is not markup a browser will keep.

           A tile with neither is drawn as a plain figure. That is not a
           fallback worth reaching for - it is what a reader gets when
           the rows behind a figure are a page they are refused, and a
           tile that opens a 403 is worse than one that opens nothing. --}}
      <div class="ops-indicators">
        @foreach($kpis as $k)
          @if($k['url'] ?? null)
            <a class="stat tone-{{ $k['tone'] ?: 'plain' }}" href="{{ $k['url'] }}">
              <b>{{ number_format($k['n']) }}</b>
              <span>{{ $k['label'] }}</span>
            </a>
          @elseif($k['pane'] ?? null)
            <button type="button"
                    class="stat has-open chart-expand tone-{{ $k['tone'] ?: 'plain' }}"
                    data-chart="{{ $k['pane']['chart'] }}"
                    data-src="{{ $k['pane']['src'] }}"
                    data-title="{{ $k['pane']['title'] }}"
                    title="{{ $k['pane']['open'] }}" aria-label="{{ $k['pane']['open'] }}">
              <b>{{ number_format($k['n']) }}</b>
              <span>{{ $k['label'] }}</span>
              <span class="stat-open" aria-hidden="true">
                <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                  <path d="M1.4 2.6h13.2v2H1.4zM1.4 7h13.2v2H1.4zM1.4 11.4h13.2v2H1.4z"/>
                </svg>
              </span>
            </button>
          @else
            <div class="stat tone-{{ $k['tone'] ?: 'plain' }}">
              <b>{{ number_format($k['n']) }}</b>
              <span>{{ $k['label'] }}</span>
            </div>
          @endif
        @endforeach
      </div>

      <div class="ops-lower">
        {{-- Parcels carrying an issue, by district. The portal draws
             them; a screen that does not carry the issue strand passes
             issues => false and the map takes the whole width. --}}
        @if($issues)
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
        @endif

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
