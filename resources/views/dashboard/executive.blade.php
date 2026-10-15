@extends('layouts.app')
@section('title', 'Overview')

@section('content')

@php
  $money = fn ($n) => number_format((float) $n, 0);
  $active = collect($filters)->filter()->count();

  /* Every link on this page keeps the scope already chosen and changes
     one thing, so a Mayor can narrow by clicking a bar and widen by
     clicking the chip that names it. */
  $withFilter = fn (array $extra) => route('dashboard', array_filter(
      array_merge($filters, $extra),
      fn ($v) => $v !== null && $v !== ''
  ));

  $liveWithWork = collect($byType)->filter(fn ($t) => $t['premises'] > 0)->values();
  $hasData = $overview['inspections'] > 0;

  /* Built here rather than inside @json(): the directive cannot parse a
     closure carrying an array literal of its own. */
  $typeRows     = $liveWithWork->all();
  $typeUrls     = $liveWithWork->map(fn ($t) => $withFilter(['type' => $t['code']]))->all();
  $districtUrls = collect($districts)->map(fn ($d) => $withFilter(['district' => $d->district]))->all();
  $sectorUrls   = collect($sectors)->map(fn ($s) => $withFilter(['sector' => $s->name]))->all();
  $fineDistrictRows = $fines['byDistrict']
      ->map(fn ($v, $k) => ['district' => $k, 'sum' => $v['sum'], 'count' => $v['count']])
      ->values()->all();
  $fineDistrictUrls = collect($fineDistrictRows)
      ->map(fn ($r) => $r['district'] === 'Not recorded' ? null : $withFilter(['district' => $r['district']]))
      ->all();
  $finedEntityIds = $fines['rows']->pluck('entity_id')->all();
@endphp

{{-- ══════════ Scope bar ══════════ --}}
<form method="get" class="fpanel" id="fpanel">
  <div class="fp-head">
    <div>
      <div class="fp-title">{{ $typeName ?: 'All activities' }}</div>
      <div class="fp-sub">{{ $scopeName }} &middot; {{ $periodLabel }} &middot; {{ $role }}</div>
    </div>
    <div class="fp-head-actions">
      <button type="button" class="fp-toggle" id="fp-toggle" aria-expanded="true">
        <span>Scope</span>
        @if($active)<i class="fp-dot">{{ $active }}</i>@endif
      </button>
    </div>
  </div>

  <div class="fp-body" id="fp-body">
    <div class="fp-grid">

      <div class="fp-field">
        <label for="type">Activity</label>
        <select name="type" id="type">
          <option value="">All activities</option>
          @foreach($liveTypes as $code => $name)
            <option value="{{ $code }}" @selected(($filters['type'] ?? '') === $code)>{{ $name }}</option>
          @endforeach
        </select>
      </div>

      <div class="fp-field">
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

      <div class="fp-field">
        <label for="sector">Sector</label>
        <select name="sector" id="sector"><option value="">All sectors</option></select>
      </div>

      <div class="fp-field">
        <label for="cell">Cell</label>
        <select name="cell" id="cell"><option value="">All cells</option></select>
      </div>

      <div class="fp-field date-field">
        <label>Period</label>
        <button type="button" class="date-btn" id="date-btn" aria-expanded="false">
          <span>{{ $periodLabel }}</span>
          <i>&#9662;</i>
        </button>

        <div class="date-pop" id="date-pop">
          <div class="dp-custom">
            <div class="dp-group">Custom range</div>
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
          </div>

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
        </div>

        <input type="hidden" name="period" id="period" value="{{ $filters['period'] ?? '' }}">
      </div>

      <div class="fp-actions">
        <a href="{{ route('dashboard') }}" class="btn btn-ghost">Reset</a>
        <noscript><button type="submit" class="btn btn-secondary">Apply</button></noscript>
      </div>
    </div>
  </div>

  {{-- What is currently narrowing the page, each removable on its own. --}}
  @if($active)
    <div class="chips">
      @if($filters['type'] ?? null)
        <a href="{{ $withFilter(['type' => null]) }}" class="chip">{{ $typeName }} <i>&times;</i></a>
      @endif
      @if($cityWide && ($filters['district'] ?? null))
        <a href="{{ $withFilter(['district' => null, 'sector' => null, 'cell' => null]) }}" class="chip">{{ $filters['district'] }} <i>&times;</i></a>
      @endif
      @if($filters['sector'] ?? null)
        <a href="{{ $withFilter(['sector' => null, 'cell' => null]) }}" class="chip">{{ $filters['sector'] }} <i>&times;</i></a>
      @endif
      @if($filters['cell'] ?? null)
        <a href="{{ $withFilter(['cell' => null]) }}" class="chip">{{ $filters['cell'] }} <i>&times;</i></a>
      @endif
      @if($filters['period'] ?? null)
        <a href="{{ $withFilter(['period' => null, 'from' => null, 'to' => null]) }}" class="chip">{{ $periodLabel }} <i>&times;</i></a>
      @endif
    </div>
  @endif
