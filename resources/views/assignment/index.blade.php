@extends('layouts.app')
@section('title', 'Assignments')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Inspection &middot; Work Plan</div>
    <h2>Assignments</h2>
    <p>What has been given out, what you hold, and &mdash; day by day &mdash; how far each
       one has gone: drafted, team-signed, or sealed by the Director.</p>
  </div>
  <div class="head-actions">
    {{-- The same work read the other way round: by period rather than by
         owner, laid out day by day, and - for the City of Kigali's own
         offices - across every district at once. --}}
    <a href="{{ route('workplan') }}" class="btn btn-ghost">Work plan</a>
    @if($canAssign)
      <a href="{{ route('staff.index') }}" class="btn btn-ghost">Monitor</a>
      <a href="{{ route('assignment.create') }}" class="btn btn-primary">Assign work</a>
    @endif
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
      <label for="type">Activity</label>
      <select name="type" id="type">
        <option value="">Any activity</option>
        @foreach($types as $groupLabel => $group)
          <optgroup label="{{ $groupLabel }}">
            @foreach($group as $code => $name)
              <option value="{{ $code }}" @selected($filters['type'] === $code)>{{ $name }}</option>
            @endforeach
          </optgroup>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="inspector">Inspector</label>
      <input type="text" name="inspector" id="inspector" value="{{ $filters['inspector'] }}" placeholder="Name">
    </div>

    <div class="fb-group">
      <label for="status">Status</label>
      <select name="status" id="status">
        <option value="">Any status</option>
        <option value="pending" @selected($filters['status'] === 'pending')>Pending</option>
        <option value="completed" @selected($filters['status'] === 'completed')>Completed</option>
        <option value="submitted" @selected($filters['status'] === 'submitted')>Submitted</option>
        <option value="sealed" @selected($filters['status'] === 'sealed')>Sealed</option>
      </select>
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
      <a href="{{ route('assignment.index') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

@if($rows->isEmpty())
  <div class="empty">
    <b>Nothing here yet</b>
    <span>
      @if($active)
        Nothing matches this filter. <a href="{{ route('assignment.index') }}">Reset it</a> to see everything again.
      @elseif($canAssign)
        Nothing given out or held yet &mdash; <a href="{{ route('assignment.create') }}">assign some work</a> to start.
      @else
        No work is assigned to you.
      @endif
    </span>
  </div>
@else
<div class="tbl-wrap">
  <table class="asg">
    <thead>
      <tr>
        <th>Day</th>
        <th>Activity</th>
        <th>Team</th>
        <th>Area</th>
        <th>Status</th>
        <th style="text-align:center">Completed</th>
        <th>Due</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      @foreach($rows as $row)
        @php
          $a = $row['assignment'];
          $type = \App\Http\Controllers\InspectionTypeController::resolve($a->type_code);
          $statusTone = [
            'pending'   => 'muted',
            'completed' => 'weak',
            'submitted' => 'fair',
            'sealed'    => 'good',
          ][$row['status']];
        @endphp
        <tr class="{{ $row['overdue'] ? 'overdue' : '' }}">
          <td style="font-size:12.5px;white-space:nowrap">
            @if($a->starts_on->equalTo($a->due_on))
              {{ $a->starts_on->format('j M Y') }}
            @else
              {{ $a->starts_on->format('j M') }} &ndash; {{ $a->due_on->format('j M Y') }}
            @endif
          </td>
          <td>
            <a href="{{ route('assignment.show', $a) }}" class="asg-link">{{ $type['name'] }}</a>
            @if($a->parent_id)<br><span class="mini">Share of a larger assignment</span>@endif
          </td>
          <td style="font-size:12.5px">
            {{ $a->members->pluck('name')->implode(', ') }}
          </td>
          <td style="font-size:12.5px">{{ $a->areaLabel() }}</td>
          <td><span class="pill {{ $statusTone }}">{{ Str::headline($row['status']) }}</span></td>
          <td style="text-align:center"><b>{{ $row['completed'] }}</b></td>
          <td style="font-size:12.5px;white-space:nowrap">
            {{ $a->due_on->format('j M Y') }}
            @if($row['overdue'])
              <br><span class="mini late">Overdue</span>
            @endif
          </td>
          <td style="text-align:right">
            <a href="{{ route('assignment.show', $a) }}" class="btn btn-ghost btn-sm">View</a>
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div>
@endif

@endsection

@push('styles')
<style>
  .asg th{font-size:11px;text-transform:uppercase;letter-spacing:.3px;color:var(--tertiary);
          padding:8px 6px;border-bottom:2px solid var(--border)}
  .asg td{padding:9px 6px;border-bottom:1px solid var(--border);font-size:13px;vertical-align:middle}
  .asg-link{font-weight:700;color:var(--blue);text-decoration:none}
  .asg-link:hover{text-decoration:underline}
  .mini{color:var(--tertiary);font-size:11.5px;display:block;margin-top:2px}
  .mini.late{color:var(--danger);font-weight:600}
  .empty{text-align:center;color:var(--tertiary);padding:30px}
  .pill{display:inline-block;padding:0 10px;border-radius:12px;font-weight:600;
        font-size:12px;line-height:24px;white-space:nowrap}
  .pill.good{background:#e3f5e9;color:#1a7a3a}
  .pill.weak{background:#fff3d6;color:#8a6d00}
  .pill.fair{background:#e5f0fb;color:#1a5a8a}
  .pill.poor{background:#fde8e8;color:#b71c1c}
  .pill.muted{background:var(--canvas);color:var(--tertiary)}

  .fb-group input[type=text]{width:100%;padding:8px 11px;border:1px solid var(--border);
             font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}

  tr.overdue td{background:#FFF8F7}
</style>
@endpush
