@extends('layouts.app')
@section('title', 'Dashboard')

@section('content')

@php
  $hour = (int) now()->format('H');
  $greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
@endphp

<div class="page-head">
  <div>
    <div class="crumb">{{ $role }}@if($district) &middot; {{ $district }} @endif</div>
    <h2>{{ $greet }}, {{ Str::before(auth()->user()->name, ' ') }}</h2>
    <p>
      @if($mine['drafts'])
        You have <strong>{{ $mine['drafts'] }}</strong> {{ Str::plural('inspection', $mine['drafts']) }} in progress.
      @elseif($returned)
        <strong>{{ $returned }}</strong> {{ Str::plural('document', $returned) }} returned to you for revision.
      @else
        Nothing outstanding. {{ $mine['this_month'] }} {{ Str::plural('inspection', $mine['this_month']) }} completed this month.
      @endif
    </p>
  </div>
  <div class="head-actions">
    @can('inspection.create')
      @include('partials.inspect-button')
    @endcan
    <a href="{{ route('mybox') }}" class="btn btn-ghost">My Box</a>
  </div>
</div>

{{-- ══════════ Filter bar ══════════
     Narrows "Continue where you left off", "My recent inspections" and
     the two panels beside them below - one filter, read by the lists and
     the charts alike, see DashboardController::inspector(). The tiles
     above stay the officer's true totals regardless: a filter narrows
     what is shown, not what has actually happened. --}}
