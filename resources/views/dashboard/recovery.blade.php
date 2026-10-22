@extends('layouts.app')
@section('title', 'Fine Recovery')

@section('content')

@if($empty)

<div class="page-head">
  <div>
    <h2>IDMS Fine recovery</h2>
  </div>
  <div class="head-actions">
    <a href="{{ route('fine.index') }}" class="btn btn-success">Fine Register</a>
  </div>
</div>
<section><div class="empty"><b>No fines recorded yet</b>
  <span>They will appear here once inspectors propose them and a Senior or Chief Inspector confirms.</span></div></section>

@else

@php
  $money  = fn ($n) => number_format((float) $n, 0);
  $active = collect($filters)->filter()->count();

  $statusLabels = [
    \App\Models\Fine::CONFIRMED => 'Unpaid',
    \App\Models\Fine::PART_PAID => 'Part paid',
    \App\Models\Fine::PAID      => 'Paid',
  ];
@endphp

{{-- ══════════ Filter bar ══════════ --}}
<form method="get" class="fbar" id="fpanel"
      data-sector="{{ $filters['sector'] ?? '' }}" data-cell="{{ $filters['cell'] ?? '' }}">
  <div class="fb-id">
    <span class="fb-crumb">{{ $role }}</span>
    <span class="fb-name">IDMS Fine recovery</span>
    <span class="fb-scope">
      {{ $district ?: 'All districts' }}@if($sector) &middot; {{ $sector }}@endif
    </span>
  </div>

  <div class="fb-fields">

    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district" {{ $cityWide ? '' : 'disabled' }}>
        @if($cityWide)
          <option value="">All districts</option>
          @foreach(array_keys(config('kigali')) as $d)
            <option value="{{ $d }}" @selected(($filters['district'] ?? '') === $d)>{{ $d }}</option>
          @endforeach
        @else
          <option>{{ $district }}</option>
        @endif
      </select>
    </div>

    <div class="fb-group">
      <label for="sector">Sector</label>
      {{-- A Sector Revenue Officer's own sector, same lock the
           District field already uses for a district-bound account -
           the cascading script still rebuilds this list on load, but
           data-sector (see the form tag above) keeps this one option
           selected, and disabled keeps it the only one that can be. --}}
      <select name="sector" id="sector" {{ $sectorLocked ? 'disabled' : '' }}>
        @if($sectorLocked)
          <option>{{ $sector }}</option>
        @else
          <option value="">All sectors</option>
        @endif
      </select>
    </div>

    <div class="fb-group">
      <label for="cell">Cell</label>
      <select name="cell" id="cell"><option value="">All cells</option></select>
    </div>

    <div class="fb-group">
      <label for="status">Status</label>
      <select name="status" id="status">
        <option value="">All statuses</option>
        @foreach($statusLabels as $value => $label)
          <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group date-field">
      <label for="date-btn">Time</label>
      <button type="button" class="date-btn" id="date-btn" aria-expanded="false">
        <span>{{ $periodLabel }}</span><i>&#9662;</i>
      </button>

      <div class="date-pop" id="date-pop">
        <div class="dp-list">
          <button type="button" class="dp-item {{ blank($filters['period'] ?? null) ? 'on' : '' }}"
                  data-period="">All time</button>
          @foreach($periodOptions as $group => $opts)
            <div class="dp-group">{{ $group }}</div>
            @foreach($opts as $k => $label)
              <button type="button" class="dp-item {{ ($filters['period'] ?? '') === $k ? 'on' : '' }}"
                      data-period="{{ $k }}">{{ $label }}</button>
            @endforeach
          @endforeach
        </div>
        <div class="dp-custom">
          <div class="dp-group">Custom range</div>
          <div class="dp-row">
            <label for="from">From</label>
            <input type="date" name="from" id="from" max="{{ date('Y-m-d') }}" value="{{ $filters['from'] ?? '' }}">
          </div>
          <div class="dp-row">
            <label for="to">To</label>
            <input type="date" name="to" id="to" max="{{ date('Y-m-d') }}" value="{{ $filters['to'] ?? '' }}">
          </div>
          <button type="button" class="btn btn-primary btn-sm dp-apply" id="date-apply">Apply range</button>
        </div>
      </div>
      <input type="hidden" name="period" id="period" value="{{ $filters['period'] ?? '' }}">
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('dashboard') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('fine.index') }}" class="btn btn-success btn-sm">Fine Register</a>
    </div>

    <noscript>
      <div class="fb-group fb-end">
        <label>&nbsp;</label>
        <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
      </div>
    </noscript>
  </div>
