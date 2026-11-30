@extends('layouts.app')
@section('title', 'OSC Portal')

@section('content')

{{--
  The One Stop Center, at a glance.

  Four things, in this order: what the Center has given out and how much
  of it has been read, the files it still owes an answer on, where the
  work sits, and the last permits loaded.

  The order is the office's own. "What do we owe" comes before "how are
  we doing", because the first is a list somebody has to work through
  this morning and the second is a figure for a meeting.

  On the charts. Three, and each answers a question the figures above
  cannot: whether the reading is keeping up with the issuing (two series,
  one axis, twelve months); which kind of application the Center's work
  actually consists of; and how the reviews came out. Sizes and spacings
  come from the scale in layouts/app.blade.php; no font-size is written
  on this page.
--}}

@php
  /* The narrowing as it stands, with the empty keys dropped, so every
     link on this page carries the reader's scope and none of them
     carries "q=" for a search nobody typed. */
  $carry = array_filter($filters);
@endphp

@include('osc.partials.chrome', ['heading' => 'One Stop Center Portal'])

@include('osc.partials.filters', [
    'reset' => route('osc.index'),
    'kinds' => $kinds,
])

{{-- What the Center is measured on. Each tile opens the rows behind it,
     because a figure nobody can get underneath is a figure nobody can
     act on - and these three lists are the whole of the portal. --}}
<div class="osc-stats">
  <a class="stat" href="{{ route('osc.permits', $carry) }}">
    <b>{{ number_format($figures['permits']) }}</b><span>Permits in the register</span>
  </a>
  <a class="stat" href="{{ route('osc.reviews', $carry + ['standing' => 'clear']) }}">
    <b>{{ number_format($figures['reviewed']) }}</b><span>Reviewed by the Unit</span>
  </a>
  <a class="stat r" href="{{ route('osc.reviews', $carry + ['standing' => 'answered']) }}">
    <b>{{ number_format($figures['incompliant']) }}</b><span>Found incompliant</span>
  </a>
  <a class="stat {{ $figures['owed'] ? 'a' : 'g' }}" href="{{ route('osc.reviews', $carry + ['standing' => 'owed']) }}">
    <b>{{ number_format($figures['owed']) }}</b><span>Awaiting our report</span>
  </a>
  <a class="stat r" href="{{ route('osc.issues', $carry) }}">
    <b>{{ number_format($figures['issues']) }}</b><span>UPIs with an issue</span>
  </a>
  <a class="stat a" href="{{ route('osc.permits', $carry) }}">
    <b>{{ number_format($figures['expiring']) }}</b><span>Permits expiring, 30 days</span>
  </a>
</div>

{{-- The one list on this screen that is work rather than information:
     incompliant files with nothing recorded against them that closes
     the matter. First, because it is what the office is for. --}}