<form method="get" class="fbar" id="fpanel"
      data-sector="{{ $filters['sector'] }}" data-cell="{{ $filters['cell'] }}">
  <div class="fb-id">
    <span class="fb-crumb">Dashboard</span>
    <span class="fb-name">Filter</span>
    @if($active)
      <span class="fb-scope">{{ $active }} {{ Str::plural('filter', $active) }} applied</span>
    @endif
  </div>

  <div class="fb-fields">
    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district" {{ $cityWide ? '' : 'disabled' }}>
        @if($cityWide)
          <option value="">All districts</option>
          @foreach(array_keys(config('kigali')) as $d)
            <option value="{{ $d }}" @selected($filters['district'] === $d)>{{ $d }}</option>
          @endforeach
        @else
          <option>{{ $district }}</option>
        @endif
      </select>
    </div>

    <div class="fb-group">
      <label for="sector">Sector</label>
      <select name="sector" id="sector"><option value="">All sectors</option></select>
    </div>

    <div class="fb-group">
      <label for="cell">Cell</label>
      <select name="cell" id="cell"><option value="">All cells</option></select>
    </div>

    <div class="fb-group">
      <label for="type">Inspection type</label>
      <select name="type" id="type">
        <option value="">Any type</option>
        @foreach($types as $code => $name)
          <option value="{{ $code }}" @selected($filters['type'] === $code)>{{ $name }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="upi">UPI</label>
      <input type="text" name="upi" id="upi" value="{{ $filters['upi'] }}" placeholder="Parcel number">
    </div>

    <div class="fb-group">
      <label for="from">From</label>
      <input type="date" name="from" id="from" max="{{ date('Y-m-d') }}" value="{{ $filters['from'] }}">
    </div>

    <div class="fb-group">
      <label for="to">To</label>
      <input type="date" name="to" id="to" max="{{ date('Y-m-d') }}" value="{{ $filters['to'] }}">
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('dashboard') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

{{-- Each count opens what it counted. A figure on its own tells an officer
     that something is waiting without telling them what, and they should not
     have to go looking for it. Mean compliance is not a list of anything, so
     it stays a plain tile rather than pretending to be a link. --}}
<div class="stats">
  <a class="stat y" href="{{ route('mywork', 'drafts') }}"><b>{{ $mine['drafts'] }}</b><span>My drafts</span></a>
  <a class="stat r" href="{{ route('mywork', 'returned') }}"><b>{{ $returned }}</b><span>Returned to me</span></a>
  <a class="stat t" href="{{ route('mywork', 'reviewers') }}"><b>{{ $inReview }}</b><span>With reviewers</span></a>
  <a class="stat" href="{{ route('mywork', 'month') }}"><b>{{ $mine['this_month'] }}</b><span>Completed this month</span></a>
  <a class="stat g" href="{{ route('mywork', 'completed') }}"><b>{{ $mine['completed'] }}</b><span>Completed in total</span></a>
  <div class="stat g"><b>{{ $mine['mean'] }}%</b><span>Mean compliance found</span></div>
</div>

@if($drafts->count())
<section class="urgent">
  <h3>Continue where you left off</h3>
  <div class="desc">Inspections you started but have not completed</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Premises</th><th>Location</th><th>Started</th><th></th></tr></thead>
      <tbody>
        @foreach($drafts as $d)
          <tr>
            <td><strong>{{ $d->entity->name }}</strong>
              @if($d->visit_type === 'followup')<br><span class="pill weak">Follow-up</span>@endif</td>
            <td style="font-size:12.5px">{{ $d->entity->district }}@if($d->entity->sector) &middot; {{ $d->entity->sector }}@endif</td>
            <td style="font-size:12.5px">{{ $d->updated_at->diffForHumans() }}</td>
            <td class="num"><a href="{{ route('inspection.edit', $d) }}" class="btn btn-primary btn-sm">Continue</a></td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

<div class="grid2">
  <section>
    <h3>My recent inspections</h3>
    <div class="desc">Completed and on record</div>
    @forelse($recent as $i)
      <div class="row">
        <div class="nm">
          <a href="{{ route('inspection.show', $i) }}" style="text-decoration:none;color:inherit">{{ $i->entity->name }}</a>
          <small>{{ $i->inspection_date->format('j M Y') }}@if($i->visit_number > 1) &middot; visit {{ $i->visit_number }}@endif</small>
        </div>
        <div class="track"><div class="fill {{ \App\Services\InspectionStats::band((float) $i->compliance) }}"
             style="width:{{ $i->compliance }}%"></div></div>
        <div class="v">{{ round((float) $i->compliance, 1) }}%</div>
      </div>
    @empty
      <div class="empty" style="padding:30px">
        @if($active)
          <b>No match for this filter</b>
          <span><a href="{{ route('dashboard') }}">Reset it</a> to see your recent work again.</span>
        @else
          <b>No completed inspections yet</b>
          <span>Your work will appear here.</span>
        @endif
      </div>
    @endforelse
  </section>

  <section>
    <h3>Compliance in {{ $district ?? 'the city' }}</h3>
    <div class="desc">All inspections in your area</div>
    <div class="chart-box"><canvas id="cDist"></canvas></div>
  </section>
</div>

@if(count($failures))
<section>
  <h3>Most frequently failed requirements</h3>
  <div class="desc">Worth checking closely on your next visit</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Requirement</th><th style="text-align:right">Failed</th><th style="text-align:right">Rate</th></tr></thead>
      <tbody>
        @foreach($failures as $f)
          <tr>
            <td>{{ rtrim($f->label, '. ') }}</td>
            <td class="num">{{ $f->failures }} / {{ $f->assessed }}</td>
            <td class="num"><span class="pill {{ $f->fail_pct >= 50 ? 'poor' : 'weak' }}">{{ $f->fail_pct }}%</span></td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif


@endsection

@section('scripts')
<script>
(function () {
  if (!window.Chart) return;
  var C = window.CoK;
  var dist = @json($distribution ?? []);
  if (!Object.keys(dist).length) return;

  new Chart(document.getElementById('cDist'), {
    type: 'doughnut',
    data: {
      labels: Object.keys(dist),
      datasets: [{ data: Object.values(dist),
        backgroundColor: [C.danger, C.warning, '#8BC34A', C.success],
        borderWidth: 4, borderColor: '#fff', hoverOffset: 12 }]
    },
    options: { maintainAspectRatio: false, cutout: '62%',
      plugins: { legend: { position: 'bottom' } } }
  });
})();
</script>
@endsection

@push('styles')
<style>
  section.urgent{border-left:4px solid var(--warning)}

  .fb-group input[type=text],.fb-group input[type=date]{width:100%;padding:8px 11px;
             border:1px solid var(--border);font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}
</style>
@endpush