</form>

{{-- ══════════ Stat cards + charts ══════════ --}}
<div class="recovery-grid">

  {{-- Five figures, one escalation: blue is the baseline nobody disputes,
       green is resolved, grey is a subtotal (not a state of its own -
       it is pending plus overdue, so it never competes with either),
       amber is early and still fine, red is the one that needs a visit.
       Each opens the Fine Register already scoped to exactly the rows
       it totals - see DashboardController::recovery()'s $cardLink. --}}
  @php
    $pct = fn ($n) => number_format((float) $n, 2) . '%';
  @endphp

  <div class="recovery-stats">
    <a href="{{ $links['recoverable'] }}" class="stat-card base">
      <div class="stat-ic">&#8721;</div>
      <div class="stat-body">
        <span>Total Fine</span>
        <div class="stat-figure"><b>{{ $money($stats['total']) }}</b><small class="stat-unit">RWF</small></div>
      </div>
    </a>

    <a href="{{ $links['paid'] }}" class="stat-card good">
      <div class="stat-ic">&#10003;</div>
      <div class="stat-body">
        <span>Total paid fine</span>
        <div class="stat-figure">
          <b>{{ $money($stats['paid']) }}</b><small class="stat-unit">RWF</small>
          <i class="stat-pct">{{ $pct($stats['paidPct']) }}</i>
        </div>
      </div>
    </a>

    <a href="{{ $links['unpaid'] }}" class="stat-card neutral">
      <div class="stat-ic">&#8776;</div>
      <div class="stat-body">
        <span>Total outstanding fine</span>
        <div class="stat-figure">
          <b>{{ $money($stats['unpaid']) }}</b><small class="stat-unit">RWF</small>
          <i class="stat-pct">{{ $pct($stats['unpaidPct']) }}</i>
        </div>
      </div>
    </a>

    <a href="{{ $links['pending'] }}" class="stat-card warn">
      <div class="stat-ic">&#9201;</div>
      <div class="stat-body">
        <span>Pending</span>
        <div class="stat-figure">
          <b>{{ $money($stats['pending']) }}</b><small class="stat-unit">RWF</small>
          <i class="stat-pct">{{ $pct($stats['pendingPct']) }}</i>
        </div>
      </div>
    </a>

    <a href="{{ $links['overdue'] }}" class="stat-card poor">
      <div class="stat-ic">&#9888;</div>
      <div class="stat-body">
        <span>Overdue</span>
        <div class="stat-figure">
          <b>{{ $money($stats['overdue']) }}</b><small class="stat-unit">RWF</small>
          <i class="stat-pct">{{ $pct($stats['overduePct']) }}</i>
        </div>
      </div>
    </a>
  </div>

  <div class="recovery-charts">
    <section class="card" id="card-location">
      <div class="card-head">
        <div>
          <h3>Recovery rate</h3>
        </div>
        <div class="seg" id="seg-location">
          <button type="button" class="seg-item on" data-value="primary">{{ $primaryLabel }}</button>
          <button type="button" class="seg-item" data-value="secondary">{{ $secondaryLabel }}</button>
        </div>
      </div>
      <div class="chart-box" id="locationBox">
        <button type="button" class="chart-expand" data-chart="cLocation"
                data-title="Recovery rate" aria-label="Full view">&#10530;</button>
        <canvas id="cLocation"></canvas>
      </div>
    </section>

    <section class="card card-collapsible" id="card-time">
      <button type="button" class="chart-hide" id="hide-time" aria-expanded="true" aria-label="Hide this chart" title="Hide this chart">
        <span aria-hidden="true">&minus;</span>
      </button>
      <div class="card-head" id="time-head">
        <div>
          <h3>Fine over time</h3>
        </div>
        <div class="card-head-actions">
          <select id="time-year" class="time-year" aria-label="Year">
            <option value="">All years</option>
            @foreach($yearOptions as $y)
              <option value="{{ $y }}">{{ $y }}</option>
            @endforeach
          </select>
          <div class="seg" id="seg-time">
            <button type="button" class="seg-item on" data-value="month">Monthly</button>
            <button type="button" class="seg-item" data-value="year">Yearly</button>
          </div>
        </div>
      </div>
      <div class="chart-box" id="timeBox">
        <button type="button" class="chart-expand" data-chart="cTime"
                data-title="Fine over time" aria-label="Full view">&#10530;</button>
        <canvas id="cTime"></canvas>
      </div>
    </section>
  </div>
</div>

@if($dueSoon->count())
<section>
  <h3>Due within a fortnight</h3>
  <div class="desc">Worth a reminder before they fall overdue</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Reference</th><th>Premises</th><th>Due</th>
                 <th style="text-align:right">Outstanding</th><th></th></tr></thead>
      <tbody>
        @foreach($dueSoon as $f)
          <tr>
            <td><strong>{{ $f->reference }}</strong></td>
            <td>{{ $f->entity->name }}</td>
            <td style="font-size:12.5px">{{ $f->due_date->format('j M Y') }}
              <span class="mini">in {{ now()->diffInDays($f->due_date) }} days</span></td>
            <td class="num">{{ number_format($f->outstanding()) }}</td>
            <td class="num"><a href="{{ route('fine.show', $f) }}" class="btn btn-ghost btn-sm">Open</a></td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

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

@endif

@endsection

@if(! $empty)
@push('scripts')
<script>
(function () {
  if (!window.Chart) return;
  var C = window.CoK;

  var locationPrimary       = @json($locationPrimary);
  var locationSecondary     = @json($locationSecondary);
  var locationPrimaryUrls   = @json($locationPrimaryUrls);
  var locationSecondaryUrls = @json($locationSecondaryUrls);
  var monthly        = @json($monthly);
  var yearly         = @json($yearly);
  var monthlyByYear  = @json($monthlyByYear);

  window.__charts = window.__charts || {};

  /* Clicking a bar opens the Fine Register already scoped to it - the
     link is built server-side so the rest of the dashboard's own scope
     (district/sector/time/status) rides along unchanged. Both series
     share one category axis, so either segment of a stack resolves to
     the same location/period. */
  function clickThrough(chart, urls) {
    return function (evt) {
      var hit = chart.getElementsAtEventForMode(evt, 'nearest', { intersect: true }, true);
      if (hit.length && urls[hit[0].index]) window.location = urls[hit[0].index];
    };
  }

  /* Two series, one job each: Collected is resolved, Unpaid is still
     owed - the same pairing the stat cards use, so a colour never
     means something different from one part of the dashboard to
     another. A stacked bar's two segments sum to the period or
     location's own confirmed total, so the part-to-whole reads
     directly off the bar. */
  var PAID_COLOR   = C.success;
  var UNPAID_COLOR = C.warning;

  /* ---- Collection by location: one canvas, the active segment swapped in ---- */
  var locEl  = document.getElementById('cLocation');
  var locBox = document.getElementById('locationBox');
  if (locEl) {
    var locSets = { primary: locationPrimary, secondary: locationSecondary };
    var locUrls = { primary: locationPrimaryUrls, secondary: locationSecondaryUrls };

    /* A sector or cell list can run to 30+ rows - a fixed-height box
       would either crush every bar down to a sliver or quietly clip
       the rest. The box grows with the row count instead, here and
       again on every toggle, so all of them stay a readable thickness. */
    function sizeLocBox(rows) {
      var rowH = Math.max(220, rows.length * 26 + 70);

      /* Lines the Fine rate card's own bottom edge up with the last
         stat card (Overdue) when there's room, so the two columns
         read as one balanced block instead of one trailing off past
         the other. A dense sector/cell list still wins via the
         max() above, so bars never get crushed to force the match. */
      var statsEl = document.querySelector('.recovery-stats');
      var card    = document.getElementById('card-location');
      var head    = card ? card.querySelector('.card-head') : null;
      if (statsEl && card && head && window.innerWidth > 900) {
        var cardStyle = getComputedStyle(card);
        var headStyle = getComputedStyle(head);
        var headSpace = head.getBoundingClientRect().height + parseFloat(headStyle.marginBottom);
        var cardPad   = parseFloat(cardStyle.paddingTop) + parseFloat(cardStyle.paddingBottom);
        var target    = statsEl.getBoundingClientRect().height - headSpace - cardPad;
        rowH = Math.max(rowH, target);
      }
      locBox.style.height = rowH + 'px';
    }
    sizeLocBox(locSets.primary);
    window.addEventListener('resize', function () { sizeLocBox(locSets[document.querySelector('#seg-location .seg-item.on').dataset.value]); });

    var locChart = new Chart(locEl, {
      type: 'bar',
      data: {
        labels: locSets.primary.map(function (r) { return r.label; }),
        datasets: [
          { label: 'Collected', data: locSets.primary.map(function (r) { return r.collected; }),
            backgroundColor: PAID_COLOR, stack: 'total', maxBarThickness: 16, barPercentage: 0.5, categoryPercentage: 0.8 },
          { label: 'Unpaid', data: locSets.primary.map(function (r) { return r.unpaid; }),
            backgroundColor: UNPAID_COLOR, stack: 'total', maxBarThickness: 16, barPercentage: 0.5, categoryPercentage: 0.8 }
        ]
      },
      options: {
        indexAxis: 'y', maintainAspectRatio: false,
        animation: { duration: 600, easing: 'easeOutQuart' },
        plugins: {
          legend: { position: 'bottom' },
          tooltip: { callbacks: {
            label: function (ctx) { return ' ' + ctx.dataset.label + ': RWF ' + Math.round(ctx.parsed.x).toLocaleString('en-US'); },
            afterLabel: function (ctx) {
              var rows = locSets[document.querySelector('#seg-location .seg-item.on').dataset.value];
              var r = rows[ctx.dataIndex];
              return r.count + ' ' + (r.count === 1 ? 'fine' : 'fines') + ' in total';
            },
            footer: function () { return 'Click to open in the Fine Register'; }
          } }
        },
        scales: {
          x: { stacked: true, beginAtZero: true, grid: { color: C.grid },
               ticks: { callback: function (v) { return (v / 1000) + 'k'; } } },
          y: { stacked: true, grid: { display: false } }
        }
      }
    });
    window.__charts.cLocation = locChart;
    locEl.style.cursor = 'pointer';
    locEl.onclick = clickThrough(locChart, locUrls.primary);

    document.querySelectorAll('#seg-location .seg-item').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('#seg-location .seg-item').forEach(function (b) { b.classList.remove('on'); });
        btn.classList.add('on');
        var rows = locSets[btn.dataset.value];
        sizeLocBox(rows);
        locChart.data.labels = rows.map(function (r) { return r.label; });
        locChart.data.datasets[0].data = rows.map(function (r) { return r.collected; });
        locChart.data.datasets[1].data = rows.map(function (r) { return r.unpaid; });
        locChart.resize();
        locChart.update();
        locEl.onclick = clickThrough(locChart, locUrls[btn.dataset.value]);
      });
    });
  }

  /* ---- Collection over time: the same stacked story, one bar per
     month or year rather than per location - each bar is everything
     confirmed that period, split by what has since been paid. The
     year picker only has a say over the monthly view - the yearly
     view already is every year, and narrowing it to one defeats it. ---- */
  var timeEl   = document.getElementById('cTime');
  var yearSel  = document.getElementById('time-year');
  if (timeEl) {
    function timeRows() {
      var unit = document.querySelector('#seg-time .seg-item.on').dataset.value;
      if (unit === 'year') return yearly;
      var y = yearSel.value;
      return y ? (monthlyByYear[y] || []) : monthly;
    }

    var timeChart = new Chart(timeEl, {
      type: 'bar',
      data: {
        labels: timeRows().map(function (r) { return r.label; }),
        datasets: [
          { label: 'Collected', data: timeRows().map(function (r) { return r.collected; }),
            backgroundColor: PAID_COLOR, stack: 'total', maxBarThickness: 40, borderRadius: 2 },
          { label: 'Unpaid', data: timeRows().map(function (r) { return r.unpaid; }),
            backgroundColor: UNPAID_COLOR, stack: 'total', maxBarThickness: 40, borderRadius: 2 }
        ]
      },
      options: {
        maintainAspectRatio: false,
        animation: { duration: 600, easing: 'easeOutQuart' },
        plugins: {
          legend: { position: 'bottom' },
          tooltip: { callbacks: {
            label: function (ctx) { return ' ' + ctx.dataset.label + ': RWF ' + Math.round(ctx.parsed.y).toLocaleString('en-US'); }
          } }
        },
        scales: {
          y: { stacked: true, beginAtZero: true, grid: { color: C.grid },
               ticks: { callback: function (v) { return (v / 1000) + 'k'; } } },
          x: { stacked: true, grid: { display: false } }
        }
      }
    });
    window.__charts.cTime = timeChart;

    function renderTime() {
      var rows = timeRows();
      timeChart.data.labels = rows.map(function (r) { return r.label; });
      timeChart.data.datasets[0].data = rows.map(function (r) { return r.collected; });
      timeChart.data.datasets[1].data = rows.map(function (r) { return r.unpaid; });
      timeChart.update();
    }

    document.querySelectorAll('#seg-time .seg-item').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('#seg-time .seg-item').forEach(function (b) { b.classList.remove('on'); });
        btn.classList.add('on');
        yearSel.disabled = btn.dataset.value === 'year';
        renderTime();
      });
    });

    yearSel.addEventListener('change', renderTime);
  }
})();