</form>

{{-- ══════════ Jump links ══════════ --}}
<nav class="jump">
  <a href="#activity">Activity</a>
  <a href="#enforcement">Enforcement</a>
  <a href="#risk">Risk</a>
  <a href="#map">Map</a>
</nav>

{{-- ══════════ 1. Activity ══════════ --}}
<h2 class="sec-head" id="activity"><span class="sec-no">1</span>Activity and compliance</h2>

@if(! $hasData)
  <section class="card">
    <div class="empty">
      <b>Nothing completed in this scope</b>
      <span>
        No completed inspection matches
        @if($typeName) {{ $typeName }} @endif
        in {{ $scopeName }} for {{ strtolower($periodLabel) }}.
        <a href="{{ route('dashboard') }}">Widen the scope</a> to see the city.
      </span>
    </div>
  </section>
@else

<div class="stats">
  <div class="stat t"><b data-count="{{ $overview['inspections'] }}">0</b><span>Inspections</span></div>
  <div class="stat"><b data-count="{{ $overview['entities'] }}">0</b><span>Premises</span></div>

  @if($filters['type'] ?? null)
    {{-- One activity, so a mean is a figure that means something. --}}
    <div class="stat g"><b data-count="{{ $overview['mean'] }}" data-suffix="%">0</b><span>Mean compliance</span></div>
    <div class="stat r"><b data-count="{{ $danger['count'] }}">0</b><span>Below 50%</span></div>
  @else
    <div class="stat y"><b data-count="{{ $liveWithWork->count() }}">0</b><span>Activities with work</span></div>
    <div class="stat r"><b data-count="{{ $danger['count'] }}">0</b><span>Danger catches</span></div>
  @endif
</div>

{{-- ---------- Outcomes: four counts, never averaged, always comparable ---------- --}}
<section class="card">
  <div class="card-head">
    <div>
      <h3>Outcomes at a glance</h3>
      <div class="desc">
        Inspections completed, premises holding at {{ \App\Support\ComplianceBand::COMPLIANT_AT }}% or above,
        fines issued, and stations closed for good &mdash; each a plain count, so the four sit together honestly.
      </div>
    </div>
  </div>
  <div class="chart-box" style="height:200px">
    <button type="button" class="chart-expand" data-chart="cOutcomes"
            data-title="Outcomes at a glance" aria-label="Full view">&#10530;</button>
    <canvas id="cOutcomes"></canvas>
  </div>
</section>

{{-- ---------- Per activity: never averaged together ---------- --}}
<section class="card">
  <div class="card-head">
    <div>
      <h3>Compliance by activity</h3>
      <div class="desc">
        Each activity is scored against its own checklist, so each is reported on its own.
        Choose one to narrow this whole page to it.
      </div>
    </div>
  </div>

  @if($liveWithWork->isEmpty())
    <div class="empty" style="padding:24px 10px"><b>No activity has recorded work in this scope</b></div>
  @else
    <div class="chart-box" style="height:{{ max(180, 54 * $liveWithWork->count()) }}px">
      <button type="button" class="chart-expand" data-chart="cTypes"
              data-title="Compliance by activity" aria-label="Full view">&#10530;</button>
      <canvas id="cTypes"></canvas>
    </div>

    <div class="tbl-wrap" style="margin-top:12px">
      <table>
        <thead>
          <tr>
            <th>Activity</th>
            <th class="num">Premises</th>
            <th class="num">Mean compliance</th>
            <th class="num">Danger</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($liveWithWork as $t)
            <tr class="{{ ($filters['type'] ?? null) === $t['code'] ? 'chosen' : '' }}">
              <td><strong>{{ $t['name'] }}</strong></td>
              <td class="num">{{ $t['premises'] }}</td>
              <td class="num">
                @if($t['compliance'] !== null)
                  <span class="pill {{ \App\Services\InspectionStats::band((float) $t['compliance']) }}">{{ $t['compliance'] }}%</span>
                @else
                  &mdash;
                @endif
              </td>
              <td class="num">
                @if($t['danger'])
                  <span class="pill poor">{{ $t['danger'] }}</span>
                @else
                  0
                @endif
              </td>
              <td class="num">
                @if(($filters['type'] ?? null) === $t['code'])
                  <a href="{{ $withFilter(['type' => null]) }}" class="btn btn-ghost btn-sm">Clear</a>
                @else
                  <a href="{{ $withFilter(['type' => $t['code']]) }}" class="btn btn-secondary btn-sm">Focus</a>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
