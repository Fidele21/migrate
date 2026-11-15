@extends('layouts.app')
@section('title', 'Staff Performance')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">{{ $scopeName }}</div>
    <h2>Monitor</h2>
    <p>How each inspector has kept to what they were assigned &mdash; marked once the report
       leaves the inspection team for the Director, signed and with the letter it travels with:
       in by 18:00 on the due date scores 85, late loses 10 for every day past it. Work the team
       has not yet handed over is not scored either way.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('assignment.index') }}" class="btn btn-ghost">Assignments / Work Plan</a>
    <a href="{{ route('dashboard') }}" class="btn btn-ghost">Dashboard</a>
  </div>
</div>

{{-- ══════════ Filter bar ══════════ --}}
<form method="get" class="fbar" id="fpanel">
  <div class="fb-fields">
    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district">
        <option value="">All districts</option>
        @foreach($districts as $d)
          <option value="{{ $d->name }}" @selected($filters['district'] === $d->name)>{{ $d->name }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="sector">Sector</label>
      <input type="text" name="sector" id="sector" value="{{ $filters['sector'] }}" placeholder="e.g. Kinyinya">
    </div>

    <div class="fb-group">
      <label for="inspector">Inspector</label>
      <input type="text" name="inspector" id="inspector" value="{{ $filters['inspector'] }}" placeholder="Name">
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
      <a href="{{ route('staff.index') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

@if(empty($rows))
  <div class="empty"><b>No inspectors here yet</b><span>There is nobody in this scope to show.</span></div>
@else
<div class="tbl-wrap">
  <table>
    <thead>
      <tr>
        <th>Inspector</th>
        @foreach($types as $code => $name)
          <th class="num">{{ $name }}</th>
        @endforeach
      </tr>
    </thead>
    <tbody>
      @foreach($rows as $row)
        <tr>
          <td>
            <strong>{{ $row['inspector']->name }}</strong>
            @if($row['inspector']->district)
              <br><span class="mini">{{ $row['inspector']->district->name }}</span>
            @endif
          </td>
          @foreach($types as $code => $name)
            @php $t = $row['byType'][$code] ?? null; @endphp
            <td class="num">
              @if(! $t || $t['pct'] === null)
                <span class="mini">&mdash;</span>
              @else
                <a href="{{ route('staff.show', [$row['inspector'], $code]) }}" class="mark-link"
                   title="{{ $t['onTime'] }} of {{ $t['handedOver'] }} handed over on time">
                  <span class="pill {{ \App\Services\InspectionStats::band($t['pct']) }}">{{ $t['pct'] }}%</span>
                </a>
              @endif
            </td>
          @endforeach
        </tr>
      @endforeach
    </tbody>
  </table>
</div>
@endif

@endsection

@push('styles')
<style>
  .fb-group input[type=text]{width:100%;padding:8px 11px;border:1px solid var(--border);
             font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}

  .mini{display:block;font-size:11px;color:var(--tertiary);margin-top:3px}

  .mark-link{display:inline-block;text-decoration:none;border-radius:12px;
             transition:transform .1s,box-shadow .1s}
  .mark-link:hover{transform:translateY(-1px);box-shadow:0 2px 6px rgba(0,0,0,.12)}
  .mark-link .pill{cursor:pointer}
</style>
@endpush