/* ═══════ Hide/show the time chart ═══════
   A per-browser convenience, not application state - it is only ever
   read back on this same machine, so a plain localStorage flag is
   enough and nothing needs to round-trip through the server. */
(function () {
  var card = document.getElementById('card-time');
  var btn  = document.getElementById('hide-time');
  var box  = document.getElementById('timeBox');
  var head = document.getElementById('time-head');
  if (!card || !btn || !box || !head) return;

  var KEY = 'recovery.timeChart.hidden';

  function apply(hidden) {
    box.hidden = hidden;
    head.hidden = hidden;
    btn.setAttribute('aria-expanded', String(! hidden));
    btn.firstElementChild.textContent = hidden ? '+' : '−';
    btn.setAttribute('aria-label', hidden ? 'Show the Fine over time chart' : 'Hide this chart');
    btn.title = hidden ? 'Show chart' : 'Hide chart';
    card.classList.toggle('collapsed', hidden);
  }

  var stored = false;
  try { stored = window.localStorage.getItem(KEY) === '1'; } catch (e) {}
  apply(stored);

  btn.addEventListener('click', function () {
    var hidden = ! box.hidden;
    apply(hidden);
    try { window.localStorage.setItem(KEY, hidden ? '1' : '0'); } catch (e) {}
  });
})();