</section>

<div class="chart-grid">
  @if($filters['type'] ?? null)
    <section class="card">
      <h3>How {{ $typeName }} is spread</h3>
      <div class="desc">Premises by compliance band</div>
      <div class="chart-box donut-wrap">
        <button type="button" class="chart-expand" data-chart="cDist"
                data-title="How {{ $typeName }} is spread" aria-label="Full view">&#10530;</button>
        <canvas id="cDist"></canvas>
        <div class="donut-centre">
          <b>{{ $overview['mean'] }}%</b>
          <span>Mean</span>
        </div>
      </div>
    </section>
  @endif

  @if($cityWide && count($districts))
    <section class="card">
      <h3>By district</h3>
      <div class="desc">
        Click a bar to narrow the page to that district
        @unless($filters['type'] ?? null)
          &mdash; volume only, since activities are not comparable with one another
        @endunless
      </div>
      <div class="chart-box">
        <button type="button" class="chart-expand" data-chart="cDistrict"
                data-title="By district" aria-label="Full view">&#10530;</button>
        <canvas id="cDistrict"></canvas>
      </div>
    </section>
  @endif

  @if(count($monthly) && collect($monthly)->sum('inspections') > 0)
    <section class="card">
      <h3>Trend &mdash; last 6 months</h3>
      <div class="desc">
        Inspections completed each month
        @if($filters['type'] ?? null)
          , with {{ $typeName }}'s own mean compliance
        @endif
      </div>
      <div class="chart-box">
        <button type="button" class="chart-expand" data-chart="cTrend"
                data-title="Trend — last 6 months" aria-label="Full view">&#10530;</button>
        <canvas id="cTrend"></canvas>
      </div>
    </section>
  @endif

  @if(count($sectors))
    <section class="card">
      <h3>By sector &mdash; {{ $district }}</h3>
      <div class="desc">Click a bar to narrow the page to that sector</div>
      <div class="chart-box" style="height:{{ max(180, 40 * count($sectors)) }}px">
        <button type="button" class="chart-expand" data-chart="cSectors"
                data-title="By sector — {{ $district }}" aria-label="Full view">&#10530;</button>
        <canvas id="cSectors"></canvas>
      </div>
    </section>
  @endif
</div>

@if(($filters['type'] ?? null) && count($failures))
<section class="card">
  <h3>Most frequently failed requirements &mdash; {{ $typeName }}</h3>
  <div class="desc">Ranked by the number of premises found non-compliant</div>
  @foreach($failures as $f)
    <div class="row">
      <div class="nm">{{ rtrim($f->label, '. ') }}</div>
      <div class="track"><div class="fill {{ $f->fail_pct >= 50 ? 'poor' : 'weak' }}"
           data-w="{{ $f->fail_pct }}" style="width:0"></div></div>
      <div class="v">{{ $f->failures }}/{{ $f->assessed }}</div>
    </div>
  @endforeach
</section>
@endif

@endif

{{-- ══════════ 2. Enforcement ══════════ --}}
<h2 class="sec-head" id="enforcement"><span class="sec-no">2</span>Enforcement</h2>

