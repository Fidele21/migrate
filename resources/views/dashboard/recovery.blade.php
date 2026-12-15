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
      {{-- route('dashboard') is this same screen for the four revenue
           roles, who land on it straight from '/'. The Lord Mayor and
           the Vice Mayor reach it at its own address instead - see
           DashboardController::recoveryDesk() - because their own '/'
           answers to the executive view, so "Reset" has to send them
           back there rather than off this page entirely. --}}
      <a href="{{ auth()->user()->isCityMayor() ? route('recovery.desk') : route('dashboard') }}"
         class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('fine.index') }}" class="btn btn-success btn-sm">Fine Register</a>
    </div>

    {{-- The same desk rebuilt on Vue, at its own address. A link
         rather than a redirect while it is being judged: whoever is
         trying it can always come straight back here, and nobody who
         is not trying it has to see it.

         Not offered to the Lord Mayor or the Vice Mayor: recovery.pilot
         answers to the four revenue roles alone (see
         RecoveryPilotController::ROLES), so this would be a link to a
         403 for either of them. See User::isCityMayor(). --}}
    @unless(auth()->user()->isCityMayor())
    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('recovery.pilot') }}" class="btn btn-ghost btn-sm" style="gap:6px">
        New view <span style="font-size:9px;font-weight:700;letter-spacing:.6px;
          text-transform:uppercase;color:var(--primary)">beta</span>
      </a>
    </div>
    @endunless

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
                data-title="Recovery rate" data-controls="seg-location"
                aria-label="Full view">&#10530;</button>
        <canvas id="cLocation"></canvas>
      </div>
    </section>
  </div>
</div>

{{-- ══════════ What is waiting, and the money over time ══════════
     Side by side, and in that order: the queue an officer can clear
     this morning sits to the left of the trend it will eventually
     move. The left card is drawn only for an officer who may actually
     confirm - a Recovery Officer across the city, a District Revenue
     Officer across their own district. Everyone else on this desk (a
     Sector Revenue Officer, and the Assistant Recovery Officer whose
     entries these are) has no confirming right, so there is nothing
     there for them to act on: the card is not drawn, and the trend
     takes the whole row. See FinePayment::mayBeConfirmedBy(). --}}
<div class="chart-row {{ $canConfirmPayment ? '' : 'solo' }}">

@if($canConfirmPayment)
  <section class="card" id="card-awaiting">
    <div class="card-head">
      <h3>Awaiting your confirmation</h3>
    </div>

    @if($awaitingCount)
      {{-- The three figures the bars cannot give on their own: the
           money, how many entries it came in as, and how long the
           oldest has been sitting. Money leads - it is what this
           whole desk is measured on - and the oldest turns red past a
           fortnight, the same threshold the chart's own last band
           marks. --}}
      <div class="awaiting-meta">
        <div>
          <b>{{ $money($awaitingTotal) }} <small>RWF</small></b>
          <span>Awaiting confirmation</span>
        </div>
        <div>
          <b>{{ $awaitingCount }}</b>
          <span>{{ \Illuminate\Support\Str::plural('payment', $awaitingCount) }}
                on {{ $awaitingFines }} {{ \Illuminate\Support\Str::plural('fine', $awaitingFines) }}</span>
        </div>
        <div class="{{ $awaitingOldest > 14 ? 'hot' : '' }}">
          <b>{{ $awaitingOldest }}</b>
          <span>{{ \Illuminate\Support\Str::plural('day', $awaitingOldest) }} &mdash; oldest</span>
        </div>
      </div>

      <div class="awaiting-tools">
        <div class="seg" id="seg-awaiting">
          {{-- District first for a city-wide Recovery Officer, whose
               first question is which districts are sitting on
               unconfirmed money. A district-bound officer is not
               offered it: it could only ever draw the one district
               they are already looking at. --}}
          @if($cityWide)
            <button type="button" class="seg-item on" data-value="district">District</button>
          @endif
          <button type="button" class="seg-item {{ $cityWide ? '' : 'on' }}" data-value="officer">Officer</button>
          <button type="button" class="seg-item" data-value="age">Waiting</button>
        </div>
        <a href="{{ $awaitingUrl }}" class="btn btn-success btn-sm">Review &amp; confirm</a>
      </div>

      <div class="chart-box" id="awaitingBox">
        <button type="button" class="chart-expand" data-chart="cAwaiting"
                data-title="Awaiting your confirmation" data-controls="seg-awaiting"
                aria-label="Full view">&#10530;</button>
        <canvas id="cAwaiting"></canvas>
      </div>
    @else
      <div class="empty" style="padding:30px 26px">
        <b>Nothing waiting</b>
        <span>Every payment recorded
          @if($cityWide) in the city @elseif($district) in {{ $district }} @else in your area @endif
          has been confirmed.</span>
      </div>
      <div style="margin-top:14px">
        <a href="{{ $awaitingUrl }}" class="btn btn-ghost btn-sm">Open the register</a>
      </div>
    @endif
  </section>