/* ═══════ Full view ═══════ */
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

    /* The modal body is always given an explicit size (Chart.js has
       nothing to size a maintainAspectRatio:false canvas against
       otherwise) - tall enough for every row a location chart holds,
       or wide enough for every bar a many-year time chart holds, so
       nothing is thinned out or quietly clipped. The card around it
       scrolls once that exceeds the window. */
    var n = (chart.data.labels || []).length;
    if (key === 'cLocation') {
      body.style.height   = Math.max(420, n * 30 + 80) + 'px';
      body.style.minWidth = '';
    } else {
      body.style.height   = '480px';
      body.style.minWidth = Math.max(640, n * 46) + 'px';
    }

    body.appendChild(canvas);
    modal.classList.add('on');
    document.documentElement.style.overflow = 'hidden';

    /* Resizing in the same tick as the display change measures the
       modal before the browser has actually laid it out, so Chart.js
       redraws at the old (small) size and the result looks soft once
       the frame stretches to fill the real one. Two animation frames
       - one for the display change to take effect, one for the resize
       itself - is the reliable way to wait for that layout. */
    requestAnimationFrame(function () {
      requestAnimationFrame(resizeOpenChart);
    });
  }

  function dismiss() {
    if (!openCanvas) return;
    if (homeNext) homeParent.insertBefore(openCanvas, homeNext);
    else homeParent.appendChild(openCanvas);
    modal.classList.remove('on');
    document.documentElement.style.overflow = '';
    body.style.height = '';
    body.style.minWidth = '';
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

  window.addEventListener('resize', function () {
    if (modal.classList.contains('on')) resizeOpenChart();
  });
})();
</script>
@endpush
@endif