<section class="card">
  <div class="card-head">
    <div>
      <h3>What is owed</h3>
      <div class="desc">
        Every figure here is money still outstanding, in {{ $scopeName }}, on fines proposed
        {{ strtolower($periodLabel) === 'all time' ? 'at any time' : 'in ' . strtolower($periodLabel) }}.
        A fine stands against a premises, so these are not narrowed by activity.
      </div>
    </div>
    <a href="{{ route('fine.index') }}" class="btn btn-ghost btn-sm">Fines register</a>
  </div>

  <div class="stats" style="margin-bottom:18px">
    <div class="stat r">
      <b data-count="{{ $fines['outstanding'] }}">0</b>
      <span>RWF outstanding &middot; {{ $fines['countPayable'] }} {{ Str::plural('fine', $fines['countPayable']) }}</span>
    </div>
    <div class="stat r">
      <b data-count="{{ $fines['overdue'] }}">0</b>
      <span>RWF overdue &middot; {{ $fines['countOverdue'] }} past due</span>
    </div>
    <div class="stat g">
      <b data-count="{{ $fines['collected'] }}">0</b>
      <span>RWF collected</span>
    </div>
    <div class="stat y">
      <b data-count="{{ $fines['awaiting'] }}">0</b>
      <span>RWF awaiting confirmation &middot; {{ $fines['countAwaiting'] }} proposed</span>
    </div>
  </div>

  @if($fines['countPayable'] === 0)
    <div class="empty" style="padding:24px 10px">
      <b>Nothing outstanding in this scope</b>
      <span>No confirmed fine is unpaid here.</span>
    </div>
  @else
    {{-- The rows behind the total. A figure nobody can open is a figure
         nobody believes. --}}
    <div class="tbl-wrap" style="margin-top:14px">
      <table>
        <thead>
          <tr>
            <th>Reference</th><th>Premises</th><th>District</th>
            <th class="num">Fine</th><th class="num">Paid</th><th class="num">Outstanding</th>
            <th>Due</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($fines['rows'] as $f)
            <tr class="{{ $f->isOverdue() ? 'late' : '' }}">
              <td style="font-size:12.5px">{{ $f->reference ?: $f->case_reference ?: '—' }}</td>
              <td><strong>{{ $f->entity->name ?? '—' }}</strong>
                @if($f->entity?->owner)<br><span class="mini">{{ $f->entity->owner }}</span>@endif
              </td>
              <td style="font-size:12.5px">{{ $f->entity->district ?? '—' }}</td>
              <td class="num">{{ $money($f->amount) }}</td>
              <td class="num">{{ $money($f->amount_paid) }}</td>
              <td class="num"><strong>{{ $money($f->outstanding()) }}</strong></td>
              <td style="font-size:12.5px;white-space:nowrap">
                {{ $f->due_date?->format('j M Y') ?: '—' }}
                @if($f->isOverdue())<br><span class="pill poor">Overdue</span>@endif
              </td>
              <td class="num"><a href="{{ route('fine.show', $f) }}" class="btn btn-ghost btn-sm">Open</a></td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    @if($fines['countPayable'] > $fines['rows']->count())
      <div class="mini" style="margin-top:10px">
        Showing the {{ $fines['rows']->count() }} largest of {{ $fines['countPayable'] }}.
        <a href="{{ route('fine.index') }}">See them all in the register</a>.
      </div>
    @endif
  @endif
</section>

<div class="chart-grid">
  @if($fines['composition']['total'] > 0)
    <section class="card">
      <h3>Total, paid and unsettled</h3>
      <div class="desc">Every confirmed fine's own amount, split by what has actually been paid</div>
      <div class="chart-box donut-wrap">
        <button type="button" class="chart-expand" data-chart="cComposition"
                data-title="Total, paid and unsettled" aria-label="Full view">&#10530;</button>
        <canvas id="cComposition"></canvas>
        <div class="donut-centre">
          <b>{{ $money($fines['composition']['total']) }}</b>
          <span>Total RWF</span>
        </div>
      </div>
    </section>
  @endif

  @if($cityWide && $fines['byDistrict']->count() > 1)
    <section class="card">
      <h3>Outstanding by district</h3>
      <div class="desc">Click a bar to narrow the page to that district</div>
      <div class="chart-box" style="height:{{ max(150, 52 * $fines['byDistrict']->count()) }}px">
        <button type="button" class="chart-expand" data-chart="cFines"
                data-title="Outstanding by district" aria-label="Full view">&#10530;</button>
        <canvas id="cFines"></canvas>
      </div>
    </section>
  @endif
</div>

{{-- ══════════ 3. Risk ══════════ --}}
<h2 class="sec-head" id="risk"><span class="sec-no">3</span>Risk</h2>

