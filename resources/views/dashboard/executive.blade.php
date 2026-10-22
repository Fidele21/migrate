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
@endphp

{{-- Everything the Esri reference itself shows and nothing it does
     not: no filter panel, no second heading, one screen only. The
     account's own scope (their district, if bound to one) still
     narrows every figure below - there is simply no control on this
     page to narrow it further, the same as the reference has none. --}}
<div class="ops-grid">
  <div class="ops-left">
    <div class="ops-indicators">
      <div class="stat t"><b data-count="{{ $overview['inspections'] }}">0</b><span>Inspections</span></div>
      <div class="stat"><b data-count="{{ $overview['entities'] }}">0</b><span>Premises</span></div>
      <div class="stat g"><b data-count="{{ $outcomes['compliant'] }}">0</b><span>Compliant</span></div>
      @if($filters['type'] ?? null)
        <div class="stat g"><b data-count="{{ $overview['mean'] }}" data-suffix="%">0</b><span>Mean compliance</span></div>
      @else
        <div class="stat y"><b data-count="{{ $liveWithWork->count() }}">0</b><span>Activities with work</span></div>
      @endif
    </div>

    <div class="ops-lower">
      <section class="card geo-card">
        @if($district && count($sectors))
          <h3>By sector</h3>
          <div class="chart-box">
            <button type="button" class="chart-expand" data-chart="cSectors"
                    data-title="By sector — {{ $district }}" aria-label="Full view">&#10530;</button>
            <canvas id="cSectors"></canvas>
          </div>
        @elseif($cityWide && count($districts))
          <h3>By district</h3>
          <div class="chart-box">
            <button type="button" class="chart-expand" data-chart="cDistrict"
                    data-title="By district" aria-label="Full view">&#10530;</button>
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
            <div class="card-head">
              <div>
                <h3>{{ $typeName ?: 'All premises' }}</h3>
                <div class="desc">{{ count($mapped) }} of {{ $overview['entities'] }} located</div>
              </div>
              <div class="map-actions">
                <button type="button" id="map-recentre" class="btn btn-ghost btn-sm">Recentre</button>
                <button type="button" class="chart-expand map-expand" data-chart="cok-map"
                        data-title="{{ $typeName ?: 'All premises' }} on the map" aria-label="Full view">&#10530;</button>
              </div>
            </div>
            <div class="map-wrap">
              <div id="cok-map"></div>
            </div>
            <div class="legend">
              <span><i style="background:#4CAF50"></i>85%+</span>
              <span><i style="background:#8BC34A"></i>70&ndash;84%</span>
              <span><i style="background:#F39C12"></i>50&ndash;69%</span>
              <span><i style="background:#E74C3C"></i>Below 50%</span>
              <span><i style="background:#fff;border:3px solid #D4AF37"></i>Fine outstanding</span>
            </div>
          @else
            <h3>{{ $typeName ?: 'All premises' }}</h3>
            <div class="empty" style="padding:34px 20px">
              <b>No coordinates in this scope</b>
              <span>Use <em>Capture Location</em> on the inspection form.</span>
            </div>
          @endif
        </section>

        <div class="ops-mapfoot">
          <section class="card">
            <h3>{{ $cityWide && ! $district ? 'District summary' : 'Sector summary' }}</h3>
            @php $summaryRows = ($district ? $sectors : $districts) ?? []; @endphp
            @if(count($summaryRows))
              <div class="tbl-wrap">
                <table>
                  <thead>
                    <tr><th>{{ $district ? 'Sector' : 'District' }}</th>
                        <th class="num">Premises</th><th class="num">Compliance</th></tr>
                  </thead>
                  <tbody>
                    @foreach($summaryRows as $row)
                      <tr>
                        <td>{{ $district ? $row->name : $row->district }}</td>
                        <td class="num">{{ $district ? $row->premises : $row->inspections }}</td>
                        <td class="num">{{ $row->compliance }}%</td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
            @else
              <div class="empty" style="padding:14px 10px"><b>Nothing to summarise</b></div>
            @endif
          </section>

          <section class="card ops-count">
            <b>{{ $district ? count($sectors) : count($districts) }}</b>
            <span>{{ $district ? 'Sectors' : 'Districts' }}</span>
          </section>
        </div>
      </div>
    </div>
  </div>

  <div class="ops-right">
    <section class="card ops-mix">
      <h3>Compliance mix</h3>
      <div class="chart-box donut-wrap">
        <canvas id="cMix"></canvas>
      </div>
    </section>

    <section class="card ops-trend">
      <h3>Trend &mdash; last 6 months</h3>
      <div class="chart-box">
        <button type="button" class="chart-expand" data-chart="cTrend"
                data-title="Trend — last 6 months" aria-label="Full view">&#10530;</button>
        <canvas id="cTrend"></canvas>
      </div>
    </section>

    <section class="card risk-card">
      <div class="card-head">
        <div>
          <h3>Danger catches</h3>
          <div class="desc">Below 50%{{ $petrol ? ', or a bad petrol siting' : '' }}</div>
        </div>
      </div>

      @if($danger['list']->isEmpty())
        <div class="empty" style="padding:24px 10px">
          <b>Nothing caught</b>
          <span>Everything here is above the danger line.</span>
        </div>
      @else
        @foreach($danger['list'] as $r)
          <a href="{{ route('inspection.show', $r->inspection_id) }}" class="rowlink row">
            <div class="nm">
              {{ $r->name }}
              <small>{{ $r->district }}@if($r->sector) &middot; {{ $r->sector }}@endif</small>
            </div>
            <div class="track"><div class="fill {{ $r->has_siting_violation ? 'poor' : \App\Services\InspectionStats::band((float) $r->compliance) }}"
                 data-w="{{ $r->compliance }}" style="width:0"></div></div>
            <div class="v">
              @if($r->has_siting_violation)
                <span class="pill poor">Siting</span>
              @else
                {{ round((float) $r->compliance, 1) }}%
              @endif
            </div>
          </a>
        @endforeach

        @if($danger['count'] > $danger['list']->count())
          <div class="mini" style="margin-top:10px">
            {{ $danger['count'] - $danger['list']->count() }} more below the line.
          </div>
        @endif
      @endif
    </section>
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

  document.querySelectorAll('.fill[data-w]').forEach(function (el, i) {
    setTimeout(function () { el.style.width = el.dataset.w + '%'; }, 120 + i * 55);
  });
})();