<section class="dense">
  <div class="sec-head">
    <h3>Files we still owe an answer on</h3>
    <a href="{{ route('osc.reviews', $carry + ['standing' => 'owed']) }}" class="btn btn-ghost btn-sm">All of them</a>
  </div>

  @if($owed->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>UPI</th><th>Premises</th><th>Kind</th>
            <th>Permit</th><th>Reviewed</th><th class="num">Days</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($owed as $review)
            @php $upi = $review->entity?->upiList()[0] ?? null; @endphp
            <tr>
              <td>
                @if($upi)
                  <a class="upi" href="{{ route('osc.upi', ['upi' => $upi]) }}">{{ $upi }}</a>
                @else
                  <span class="osc-sub">No parcel recorded</span>
                @endif
              </td>
              <td>
                <strong>{{ $review->entity?->fullName() ?: '—' }}</strong>
                <small class="osc-sub">{{ $review->entity?->owner }}</small>
              </td>
              <td>{{ config('construction.desk_review_kinds.' . $review->stage, '—') }}</td>
              <td>
                {{ $review->permit_number ?: '—' }}
                @if($review->oscPermit)
                  <small class="osc-sub">In our register</small>
                @elseif($review->permit_number)
                  <small class="osc-sub">Not in our register</small>
                @endif
              </td>
              <td class="nowrap">{{ $review->inspection_date?->format('j M Y') }}</td>
              {{-- The number alone. "14 days ago" down a column is the
                   same two words repeated to read two digits.

                   Whole days, counted from midnight to midnight. Carbon
                   3 answers diffInDays() as a float, so this read
                   "295.51181450314 days" against a review recorded ten
                   months ago - the clock inside the figure, to eleven
                   decimal places. A review is dated, not timed, and the
                   question is how many days it has been waiting. --}}
              <td class="num osc-fig">{{ $review->inspection_date
                  ? (int) $review->inspection_date->startOfDay()->diffInDays(now()->startOfDay())
                  : '—' }}</td>
              <td class="num">
                @can('osc.action.record')
                  <a href="{{ route('osc.report', $review) }}" class="btn btn-primary btn-sm">Report</a>
                @endcan
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @else
    <div class="empty tight">
      <b>Nothing waiting</b>
      Every incompliant review in this scope has an action recorded against it
      that closes the matter.
    </div>
  @endif
</section>

<div class="grid2">

  {{-- Two series, one axis, and deliberately not two axes: both are
       counts of files, so a reader can compare the lines directly. A
       month where thirty permits went out and four were read is the
       thing this portal exists to show, and neither line says it
       alone. --}}
  <section class="dense">
    <h3>Issued against reviewed</h3>
    <div class="desc">Permits the Center gave out, and desk reviews the Inspection Unit
      completed, by month. Twelve months to today.</div>
    <div class="chart-box"><canvas id="oscTrend"></canvas></div>
  </section>

  {{-- One series, so no legend: the heading names it. --}}
  <section class="dense">
    <h3>Permits by kind of application</h3>
    <div class="desc">What the Center's work is actually made of, over the whole
      register as narrowed above.</div>
    <div class="chart-box"><canvas id="oscKinds"></canvas></div>
  </section>

</div>

<div class="grid2">

  {{-- Drawn in HTML rather than by the chart library, for two reasons.
       Compliant green against incompliant red is the platform's own
       language and it is also the one pair a red-green reader cannot
       separate, so the incompliant share carries a hatch as well as a
       colour - identity is never colour alone here. And every segment
       is labelled with its own count, which a doughnut can only manage
       on hover. It prints, too. --}}
  <section class="dense">
    <h3>How the reviews came out</h3>
    <div class="desc">Of the desk reviews in this scope.</div>

    @php $mix = array_sum($outcomes); @endphp

    @if($mix)
      <div class="mix" role="img"
           aria-label="Compliant {{ $outcomes['compliant'] }}, incompliant {{ $outcomes['incompliant'] }}, in draft {{ $outcomes['draft'] }}">
        @foreach([
            'compliant'   => ['Compliant',   'mix-good'],
            'incompliant' => ['Incompliant', 'mix-bad'],
            'draft'       => ['In draft',    'mix-draft'],
        ] as $key => [$label, $class])
          @continue(! $outcomes[$key])
          <span class="mix-seg {{ $class }}" style="flex:{{ $outcomes[$key] }}">
            <i>{{ $outcomes[$key] }}</i>
          </span>
        @endforeach
      </div>

      <ul class="mix-key">
        @foreach([
            'compliant'   => ['Compliant',   'mix-good',  'The submission met the requirements.'],
            'incompliant' => ['Incompliant', 'mix-bad',   'The requirements were not met.'],
            'draft'       => ['In draft',    'mix-draft', 'Started by the reviewer, not yet completed.'],
        ] as $key => [$label, $class, $note])
          <li>
            <span class="mix-swatch {{ $class }}"></span>
            <b>{{ $label }}</b>
            <em>{{ number_format($outcomes[$key]) }}</em>
            <small>{{ round($outcomes[$key] / $mix * 100) }}% &middot; {{ $note }}</small>
          </li>
        @endforeach
      </ul>
    @else
      <div class="empty tight"><b>No desk review in this scope</b></div>
    @endif
  </section>

  {{-- Ranked bars rather than a map: the question behind this is which
       district's files to work through, and a ranked list answers that
       at a glance where a map has to be read. --}}
  <section class="dense">
    <h3>Parcels carrying an issue, by district</h3>
    <div class="desc">A confirmed fine not yet settled, a removal ordered, or a fault
      on the record.</div>

    @if($byDistrict->count())
      @php $top = max($byDistrict->pluck('n')->all()); @endphp
      @foreach($byDistrict as $row)
        <div class="row">
          <div class="nm">{{ $row['district'] }}</div>
          <div class="track">
            <div class="fill weak" style="width:{{ $top ? round($row['n'] / $top * 100, 1) : 0 }}%"></div>
          </div>
          <div class="v">{{ number_format($row['n']) }}</div>
        </div>
      @endforeach
    @else
      <div class="empty tight"><b>Nothing outstanding</b></div>
    @endif
  </section>

</div>

<section class="dense">
  <div class="sec-head">
    <h3>Last loaded</h3>
    <a href="{{ route('osc.permits', $carry) }}" class="btn btn-ghost btn-sm">The whole register</a>
  </div>

  @if($recent->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr><th>Permit</th><th>UPI</th><th>Kind</th><th>Applicant</th>
              <th>Issued</th><th>Standing</th><th>Loaded by</th></tr>
        </thead>
        <tbody>
          @foreach($recent as $permit)
            <tr>
              <td>
                <strong>{{ $permit->permit_number }}</strong>
                @if($permit->application_number)
                  <small class="osc-sub">App. {{ $permit->application_number }}</small>
                @endif
              </td>
              <td><a class="upi" href="{{ route('osc.upi', ['upi' => $permit->upi]) }}">{{ $permit->upi }}</a></td>
              <td>{{ $permit->kindLabel() }}</td>
              <td>
                {{ $permit->applicant ?: '—' }}
                @if($permit->project)<small class="osc-sub">{{ $permit->project }}</small>@endif
              </td>
              <td class="nowrap">{{ $permit->issued_on?->format('j M Y') }}</td>
              <td><span class="pill {{ $permit->standing() }}">{{ ucfirst($permit->standing()) }}</span></td>
              <td>{{ $permit->loader?->name ?? '—' }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @else
    <div class="empty tight">
      <b>The register is empty</b>
      @can('osc.permit.load')
        Load the first permit and the portal fills in behind it.
      @endcan
    </div>
  @endif
</section>

@endsection

@push('styles')
<style>
  /* ---------- The outcome mix ----------
     One bar, three segments, each carrying its own count. The 2px gap
     between segments is the surface showing through, so two fills never
     touch and the boundary is never a colour judgement. */
  .mix{display:flex;gap:2px;height:40px;margin-bottom:var(--gap);background:var(--canvas)}
  .mix-seg{position:relative;display:flex;align-items:center;justify-content:center;
           min-width:34px;overflow:hidden}
  .mix-seg i{font-style:normal;font-family:var(--f-head);font-size:var(--fs-cap);
             font-weight:700;color:#fff;letter-spacing:.3px}
  .mix-good{background:var(--green)}
  /* The hatch is the secondary encoding. Red against green is the one
     pair a red-green reader cannot separate, and this portal's whole
     point is which files failed - so the failing share is a different
     texture as well as a different colour, and stays so in print and
     in forced-colours mode. */
  .mix-bad{background:var(--red);
           background-image:repeating-linear-gradient(135deg,
             rgb(255 255 255 / 28%) 0 5px, transparent 5px 10px)}
  .mix-draft{background:#B9C2C9}
  .mix-draft i{color:var(--ink)}

  .mix-key{list-style:none;display:grid;gap:8px}
  .mix-key li{display:grid;grid-template-columns:14px auto auto;gap:4px 10px;
              align-items:baseline}
  .mix-swatch{width:14px;height:14px;align-self:center}
  .mix-key b{font-family:var(--f-head);font-size:var(--fs-base);font-weight:600;color:var(--ink)}
  .mix-key em{font-style:normal;font-family:var(--f-head);font-weight:700;
              font-size:var(--fs-base);color:var(--ink);text-align:right;
              font-variant-numeric:tabular-nums}
  .mix-key small{grid-column:2 / -1;font-size:var(--fs-cap);color:var(--tertiary);line-height:1.45}

</style>
@endpush

@push('scripts')
<script>
/* ==========================================================
   The portal's two charts.

   Chart.js is loaded, undeferred, at the end of the layout's body, and
   its defaults - Montserrat, the grid colour, the tooltip - are set
   there too. Nothing is restated here but the data and the two colours.

   The colours are the readable shades from the palette, and they were
   checked rather than chosen: #0F5C8C against #00843D separates at
   dE 18.6 under deuteranopia and 20.0 under normal vision, well clear
   of the floor. Both lines are also directly named in the legend, so
   identity never rests on colour alone.
   ========================================================== */
(function () {
  if (!window.Chart) return;

  var BLUE  = '#0F5C8C';
  var GREEN = '#00843D';

  var trendEl = document.getElementById('oscTrend');
  if (trendEl) {
    new Chart(trendEl, {
      type: 'line',
      data: {
        labels: @json($trend['labels']),
        datasets: [
          {
            label: 'Permits issued',
            data: @json($trend['permits']),
            borderColor: BLUE,
            backgroundColor: BLUE,
            borderWidth: 2,
            pointRadius: 4,
            pointHoverRadius: 6,
            /* A 2px ring of the surface around each marker, so two
               points landing on the same spot stay two points. */
            pointBorderColor: '#fff',
            pointBorderWidth: 2,
            tension: 0.25,
          },
          {
            label: 'Desk reviews completed',
            data: @json($trend['reviews']),
            borderColor: GREEN,
            backgroundColor: GREEN,
            borderWidth: 2,
            pointRadius: 4,
            pointHoverRadius: 6,
            pointBorderColor: '#fff',
            pointBorderWidth: 2,
            tension: 0.25,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        /* One crosshair reading both series at the hovered month,
           rather than whichever line the cursor happened to land on. */
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: { position: 'bottom' } },
        scales: {
          y: {
            beginAtZero: true,
            ticks: { precision: 0 },
            grid: { color: '#E0E0E0', drawBorder: false },
            title: { display: true, text: 'Files' },
          },
          x: { grid: { display: false } },
        },
      },
    });
  }

  /* One series, so no legend - the panel heading names it. Horizontal,
     because the seven kinds have long names and a rotated label is a
     label nobody reads. */
  var kindEl = document.getElementById('oscKinds');
  if (kindEl) {
    new Chart(kindEl, {
      type: 'bar',
      data: {
        labels: @json($byKind->pluck('label')),
        datasets: [{
          label: 'Permits',
          data: @json($byKind->pluck('n')),
          backgroundColor: BLUE,
          /* The data end rounded, the baseline end square: a bar is
             anchored to its axis and should not look as though it
             floats. */
          borderRadius: { topLeft: 0, bottomLeft: 0, topRight: 4, bottomRight: 4 },
          borderSkipped: false,
          barPercentage: 0.7,
          categoryPercentage: 0.8,
        }],
      },
      options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
          x: {
            beginAtZero: true,
            ticks: { precision: 0 },
            grid: { color: '#E0E0E0', drawBorder: false },
          },
          y: { grid: { display: false } },
        },
      },
    });
  }
})();
</script>
@endpush