<div class="chart-grid">
  <section class="card">
    <div class="card-head">
      <div>
        <h3>Danger catches</h3>
        <div class="desc">
          Below 50% compliance{{ $petrol ? ', or a petrol station sited where the rules do not permit one' : '' }}
        </div>
      </div>
    </div>

    @if($danger['list']->isEmpty())
      <div class="empty" style="padding:24px 10px">
        <b>Nothing caught in this scope</b>
        <span>Every premises inspected here is holding above the danger line.</span>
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
          {{ $danger['count'] - $danger['list']->count() }} more below the line in this scope.
        </div>
      @endif
    @endif
  </section>

  @if($petrol)
  <section class="card">
    <div class="card-head">
      <div>
        <h3>Petrol stations</h3>
        <div class="desc">Judged against their own siting rules, whatever the score</div>
      </div>
    </div>

    <div class="mini-stats">
      <div class="mini-stat"><b>{{ $petrol['count'] }}</b><span>Inspected</span></div>
      <div class="mini-stat"><b>{{ $petrol['compliance'] !== null ? $petrol['compliance'].'%' : '—' }}</b><span>Mean compliance</span></div>
      <div class="mini-stat {{ $petrol['violations']->count() ? 'r' : '' }}">
        <b>{{ $petrol['violations']->count() }}</b><span>Siting violations</span>
      </div>
    </div>

    @if($petrol['violations']->isNotEmpty())
      <div class="tbl-wrap" style="margin-top:14px">
        <table>
          <thead><tr><th>Station</th><th>Location</th><th></th></tr></thead>
          <tbody>
            @foreach($petrol['violations'] as $r)
              <tr>
                <td><strong>{{ $r->name }}</strong></td>
                <td style="font-size:12.5px">{{ $r->district }}@if($r->sector) &middot; {{ $r->sector }}@endif</td>
                <td class="num"><a href="{{ route('inspection.show', $r->inspection_id) }}" class="btn btn-ghost btn-sm">Open</a></td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @elseif($petrol['count'] === 0)
      <div class="empty" style="padding:20px 10px"><b>No petrol station inspected in this scope</b></div>
    @endif

    @unless($filters['type'] ?? null)
      <div class="mini" style="margin-top:12px">
        <a href="{{ $withFilter(['type' => 'petrol']) }}">Narrow the page to petrol stations</a>
      </div>
    @endunless
  </section>
  @endif
</div>

{{-- ══════════ 4. Map ══════════ --}}
<h2 class="sec-head" id="map"><span class="sec-no">4</span>Where it is</h2>

<section class="card">
  @if(count($mapped))
    <div class="card-head">
      <div>
        <h3>{{ $typeName ?: 'All premises' }} on the map</h3>
        <div class="desc">{{ count($mapped) }} of {{ $overview['entities'] }} premises in this scope have coordinates.
          Colour is the latest compliance band; a gold ring marks an unpaid fine.</div>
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
      <span><i style="background:#4CAF50"></i>85% and above</span>
      <span><i style="background:#8BC34A"></i>70 to 84%</span>
      <span><i style="background:#F39C12"></i>50 to 69%</span>
      <span><i style="background:#E74C3C"></i>Below 50%</span>
      <span><i style="background:#fff;border:3px solid #D4AF37"></i>Fine outstanding</span>
    </div>
  @else
    <h3>{{ $typeName ?: 'All premises' }} on the map</h3>
    <div class="empty" style="padding:34px 20px">
      <b>No coordinates in this scope</b>
      <span>Use <em>Capture Location</em> on the inspection form and premises will appear here.</span>
    </div>
  @endif
</section>

<footer>
  City of Kigali &mdash; Digital Inspection Platform &middot; {{ $role }}<br>
  {{ $typeName ?: 'All activities' }} &middot; {{ $scopeName }} &middot; {{ $periodLabel }}<br>
  Figures computed {{ now()->format('j F Y, H:i') }}
</footer>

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
const KIGALI = @json(config('kigali'));