@endif
    <section class="card card-collapsible" id="card-time">
      <button type="button" class="chart-hide" id="hide-time" aria-expanded="true" aria-label="Hide this chart" title="Hide this chart">
        <span aria-hidden="true">&minus;</span>
      </button>
      <div class="card-head" id="time-head">
        <div>
          <h3>Fine over time</h3>
        </div>
        <div class="card-head-actions" id="time-tools">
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
                data-title="Fine over time" data-controls="time-tools"
                aria-label="Full view">&#10530;</button>
        <canvas id="cTime"></canvas>
      </div>
    </section>

</div>

{{-- One shared frame. A chart's own canvas is moved into it rather than
     redrawn, so the full view can never disagree with the small one. --}}
<div class="chart-modal" id="chart-modal">
  <div class="chart-modal-card">
    <div class="chart-modal-head">
      <span id="chart-modal-title"></span>
      {{-- Where an expanded chart's own controls go - its segmented
           toggle, and the time chart's year picker. The elements
           themselves are moved here and moved back on close, so the
           listeners already bound to them come along and the full view
           can never drift out of step with the card's own state. --}}
      <div id="chart-modal-tools"></div>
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

  /* Text colours come off the page's own tokens rather than
     window.CoK, whose tertiary is still the pale tan the stylesheet
     deepened years ago for contrast - readable as a border tint, not
     as type. Chart text is type. */
  var INK   = getComputedStyle(document.documentElement).getPropertyValue('--ink').trim() || '#141916';
  var MUTED = getComputedStyle(document.documentElement).getPropertyValue('--tertiary').trim() || '#5b645f';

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
     month or year rather than per location - each bar is every fine
     whose letter went out that period, split by what has since been
     paid. The period a fine lands in is the day its letter was issued
     (Fine::registeredOn()), which is the day the premises was told
     what it owes - not the day the platform confirmed it, which is
     an internal event the owner never saw. The year picker only has a
     say over the monthly view - the yearly view already is every
     year, and narrowing it to one defeats it. ---- */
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
        /* The whole period answers the pointer, not each segment of
           its stack separately - a stacked bar's two halves are one
           period's story, and reading them one hover at a time is
           reading it twice. A period with nothing issued becomes
           hoverable too, which is how the gap gets a label instead of
           being a silence. */
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom' },
          tooltip: {
            /* Both figures, then what they add up to and what share
               of it has actually come in - the one number the stack
               itself only implies. */
            callbacks: {
              label: function (ctx) { return ' ' + ctx.dataset.label + ': RWF ' + Math.round(ctx.parsed.y).toLocaleString('en-US'); },
              footer: function (items) {
                var total = items.reduce(function (n, i) { return n + (i.parsed.y || 0); }, 0);
                if (!total) return 'No letters issued in this period';

                var paid = items.reduce(function (n, i) {
                  return n + (i.dataset.label === 'Collected' ? (i.parsed.y || 0) : 0);
                }, 0);

                return 'Issued: RWF ' + Math.round(total).toLocaleString('en-US')
                     + '  ·  ' + Math.round(100 * paid / total) + '% recovered';
              }
            }
          }
        },
        scales: {
          y: { stacked: true, beginAtZero: true, grid: { color: C.grid },
               ticks: { callback: function (v) { return (v / 1000) + 'k'; } } },
          /* Named, because the axis is not the obvious one: these are
             letter issue dates, not payment dates and not the day the
             platform confirmed anything. */
          x: { stacked: true, grid: { display: false },
               title: { display: true, text: 'Letter issue date', color: MUTED,
                        font: { size: 10, weight: '700' }, padding: { top: 6 } } }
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

  /* ---- Awaiting confirmation ----
     One measure - money sitting unconfirmed - so one series and no
     legend box: the card's own title names it. Horizontal bars,
     because the categories are district and officer names and age
     bands, none of which fits under a vertical tick, and because the
     ranking then reads top to bottom the way a list does.

     Three readings of the same money, one toggle: where it was
     collected (a city-wide officer's first question, and every
     district drawn whether or not it has any), whose entries are
     waiting, and how long they have waited.

     Each bar is labelled with its own figure at the tip, so the chart
     can be read across a room without hovering anything - the one
     thing a presentation needs that a tooltip cannot give. ---- */
  var awEl  = document.getElementById('cAwaiting');
  var awBox = document.getElementById('awaitingBox');
  if (awEl) {
    var awSets = {
      district: @json($awaitingByDistrict),
      officer:  @json($awaitingByOfficer),
      age:      @json($awaitingByAge)
    };

    var awSeg  = document.querySelector('#seg-awaiting .seg-item.on');
    var awFirst = awSeg ? awSeg.dataset.value : 'officer';

    function awRows() {
      var on = document.querySelector('#seg-awaiting .seg-item.on');
      return awSets[on ? on.dataset.value : awFirst] || [];
    }

    /* Amber throughout - the same "waiting on somebody" the Pending
       stat card already wears, so a colour never means something
       different from one part of the dashboard to another. The oldest
       band alone goes red: a fortnight unconfirmed has stopped being a
       queue and become a problem. Never colour alone - every bar
       carries its own name and its own figure, and the band labels say
       which is which. A bar reading nought is drawn in a flat grey:
       there is no money there to call urgent, and a zero wearing the
       same amber as a real figure reads as one at a glance. */
    var AW_COLOR = C.warning;

    function awColors(rows) {
      return rows.map(function (r) {
        if (!r.amount) return C.grid;
        return r.label === 'Over 14 days' ? C.danger : AW_COLOR;
      });
    }

    /* One height, fixed once from whichever of the three breakdowns
       runs longest, and never touched again. Sizing per toggle made
       the card jump - and everything under it with it - every time
       somebody looked at a different cut of the same money, which is
       a page that moves while you read it. Held at the longest set so
       no breakdown is ever the one that gets crushed. */
    var awMaxRows = Math.max(
      awSets.district.length, awSets.officer.length, awSets.age.length, 3
    );
    awBox.style.height = Math.max(190, Math.min(460, awMaxRows * 42 + 54)) + 'px';

    /* Short enough to sit at a bar's tip without colliding with the
       next one: 2.4M, 900k, 0. The tooltip still carries the figure in
       full. */
    function awShort(v) {
      if (v >= 1000000) return (Math.round(v / 100000) / 10) + 'M';
      if (v >= 1000)    return Math.round(v / 1000) + 'k';
      return String(Math.round(v));
    }

    /* Direct labels, drawn rather than pulled in from a plugin CDN -
       Chart.js ships no value labels of its own and this is four lines
       of canvas. Text wears the page's own ink, never the bar's
       colour: the mark beside it already carries that meaning. */

    var awLabels = {
      id: 'awLabels',
      afterDatasetsDraw: function (chart) {
        var ctx  = chart.ctx;
        var bars = chart.getDatasetMeta(0).data;
        var data = chart.data.datasets[0].data;

        ctx.save();
        /* The page's own head face, read off the body rather than
           named here - a canvas does not inherit, so a literal would
           have gone on saying Montserrat after the platform moved to
           Inter and this one chart would have been drawn in a face
           nothing else on the screen uses. */
        ctx.font = '700 11.5px ' + (getComputedStyle(document.body)
                     .getPropertyValue('--f-head').trim() || 'sans-serif');
        ctx.textAlign = 'left';
        ctx.textBaseline = 'middle';

        bars.forEach(function (bar, i) {
          ctx.fillStyle = data[i] ? INK : MUTED;
          ctx.fillText(awShort(data[i]), bar.x + 7, bar.y);
        });

        ctx.restore();
      }
    };

    /* Clicking a district narrows the whole dashboard to it - the
       filter bar at the top of the page already is that scope, so a
       bar click simply sets it rather than inventing a second,
       parallel way of being "in" a district. Only the district
       breakdown can do this: there is no dashboard filter for which
       officer typed a payment, or for how long one has waited, and a
       bar that looks clickable and is not is worse than one that
       plainly is not. */
    var awDistrictUrls = @json($awaitingDistrictUrls);

    function awClickable() {
      var on = document.querySelector('#seg-awaiting .seg-item.on');
      return on && on.dataset.value === 'district';
    }

    /* The whole row, not the bar - matching the hover above, so a
       district with nothing waiting (no bar to aim at) is still one
       you can click into. Scoping to a quiet district is a reasonable
       thing to want; it is the row that is the target, not the ink. */
    awEl.onclick = function (evt) {
      if (!awClickable()) return;
      var hit = awChart.getElementsAtEventForMode(evt, 'index', { intersect: false }, true);
      if (hit.length && awDistrictUrls[hit[0].index]) window.location = awDistrictUrls[hit[0].index];
    };

    var awChart = new Chart(awEl, {
      type: 'bar',
      plugins: [awLabels],
      data: {
        labels: awRows().map(function (r) { return r.label; }),
        datasets: [{
          label: 'Awaiting confirmation',
          data: awRows().map(function (r) { return r.amount; }),
          backgroundColor: awColors(awRows()),
          maxBarThickness: 22, borderRadius: 4,
          barPercentage: 0.62, categoryPercentage: 0.82
        }]
      },
      options: {
        indexAxis: 'y', maintainAspectRatio: false,
        animation: { duration: 600, easing: 'easeOutQuart' },
        /* Room at the right for the tip labels, or the longest bar's
           own figure would be drawn off the edge of the canvas. */
        layout: { padding: { right: 46, top: 2 } },
        /* The whole row answers the pointer, not just the few pixels
           the bar itself occupies - a district with nothing waiting
           draws no bar at all, and would otherwise be the one row
           that could not be hovered. */
        interaction: { mode: 'index', axis: 'y', intersect: false },
        onHover: function (evt, hit) {
          evt.native.target.style.cursor = (awClickable() && hit.length) ? 'pointer' : 'default';
        },
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: {
            title: function (ctx) { return ctx[0].label; },
            label: function (ctx) { return ' RWF ' + Math.round(ctx.parsed.x).toLocaleString('en-US'); },
            afterLabel: function (ctx) {
              var r = awRows()[ctx.dataIndex];
              return r.count
                ? r.count + ' ' + (r.count === 1 ? 'payment' : 'payments') + ' awaiting confirmation'
                : 'Nothing awaiting confirmation';
            },
            footer: function (ctx) {
              if (awClickable()) return 'Click to scope this dashboard to the district';

              return awRows()[ctx[0].dataIndex].count ? 'Confirm these in the Fine Register' : '';
            }
          } }
        },
        scales: {
          /* The axis is the scale, the labels are the figures - so the
             ticks stay sparse and recessive rather than repeating what
             every bar already says at its tip. */
          x: { beginAtZero: true, border: { display: false },
               grid: { color: C.grid, drawTicks: false },
               ticks: { maxTicksLimit: 5, padding: 6, color: MUTED,
                        callback: function (v) { return awShort(v); } } },
          y: { grid: { display: false }, border: { display: false },
               ticks: { padding: 4, font: { size: 11.5, weight: '600' } } }
        }
      }
    });
    window.__charts.cAwaiting = awChart;

    document.querySelectorAll('#seg-awaiting .seg-item').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('#seg-awaiting .seg-item').forEach(function (b) { b.classList.remove('on'); });
        btn.classList.add('on');
        var rows = awRows();
        awChart.data.labels = rows.map(function (r) { return r.label; });
        awChart.data.datasets[0].data = rows.map(function (r) { return r.amount; });
        awChart.data.datasets[0].backgroundColor = awColors(rows);
        awChart.resize();
        awChart.update();
      });
    });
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
  var tools    = document.getElementById('chart-modal-tools');
  var closeBtn = document.getElementById('chart-modal-close');

  var homeParent = null, homeNext = null, openCanvas = null, openKey = null;
  var toolsHomeParent = null, toolsHomeNext = null, openTools = null;

  function resizeOpenChart() {
    var chart = openKey && window.__charts ? window.__charts[openKey] : null;
    if (chart) chart.resize();
  }

  /* The modal body is always given an explicit size (Chart.js has
     nothing to size a maintainAspectRatio:false canvas against
     otherwise) - tall enough for every row a bar-per-category chart
     holds, or wide enough for every bar a many-year time chart holds,
     so nothing is thinned out or quietly clipped. The card around it
     scrolls once that exceeds the window.

     Read off the chart's current labels rather than fixed at open:
     a toggle in the full view swaps three districts for a dozen
     officers, and the frame has to follow it. */
  function sizeBody() {
    var chart = openKey && window.__charts ? window.__charts[openKey] : null;
    if (!chart) return;

    var n = (chart.data.labels || []).length;

    if (openKey === 'cLocation') {
      body.style.height   = Math.max(420, n * 30 + 80) + 'px';
      body.style.minWidth = '';
    } else if (openKey === 'cAwaiting') {
      /* One constant frame, the same choice the card makes - a toggle
         in full view switches the bars, never the size of the window
         they are drawn in. Generous, because this one is read from
         across a room. */
      body.style.height   = '460px';
      body.style.minWidth = '';
    } else {
      body.style.height   = '480px';
      body.style.minWidth = Math.max(640, n * 46) + 'px';
    }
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

    sizeBody();

    body.appendChild(canvas);

    /* The chart's own controls come with it. Moving the elements
       themselves rather than cloning them keeps the listeners that are
       already bound, so switching District/Officer/Waiting in full
       view is the very same toggle - the card behind it cannot end up
       showing one breakdown while the full view shows another. */
    openTools = btn.dataset.controls ? document.getElementById(btn.dataset.controls) : null;
    if (openTools) {
      toolsHomeParent = openTools.parentElement;
      toolsHomeNext   = openTools.nextSibling;
      tools.appendChild(openTools);
    }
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

    if (openTools) {
      if (toolsHomeNext) toolsHomeParent.insertBefore(openTools, toolsHomeNext);
      else toolsHomeParent.appendChild(openTools);
      openTools = null;
    }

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

  /* A toggle pressed in here has already redrawn the chart through
     its own listener; all that is left is the frame around it, which
     the new row count may have changed. One frame's wait, so the
     chart's own update has landed before it is measured. */
  function refit() {
    if (!openKey) return;
    requestAnimationFrame(function () {
      sizeBody();
      resizeOpenChart();
    });
  }

  tools.addEventListener('click', refit);
  /* The year picker answers to change, not to click - choosing one
     swaps twelve months for however many the whole range holds, which
     is a different width. */
  tools.addEventListener('change', refit);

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
  /* The direct child only - a chart's own toggle is moved in here
     beside the title, and its buttons must keep wearing .seg-item
     rather than this 26px borderless close glyph. */
  .chart-modal-head > button{border:0;background:none;font-size:26px;line-height:1;
                            color:var(--tertiary);cursor:pointer;padding:0 4px}
  .chart-modal-head > button:hover{color:var(--danger)}
  /* Pushed up against the close button, so the title keeps the left
     edge and the controls read as belonging to the chart below rather
     than to the heading. */
  #chart-modal-tools{display:flex;align-items:center;gap:10px;margin-left:auto}
  #chart-modal-tools:empty{display:none}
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

  /* ═══════ What is waiting, beside the money over time ═══════
     The queue to the left, the trend to the right, in the same 1:1.6
     proportion the stats/charts row above already uses - so the two
     rows' column edges line up and the page reads as one block. With
     nothing to confirm there is no left card, and the trend takes the
     whole width rather than leaving a hole. ═══════ */
  .chart-row{display:grid;grid-template-columns:1fr 1.6fr;gap:18px;margin-bottom:18px;align-items:start}
  .chart-row.solo{grid-template-columns:1fr}
  @media(max-width:900px){.chart-row{grid-template-columns:1fr}}

  /* The three figures the bars cannot give on their own. Tabular
     figures so they stay aligned as they change, and the label under
     each rather than beside it - the card is the narrow column, and
     three figures on one line have no room to be read sideways. */
  .awaiting-meta{display:flex;flex-wrap:wrap;gap:10px 24px;margin:14px 0 0}
  .awaiting-meta b{display:block;font-family:var(--f-head);font-size:19px;font-weight:800;line-height:1.1;
                   color:var(--ink);font-variant-numeric:tabular-nums}
  .awaiting-meta b small{font-size:10px;font-weight:700;letter-spacing:.4px;
                         text-transform:uppercase;color:var(--tertiary)}
  .awaiting-meta span{display:block;font-family:var(--f-head);font-size:9px;font-weight:600;letter-spacing:.7px;
                      text-transform:uppercase;color:var(--tertiary);margin-top:4px}
  /* Past a fortnight unconfirmed the figure stops being a queue and
     becomes a problem - the same threshold the chart's last band
     marks, wearing the same colour. */
  .awaiting-meta .hot b{color:var(--danger)}

  .awaiting-tools{display:flex;align-items:center;justify-content:space-between;
                  gap:10px;flex-wrap:wrap;margin:16px 0 2px}

  .mini{font-size:11.5px;color:var(--tertiary)}
</style>
@endpush