/* ═══════ Charts ═══════ */
(function () {
  if (!window.Chart) return;
  var C = window.CoK;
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
      backgroundColor: C.primary, maxBarThickness: 52, order: 2,
      yAxisID: 'y'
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
      backgroundColor: C.primary, maxBarThickness: 44, order: 2, yAxisID: 'y'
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
  var mapped = @json($mapped ?? []);
  var fined  = @json($finedEntityIds);
  var mapEl  = document.getElementById('cok-map');

  /* ---------- Compliance mix: the same four bands the map's own
     legend uses, as the one proportion chart on the page. ---------- */
  var mixEl = document.getElementById('cMix');
  if (mixEl && mapped.length) {
    var bands = [
      { label: '85% and above', min: 85, color: C.success },
      { label: '70 to 84%',     min: 70, color: '#8BC34A' },
      { label: '50 to 69%',     min: 50, color: C.warning },
      { label: 'Below 50%',     min: -1, color: C.danger }
    ];
    var mixCounts = bands.map(function () { return 0; });
    mapped.forEach(function (p) {
      var pct = parseFloat(p.compliance) || 0;
      for (var i = 0; i < bands.length; i++) {
        if (pct >= bands[i].min) { mixCounts[i]++; break; }
      }
    });
    new Chart(mixEl, {
      type: 'doughnut',
      data: {
        labels: bands.map(function (b) { return b.label; }),
        datasets: [{ data: mixCounts, backgroundColor: bands.map(function (b) { return b.color; }) }]
      },
      options: {
        maintainAspectRatio: false,
        animation: { duration: 800, easing: 'easeOutQuart' },
        plugins: { legend: { position: 'right', labels: { boxWidth: 10, font: { size: 10.5 } } } }
      }
    });
  }

  if (window.L && mapEl && mapped.length) {
    var map = L.map('cok-map', { scrollWheelZoom: false });

    if (window.CoK.addBasemaps) window.CoK.addBasemaps(map, 'Gray');

    var bounds = [];

    mapped.forEach(function (p) {
      var lat = parseFloat(p.latitude), lng = parseFloat(p.longitude);
      if (isNaN(lat) || isNaN(lng)) return;

      var pct = parseFloat(p.compliance) || 0;
      var hasFine = fined.indexOf(p.entity_id) !== -1;

      L.circleMarker([lat, lng], {
        radius: hasFine ? 10 : 8,
        weight: hasFine ? 3.5 : 2,
        color: hasFine ? '#D4AF37' : '#fff',
        fillColor: bandColour(pct), fillOpacity: .92
      })
      .bindPopup(
        '<b>' + p.name + '</b>' +
        (p.sector ? p.sector + ', ' : '') + (p.district || '') + '<br>' +
        'Compliance: <strong>' + pct.toFixed(1) + '%</strong><br>' +
        'Inspected ' + p.inspection_date +
        (hasFine ? '<br><strong style="color:#B8860B">Fine outstanding</strong>' : '') +
        '<br><a href="/inspect/inspections/' + p.inspection_id + '">Open report</a>'
      )
      .addTo(map);

      bounds.push([lat, lng]);
    });

    if (bounds.length === 1) map.setView(bounds[0], 15);
    else if (bounds.length) map.fitBounds(bounds, { padding: [40, 40] });
    else map.setView([-1.9441, 30.0619], 12);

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

    document.getElementById('map-recentre')?.addEventListener('click', function () {
      if (bounds.length === 1) map.setView(bounds[0], 15);
      else if (bounds.length) map.fitBounds(bounds, { padding: [40, 40] });
    });
  }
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

  var homeParent = null, homeNext = null, openCanvas = null, openKey = null;

  function resizeOpenChart() {
    var chart = openKey && window.__charts ? window.__charts[openKey] : null;
    if (chart) chart.resize();
  }

  function open(btn) {
    var key    = btn.dataset.chart;
    var canvas = document.getElementById(key);
    var chart  = window.__charts && window.__charts[key];
    if (!canvas || !chart) return;

    openCanvas = canvas;
    openKey    = key;
    homeParent = canvas.parentElement;
    homeNext   = canvas.nextSibling;

    title.textContent = btn.dataset.title || '';
    body.appendChild(canvas);
    modal.classList.add('on');
    document.documentElement.style.overflow = 'hidden';
    resizeOpenChart();
  }

  function dismiss() {
    if (!openCanvas) return;
    if (homeNext) homeParent.insertBefore(openCanvas, homeNext);
    else homeParent.appendChild(openCanvas);
    modal.classList.remove('on');
    document.documentElement.style.overflow = '';
    resizeOpenChart();
    openCanvas = null;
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
<style>
  /* ═══════ Bare page ═══════
     This dashboard IS the one screen - the shared app chrome is
     compacted to a thin bar (the menu toggle still opens the real
     sidebar, so nothing is actually unreachable) rather than forking
     a whole second layout file for one page. --topbar-h drives the
     sidebar's own offset too, so lowering it here keeps both in step. */
  body{--topbar-h:40px}
  .topbar{padding:0 14px;box-shadow:none;border-bottom:1px solid var(--border)}
  .topbar .brand p{display:none}
  .topbar .brand h1{font-size:14px}
  .topbar .mark,.topbar .mark-img{width:24px;height:24px}
  .menu-toggle .lbl{display:none}
  .tb-right .who,.tb-right .tb-box,.tb-right a.tb-btn{display:none}
  /* overflow-y:auto rather than hidden - the sizing below is tuned to
     need no scrollbar on a normal desktop screen, but a scrollbar
     that only sometimes appears beats data silently clipped away on
     a shorter one. */
  .content{padding:10px 16px;height:calc(100vh - var(--topbar-h));overflow-y:auto}


  /* ═══════ Cards ═══════ */
  .card{position:relative;background:var(--white);padding:22px 24px;margin:0 0 18px;
        box-shadow:var(--shadow-sm)}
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
  .donut-centre{position:absolute;inset:0;display:flex;flex-direction:column;
                align-items:center;justify-content:center;pointer-events:none;padding-bottom:38px}
  .donut-centre b{font-family:var(--f-head);font-size:32px;font-weight:800;color:var(--primary);line-height:1}
  .donut-centre span{font-family:var(--f-head);font-size:10px;font-weight:600;letter-spacing:1px;
                     text-transform:uppercase;color:var(--tertiary);margin-top:3px}

  /* ═══════ Full view ═══════ */
  .chart-expand{position:absolute;top:0;right:0;z-index:5;width:28px;height:28px;
                display:flex;align-items:center;justify-content:center;
                border:1px solid var(--border);background:var(--white);color:var(--tertiary);
                cursor:pointer;font-size:14px;line-height:1;transition:all .15s}
  .chart-expand:hover{border-color:var(--primary);color:var(--primary);background:var(--canvas)}

  .chart-modal{display:none;position:fixed;inset:0;z-index:600;background:rgba(20,24,28,.6);
               padding:5vh 4vw}
  .chart-modal.on{display:flex;align-items:center;justify-content:center}
  .chart-modal-card{background:var(--white);width:100%;max-width:1040px;height:80vh;
                     display:flex;flex-direction:column;box-shadow:var(--shadow)}
  .chart-modal-head{display:flex;align-items:center;justify-content:space-between;gap:14px;
                     padding:16px 22px;border-bottom:1px solid var(--border)}
  .chart-modal-head span{font-family:var(--f-head);font-size:16px;font-weight:700;color:var(--ink)}
  .chart-modal-head button{border:0;background:none;font-size:26px;line-height:1;
                            color:var(--tertiary);cursor:pointer;padding:0 4px}
  .chart-modal-head button:hover{color:var(--danger)}
  .chart-modal-body{flex:1;position:relative;padding:22px;min-height:0}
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
  .ops-grid{display:flex;flex-direction:column;gap:14px}
  .ops-left,.ops-lower,.ops-mapcol,.ops-right{display:flex;flex-direction:column;gap:14px;min-width:0}
  .ops-indicators{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(140px,1fr))}
  .ops-mapfoot{display:grid;gap:14px;grid-template-columns:1fr}

  .ops-count{display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center}
  .ops-count b{font-family:var(--f-head);font-size:34px;font-weight:800;color:var(--ink);line-height:1}
  .ops-count span{display:block;font-family:var(--f-head);font-size:10px;font-weight:600;letter-spacing:.8px;
                  text-transform:uppercase;color:var(--tertiary);margin-top:6px}

  .geo-card,.risk-card{display:flex;flex-direction:column}
  .geo-card .chart-box{flex:1;min-height:220px}
  .ops-mix .chart-box{height:220px}
  .risk-card .row, .risk-card .rowlink{flex-shrink:0}

  @media(min-width:900px){
    .ops-grid{flex-direction:row;align-items:stretch;
              height:calc(100vh - var(--topbar-h) - 20px);min-height:480px}
    .ops-left{flex:0 0 67.5%;max-width:67.5%}
    .ops-right{flex:1;min-width:260px}
    .ops-indicators{flex:0 0 auto}
    .ops-lower{flex-direction:row;align-items:stretch;flex:1;min-height:0}
    .ops-lower .geo-card{flex:0 0 25%;max-width:25%}
    .geo-card,.geo-card .chart-box,.ops-mapcol{min-height:0}
    .ops-mapcol{flex:1}
    .map-card{display:flex;flex-direction:column;flex:0 0 60%;min-height:0}
    .map-card .map-wrap{flex:1;min-height:0}
    .map-card .map-wrap #cok-map{height:100%}
    .ops-mapfoot{grid-template-columns:69.5fr 30.5fr;flex:1;min-height:0}
    .ops-mapfoot .card{overflow-y:auto;min-height:0}
    .ops-mix{flex:24.5}
    .ops-trend{flex:27.3}
    .risk-card{flex:48.2;overflow-y:auto;min-height:0}
  }

  /* ═══════ Map ═══════ */
  .map-wrap{position:relative}
  #cok-map{height:430px;width:100%;background:var(--canvas)}
  .legend{display:flex;gap:18px;flex-wrap:wrap;margin-top:16px;font-family:var(--f-head);
          font-size:11.5px;font-weight:600;color:var(--body-text)}
  .legend i{display:inline-block;width:12px;height:12px;margin-right:7px;vertical-align:-1px;border-radius:50%}

  /* The map's own full-view trigger sits as a normal action next to
     Recentre, in the card's own header - not pinned to a corner the
     way a chart's button is, since this header already holds more
     than one button. */
  .map-actions{display:flex;align-items:center;gap:8px;flex-shrink:0}
  .map-actions .chart-expand{position:static;width:auto;height:32px;padding:0 12px;font-size:16px}
  .chart-modal-body #cok-map{height:100%}

  /* ═══════ Rows ═══════ */
  .row{display:flex;align-items:center;gap:14px;padding:11px 0;border-top:1px solid var(--border)}
  .row:first-of-type{border-top:0}
  .rowlink{text-decoration:none;color:inherit;transition:background .15s}
  .rowlink:hover{background:var(--canvas)}
  .nm{flex:0 0 210px;font-size:13.5px;color:var(--ink)}
  .nm small{display:block;font-size:11px;color:var(--tertiary);margin-top:2px}
  .track{flex:1;height:8px;background:var(--border);overflow:hidden}
  .fill{height:100%;width:0;transition:width .6s ease}
  .fill.good{background:var(--success)} .fill.fair{background:#8BC34A}
  .fill.weak{background:var(--warning)} .fill.poor{background:var(--danger)} .fill.na{background:var(--tertiary)}
  .v{flex:0 0 76px;text-align:right;font-family:var(--f-head);font-size:13px;font-weight:700;color:var(--ink)}

  tr.chosen{background:#EAF6FC}
  tr.late td{background:#FDECEA}
  .mini{font-size:11.5px;color:var(--tertiary)}

  .pill{display:inline-block;padding:3px 11px;font-family:var(--f-head);font-size:11px;
        font-weight:600;letter-spacing:.4px}
  .pill.good{background:#E8F5E9;color:#2E7D32} .pill.fair{background:#F1F8E9;color:#558B2F}
  .pill.weak{background:#FFF3E0;color:#E65100} .pill.poor{background:#FDECEA;color:#C62828}
  .pill.na{background:var(--canvas);color:var(--tertiary)}

  @media(max-width:699px){
    .card{padding:18px 16px}
    .chart-box{height:230px}
    .nm{flex-basis:130px}
    .chart-modal{padding:0}
    .chart-modal-card{max-width:none;height:100vh}
  }

  @media print{.chart-expand,.chart-modal{display:none!important}}
</style>
@endpush