/* ═══════ Scope bar ═══════ */
(function () {
  var panel = document.getElementById('fpanel');
  if (!panel) return;

  function apply() {
    panel.classList.add('fp-busy');
    panel.submit();
  }

  var toggle = document.getElementById('fp-toggle');
  var body   = document.getElementById('fp-body');
  if (toggle && body) {
    toggle.addEventListener('click', function () {
      toggle.setAttribute('aria-expanded', body.classList.toggle('open'));
    });
  }

  var tEl = document.getElementById('type');
  var dEl = document.getElementById('district');
  var sEl = document.getElementById('sector');
  var cEl = document.getElementById('cell');

  var savedSector = @json($filters['sector'] ?? '');
  var savedCell   = @json($filters['cell'] ?? '');

  function key() {
    var opt = dEl.options[dEl.selectedIndex];
    return dEl.value || (opt ? opt.textContent.trim() : '');
  }

  function fill(select, values, selected, placeholder) {
    select.innerHTML = '<option value="">' + placeholder + '</option>';
    values.forEach(function (v) {
      var o = document.createElement('option');
      o.value = v; o.textContent = v;
      if (v === selected) o.selected = true;
      select.appendChild(o);
    });
    select.disabled = values.length === 0;
  }

  function onDistrict(keep) {
    var sectors = KIGALI[key()] ? Object.keys(KIGALI[key()]) : [];
    fill(sEl, sectors, keep ? savedSector : '', 'All sectors');
    onSector(keep);
  }

  function onSector(keep) {
    var cells = (KIGALI[key()] && KIGALI[key()][sEl.value]) || [];
    fill(cEl, cells, keep ? savedCell : '', 'All cells');
  }

  onDistrict(true);

  if (tEl) tEl.addEventListener('change', apply);
  dEl.addEventListener('change', function () { onDistrict(false); apply(); });
  sEl.addEventListener('change', function () { onSector(false); apply(); });
  cEl.addEventListener('change', apply);

  var btn    = document.getElementById('date-btn');
  var pop    = document.getElementById('date-pop');
  var period = document.getElementById('period');
  var fromEl = document.getElementById('from');
  var toEl   = document.getElementById('to');

  btn.addEventListener('click', function (e) {
    e.stopPropagation();
    btn.setAttribute('aria-expanded', pop.classList.toggle('on'));
  });

  pop.addEventListener('click', function (e) { e.stopPropagation(); });

  document.addEventListener('click', function () {
    pop.classList.remove('on');
    btn.setAttribute('aria-expanded', false);
  });

  pop.querySelectorAll('.dp-item').forEach(function (item) {
    item.addEventListener('click', function () {
      period.value = item.dataset.period;
      fromEl.value = '';
      toEl.value = '';
      apply();
    });
  });

  document.getElementById('date-apply').addEventListener('click', function () {
    if (!fromEl.value && !toEl.value) { pop.classList.remove('on'); return; }
    period.value = 'custom';
    apply();
  });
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

  /* ---- Outcomes: four plain counts, never a percentage ---- */
  var outcomes = @json($outcomes ?? []);
  var oEl = document.getElementById('cOutcomes');

  if (oEl && outcomes) {
    window.__charts.cOutcomes = new Chart(oEl, {
      type: 'bar',
      data: {
        labels: ['Inspections done', 'Compliant premises', 'Fines issued', 'Permanent closures'],
        datasets: [{
          data: [outcomes.inspections, outcomes.compliant, outcomes.fines, outcomes.closures],
          backgroundColor: [C.primary, C.success, C.warning, C.danger],
          maxBarThickness: 64
        }]
      },
      options: {
        maintainAspectRatio: false,
        animation: { duration: 800, easing: 'easeOutQuart' },
        plugins: { legend: { display: false } },
        scales: {
          y: { beginAtZero: true, grid: { color: C.grid }, ticks: { precision: 0 } },
          x: { grid: { display: false } }
        }
      }
    });
  }

  /* ---- Compliance by activity: one bar per activity, never averaged ---- */
  var types = @json($typeRows);
  var typeUrls = @json($typeUrls);
  var tEl = document.getElementById('cTypes');

  if (tEl && types.length) {
    var tChart = new Chart(tEl, {
      type: 'bar',
      data: {
        labels: types.map(function (t) { return t.name; }),
        datasets: [{
          label: 'Mean compliance',
          data: types.map(function (t) { return t.compliance; }),
          backgroundColor: types.map(function (t) { return bandColour(t.compliance); }),
          maxBarThickness: 30
        }]
      },
      options: {
        indexAxis: 'y', maintainAspectRatio: false,
        animation: { duration: 800, easing: 'easeOutQuart' },
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: {
            label: function (ctx) { return ' ' + ctx.parsed.x + '% mean compliance'; },
            afterLabel: function (ctx) {
              var t = types[ctx.dataIndex];
              return t.premises + ' premises · ' + t.danger + ' below 50%';
            },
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
    window.__charts.cTypes = tChart;
    tEl.style.cursor = 'pointer';
    tEl.onclick = clickThrough(tChart, typeUrls);
  }

  /* ---- Compliance distribution, one activity only ---- */
  var dist = @json($distribution ?? []);
  var distEl = document.getElementById('cDist');
  if (distEl && Object.keys(dist).length) {
    window.__charts.cDist = new Chart(distEl, {
      type: 'doughnut',
      data: {
        labels: Object.keys(dist),
        datasets: [{
          data: Object.values(dist),
          backgroundColor: [C.danger, C.warning, '#8BC34A', C.success],
          borderWidth: 4, borderColor: '#fff', hoverOffset: 14, hoverBorderWidth: 0
        }]
      },
      options: {
        maintainAspectRatio: false, cutout: '68%',
        animation: { animateRotate: true, duration: 1000, easing: 'easeOutQuart' },
        plugins: {
          legend: { position: 'bottom' },
          tooltip: { callbacks: { label: function (ctx) {
            var total = ctx.dataset.data.reduce(function (a, b) { return a + b; }, 0);
            var pct = total ? Math.round(100 * ctx.parsed / total) : 0;
            return ' ' + ctx.label + ': ' + ctx.parsed + ' premises (' + pct + '%)';
          } } }
        }
      }
    });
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

  /* ---- Total, paid and unsettled: the one chart that must add up ---- */
  var comp = @json($fines['composition'] ?? null);
  var compEl = document.getElementById('cComposition');

  if (compEl && comp && comp.total > 0) {
    window.__charts.cComposition = new Chart(compEl, {
      type: 'doughnut',
      data: {
        labels: ['Paid', 'Unsettled'],
        datasets: [{
          data: [comp.paid, comp.unsettled],
          backgroundColor: [C.success, C.danger],
          borderWidth: 4, borderColor: '#fff', hoverOffset: 14, hoverBorderWidth: 0
        }]
      },
      options: {
        maintainAspectRatio: false, cutout: '68%',
        animation: { animateRotate: true, duration: 1000, easing: 'easeOutQuart' },
        plugins: {
          legend: { position: 'bottom' },
          tooltip: { callbacks: { label: function (ctx) {
            var total = ctx.dataset.data.reduce(function (a, b) { return a + b; }, 0);
            var pct = total ? Math.round(100 * ctx.parsed / total) : 0;
            return ' ' + ctx.label + ': RWF ' + Math.round(ctx.parsed).toLocaleString('en-US') + ' (' + pct + '%)';
          } } }
        }
      }
    });
  }

  /* ---- Outstanding by district: one measure only, clickable ---- */
  var fineRows = @json($fineDistrictRows);
  var fineDistrictUrls = @json($fineDistrictUrls);
  var fEl = document.getElementById('cFines');

  if (fEl && fineRows.length) {
    var fChart = new Chart(fEl, {
      type: 'bar',
      data: {
        labels: fineRows.map(function (r) { return r.district; }),
        datasets: [{
          label: 'RWF outstanding',
          data: fineRows.map(function (r) { return r.sum; }),
          backgroundColor: C.danger, maxBarThickness: 30
        }]
      },
      options: {
        indexAxis: 'y', maintainAspectRatio: false,
        animation: { duration: 800, easing: 'easeOutQuart' },
        plugins: {
          legend: { display: false },
          tooltip: { callbacks: {
            label: function (ctx) { return ' RWF ' + Math.round(ctx.parsed.x).toLocaleString('en-US'); },
            footer: function () { return 'Click to narrow the page'; },
            afterLabel: function (ctx) {
              var r = fineRows[ctx.dataIndex];
              return r.count + ' ' + (r.count === 1 ? 'fine' : 'fines') + ' unpaid';
            }
          } }
        },
        scales: {
          x: { beginAtZero: true, grid: { color: C.grid },
               ticks: { callback: function (v) { return (v / 1000000) + 'M'; } } },
          y: { grid: { display: false } }
        }
      }
    });
    window.__charts.cFines = fChart;
    fEl.style.cursor = 'pointer';
    fEl.onclick = clickThrough(fChart, fineDistrictUrls);
  }

  /* ---------- Map ---------- */
  var mapped = @json($mapped ?? []);
  var fined  = @json($finedEntityIds);
  var mapEl  = document.getElementById('cok-map');

  if (window.L && mapEl && mapped.length) {
    var map = L.map('cok-map', { scrollWheelZoom: false });

    L.tileLayer('https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', {
      attribution: '&copy; OpenStreetMap contributors &copy; CARTO', maxZoom: 19
    }).addTo(map);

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
  /* ═══════ Scope bar ═══════ */
  .fpanel{background:var(--white);margin-bottom:18px;box-shadow:var(--shadow-sm);
          border-top:3px solid var(--primary)}
  .fp-head{display:flex;justify-content:space-between;align-items:center;gap:16px;
           padding:18px 22px;flex-wrap:wrap}
  .fp-title{font-family:var(--f-head);font-size:20px;font-weight:700;color:var(--ink)}
  .fp-sub{font-size:12.5px;color:var(--tertiary);margin-top:3px}
  .fp-head-actions{display:flex;align-items:center;gap:10px}
  .fp-toggle{display:none;align-items:center;gap:9px;background:transparent;
             border:1px solid var(--primary);color:var(--primary);padding:9px 15px;cursor:pointer;
             font-family:var(--f-head);font-size:11.5px;font-weight:600;letter-spacing:.8px;
             text-transform:uppercase}
  .fp-dot{display:inline-flex;align-items:center;justify-content:center;min-width:19px;height:19px;
          background:var(--primary);color:#fff;font-size:11px;font-style:normal;font-weight:700}
  .fp-body{border-top:1px solid var(--border);padding:18px 22px}
  .fp-grid{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));align-items:end}
  .fp-field label{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:600;
                  letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:6px}
  .fp-field select{width:100%;padding:10px 12px;border:1px solid var(--border);
                   font-family:var(--f-body);font-size:14px;background:var(--white);color:var(--ink)}
  .fp-field select:focus{outline:none;border-color:var(--primary)}
  .fp-field select:disabled{background:var(--canvas);color:var(--body-text)}
  .fp-actions{display:flex;gap:9px}
  .fp-actions .btn{flex:1}
  .fp-busy{opacity:.45;pointer-events:none;transition:opacity .15s}

  .chips{display:flex;flex-wrap:wrap;gap:8px;padding:0 22px 18px}
  .chip{display:inline-flex;align-items:center;gap:7px;padding:5px 12px;background:var(--primary);
        color:#fff;text-decoration:none;font-family:var(--f-head);font-size:11.5px;font-weight:600}
  .chip i{font-style:normal;font-size:14px;opacity:.8}
  .chip:hover{background:var(--primaryDark,#2980B9)}

  /* ═══════ Period button ═══════ */
  .date-field{position:relative}
  .date-btn{width:100%;display:flex;align-items:center;justify-content:space-between;gap:8px;
            padding:10px 12px;border:1px solid var(--border);background:var(--white);
            font-family:var(--f-body);font-size:14px;color:var(--ink);cursor:pointer;text-align:left}
  .date-btn:hover{border-color:var(--primary)}
  .date-btn span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .date-btn i{font-style:normal;color:var(--tertiary);font-size:11px;flex-shrink:0}
  .date-pop{display:none;position:absolute;z-index:90;top:100%;right:0;width:300px;
            background:var(--white);border:1px solid var(--border);box-shadow:var(--shadow);
            margin-top:4px;max-height:420px;overflow-y:auto}
  .date-pop.on{display:block}
  .dp-list{padding:6px 0}
  .dp-group{font-family:var(--f-head);font-size:9.5px;font-weight:600;letter-spacing:1px;
            text-transform:uppercase;color:var(--tertiary);padding:10px 16px 5px}
  .dp-item{display:block;width:100%;text-align:left;padding:8px 16px;border:0;background:none;
           font-family:var(--f-body);font-size:13.5px;color:var(--ink);cursor:pointer}
  .dp-item:hover{background:var(--canvas)}
  .dp-item.on{background:var(--primary);color:#fff;font-weight:600}
  .dp-custom{border-bottom:1px solid var(--border);padding:6px 16px 16px}
  .dp-row{margin-bottom:10px}
  .dp-row label{display:block;font-family:var(--f-head);font-size:9.5px;font-weight:600;
                letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:4px}
  .dp-row input[type=date]{width:100%;padding:8px 10px;border:1px solid var(--border);
                           font-family:var(--f-body);font-size:13.5px;color:var(--ink)}
  .dp-apply{width:100%}

  /* ═══════ Jump links ═══════ */
  .jump{display:flex;gap:2px;flex-wrap:wrap;margin-bottom:24px;background:var(--white);
        box-shadow:var(--shadow-sm);padding:4px}
  .jump a{flex:1;text-align:center;padding:11px 14px;text-decoration:none;color:var(--body-text);
          font-family:var(--f-head);font-size:11.5px;font-weight:600;letter-spacing:.8px;
          text-transform:uppercase;transition:all .15s}
  .jump a:hover{background:var(--primary);color:#fff}

  /* ═══════ Section headings ═══════ */
  .sec-head{display:flex;align-items:center;gap:11px;font-family:var(--f-head);font-size:13px;
            font-weight:700;letter-spacing:1.4px;text-transform:uppercase;color:var(--tertiary);
            margin:30px 0 14px;padding-bottom:9px;border-bottom:2px solid var(--border);
            scroll-margin-top:18px}
  .sec-head:first-of-type{margin-top:0}
  .sec-no{display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;
          flex-shrink:0;background:var(--primary);color:#fff;border-radius:50%;
          font-size:12px;font-weight:700;letter-spacing:0}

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
    .fp-toggle{display:inline-flex}
    .fp-body{display:none}
    .fp-body.open{display:block}
    .fp-head{padding:15px 16px}
    .fp-body{padding:16px}
    .fp-title{font-size:17px}
    .chips{padding:0 16px 14px}
    .card{padding:18px 16px}
    .chart-box{height:230px}
    .nm{flex-basis:130px}
    .jump a{flex:1 1 40%;font-size:10.5px}
    .date-pop{right:auto;left:0;width:100%;min-width:260px}
    .chart-modal{padding:0}
    .chart-modal-card{max-width:none;height:100vh}
  }

  @media print{.fpanel,.jump,.chart-expand,.chart-modal{display:none!important}}
</style>
@endpush
