@extends('layouts.app')
@section('title', $inspector->name . ' — ' . $typeName)

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">{{ $scopeName }} &middot; {{ $typeName }}</div>
    <h2>{{ $inspector->name }}</h2>
    <p>Every report that counts toward this mark &mdash; sealed on or before the assignment's
       due date scores 85, each day late after it loses 10.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('staff.index') }}" class="btn btn-ghost">Back to list</a>
  </div>
</div>

@if($mark)
<div class="stats">
  <div class="stat"><b>{{ $mark['pct'] }}%</b><span>Mean mark</span></div>
  <div class="stat g"><b>{{ $mark['onTime'] }}</b><span>Sealed on time</span></div>
  <div class="stat r"><b>{{ $mark['sealed'] - $mark['onTime'] }}</b><span>Sealed late</span></div>
  <div class="stat"><b>{{ $mark['sealed'] }}</b><span>Sealed in total</span></div>
</div>
@endif

@if(empty($reports))
  <div class="empty"><b>No sealed reports yet</b><span>Nothing has closed the loop for this type yet.</span></div>
@else
<div class="tbl-wrap">
  <table>
    <thead>
      <tr>
        <th>Premises</th>
        <th>Inspected</th>
        <th>Assignment due</th>
        <th>Sealed</th>
        <th class="num">Days late</th>
        <th class="num">Mark</th>
      </tr>
    </thead>
    <tbody>
      @foreach($reports as $r)
        <tr>
          <td><strong>{{ $r['inspection']->entity->name ?? '—' }}</strong></td>
          <td style="font-size:12.5px">{{ $r['inspection']->inspection_date->format('j M Y') }}</td>
          <td style="font-size:12.5px">{{ $r['assignment']->due_on->format('j M Y') }}</td>
          <td style="font-size:12.5px">{{ $r['sealedAt']->format('j M Y, H:i') }}</td>
          <td class="num">
            @if($r['daysLate'] > 0)
              <span class="pill poor">{{ $r['daysLate'] }}</span>
            @else
              <span class="pill good">0</span>
            @endif
          </td>
          <td class="num"><strong>{{ $r['mark'] }}</strong></td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div>
@endif

@endsection