@push('styles')
<style>
  /* ═══════ Cards and charts — not part of the global layout styles,
     so a page that uses them (as the executive dashboard does) must
     carry its own copy. ═══════ */
  .card{position:relative;background:var(--white);padding:22px 24px;margin:0 0 18px;
        box-shadow:var(--shadow-sm)}
  .card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;
             flex-wrap:wrap;margin-bottom:16px}
  .card-head h3{margin-bottom:2px}
  .card-head .desc{margin-bottom:0;max-width:62ch}
  .chart-box{position:relative;height:260px}

  .chart-expand{position:absolute;top:0;right:0;z-index:5;width:28px;height:28px;
                display:flex;align-items:center;justify-content:center;
                border:1px solid var(--border);background:var(--white);color:var(--tertiary);
                cursor:pointer;font-size:14px;line-height:1;transition:all .15s}
  .chart-expand:hover{border-color:var(--primary);color:var(--primary);background:var(--canvas)}

  .chart-modal{display:none;position:fixed;inset:0;z-index:600;background:rgba(20,24,28,.6);
               padding:5vh 4vw}
  .chart-modal.on{display:flex;align-items:center;justify-content:center}
  /* max-height + its own scroll, not a fixed height - a chart with
     many categories (35 sectors, several years of months) is let to
     be its full, legible size and the FRAME scrolls around it, rather
     than every chart being squeezed to fit one fixed box regardless
     of how much it actually holds. */
  .chart-modal-card{background:var(--white);width:100%;max-width:1200px;max-height:88vh;
                     display:flex;flex-direction:column;overflow:auto;box-shadow:var(--shadow)}
  .chart-modal-head{position:sticky;top:0;z-index:2;display:flex;align-items:center;
                     justify-content:space-between;gap:14px;padding:16px 22px;
                     background:var(--white);border-bottom:1px solid var(--border)}
  .chart-modal-head span{font-family:var(--f-head);font-size:16px;font-weight:700;color:var(--ink)}
  .chart-modal-head button{border:0;background:none;font-size:26px;line-height:1;
                            color:var(--tertiary);cursor:pointer;padding:0 4px}
  .chart-modal-head button:hover{color:var(--danger)}
  .chart-modal-body{position:relative;padding:22px;flex-shrink:0}
  .chart-modal-body canvas{max-height:100%}

  @media print{.fbar,.chart-expand,.chart-modal{display:none!important}}

  .recovery-grid{display:grid;grid-template-columns:1fr 1.6fr;gap:18px;margin-bottom:18px;align-items:start}
  @media(max-width:900px){.recovery-grid{grid-template-columns:1fr}}

  /* ═══════ Stat cards — one escalation, read left to right: the
     total nobody disputes, what is resolved, a subtotal, what is
     early, what needs a visit. Each colour appears exactly once, so
     a colour never has to be read against a second card wearing it. ═══════ */
  .recovery-stats{display:flex;flex-direction:column;gap:7px}
  .stat-card{position:relative;display:flex;align-items:center;gap:10px;
             background:var(--white);box-shadow:var(--shadow-sm);padding:9px 14px;
             border-top:3px solid var(--border);transition:all .2s;
             text-decoration:none;color:inherit;cursor:pointer}
  .stat-card:hover{box-shadow:var(--shadow);transform:translateY(-1px)}
  .stat-card:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
  .stat-ic{flex-shrink:0;width:24px;height:24px;display:flex;align-items:center;justify-content:center;
           border-radius:50%;font-size:11px;line-height:1;background:var(--canvas);color:var(--tertiary)}
  .stat-body{flex:1;min-width:0}
  .stat-card.base{border-top-color:var(--primary)}
  .stat-card.base .stat-ic{background:rgba(52,168,219,.12);color:var(--primary)}
  .stat-card.good{border-top-color:var(--success)}
  .stat-card.good .stat-ic{background:rgba(76,175,80,.12);color:var(--success)}
  .stat-card.good .stat-pct{color:var(--success)}
  .stat-card.neutral{border-top-color:var(--tertiary)}
  .stat-card.neutral .stat-ic{background:rgba(205,184,150,.22);color:#8a7a5c}
  .stat-card.neutral .stat-pct{color:#8a7a5c}
  .stat-card.warn{border-top-color:var(--warning)}
  .stat-card.warn .stat-ic{background:rgba(243,156,18,.14);color:var(--warning)}
  .stat-card.warn .stat-pct{color:var(--warning)}
  .stat-card.poor{border-top-color:var(--danger)}
  .stat-card.poor .stat-ic{background:rgba(231,76,60,.12);color:var(--danger)}
  .stat-card.poor .stat-pct{color:var(--danger)}

  .stat-card span{display:block;font-family:var(--f-head);font-size:9.5px;letter-spacing:.8px;
                  text-transform:uppercase;color:var(--tertiary);font-weight:600}
  /* Number and its unit sit together as one figure; the percentage is
     its own badge right beside them, not a second, disconnected number -
     everything the figure needs to be read on its own, in one line. */
  .stat-figure{display:flex;align-items:baseline;flex-wrap:wrap;gap:6px;margin-top:2px}
  .stat-card b{font-family:var(--f-head);font-size:18px;font-weight:800;color:var(--ink);
               line-height:1.15;font-variant-numeric:tabular-nums}
  .stat-unit{font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.4px;
             text-transform:uppercase;color:var(--tertiary);margin-left:-2px}
  .stat-pct{font-style:normal;font-family:var(--f-head);font-size:13px;font-weight:800;
            font-variant-numeric:tabular-nums;margin-left:auto}

  .recovery-charts{display:flex;flex-direction:column;gap:18px}

  /* ═══════ Segmented toggle — a pill, not a row of flat buttons ═══════ */
  .seg{display:flex;flex-shrink:0;background:var(--canvas);padding:3px;border-radius:7px;gap:2px}
  .seg-item{background:transparent;border:0;border-radius:5px;padding:6px 13px;font-family:var(--f-head);
            font-size:10.5px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;
            color:var(--body-text);cursor:pointer;transition:all .15s}
  .seg-item:hover{color:var(--primary)}
  .seg-item.on{background:var(--white);color:var(--primary);box-shadow:0 1px 3px rgb(0 0 0 / 12%)}

  /* #time-head's own display:flex has the same specificity as the
     browser's default [hidden] rule and would otherwise win on source
     order - made explicit here so hiding the chart hides its title,
     description and segmented toggle together with the canvas, down
     to just the one button. */
  #time-head[hidden], #timeBox[hidden]{display:none!important}

  /* The hide/show button sits above everything else in the card, so
     it is the one thing still there once the rest is collapsed away.
     Icon-only - the glyph plus its title/aria-label carry the meaning,
     not a label competing with the chart's own title underneath it. */
  .card-collapsible{padding-top:50px}
  .chart-hide{position:absolute;top:14px;right:16px;z-index:5;width:26px;height:26px;
              display:flex;align-items:center;justify-content:center;
              background:transparent;border:1px solid var(--border);border-radius:50%;
              padding:0;font-size:16px;line-height:1;color:var(--tertiary);
              cursor:pointer;transition:all .15s}
  .chart-hide:hover{border-color:var(--primary);color:var(--primary)}
  #card-time.collapsed{padding:50px 24px 18px}

  .time-year{background:var(--white);border:1px solid var(--border);border-radius:6px;
             padding:7px 10px;font-family:var(--f-head);font-size:11px;font-weight:600;
             color:var(--ink);cursor:pointer}
  .time-year:disabled{opacity:.45;cursor:default}

  .mini{font-size:11.5px;color:var(--tertiary)}
</style>
@endpush
