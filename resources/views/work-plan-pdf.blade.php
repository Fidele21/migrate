{{--
  The work plan, landscape, for printing and signing off.

  Deliberately the same nine columns in the same order as the screen and
  the spreadsheet: a Director who reads the plan on the platform, prints
  it for a meeting and opens the export in Excel should be looking at
  one document three times, not three documents.

  TCPDF's HTML is a small subset - no flexbox, no grid, no border-collapse.
  Layout is tables with width attributes and the few properties it honours.
--}}
@php
  $letterhead = \App\Services\Branding::letterhead();
  $mark       = \App\Services\Branding::embedded();

  $applied = collect([
    $filters['district'] ? 'District: ' . $filters['district'] : null,
    $filters['type']     ? 'Activity: ' . \App\Http\Controllers\InspectionTypeController::resolve($filters['type'])['name'] : null,
    $filters['officer']  ? 'Officer: ' . $filters['officer'] : null,
  ])->filter();
@endphp

<style>
  .crest{ text-align: center; }
  .org  { text-align: center; font-size: 7.5pt; font-weight: bold; color: #606874; }
  .city { text-align: center; font-size: 13pt; font-weight: bold; color: #34A8DB; }
  h1   { font-size: 13pt; font-weight: bold; color: #34A8DB; text-align: center; }
  .unit{ font-size: 8.5pt; color: #606874; text-align: center; }
  .ref { text-align: center; font-size: 8pt; color: #606874; }
  table{ font-size: 7pt; }
  th   { background-color: #f2f4f7; font-weight: bold; font-size: 6.5pt; color: #606874; }
  .sn  { text-align: center; color: #606874; }
  .n   { text-align: right; }
  .b   { font-weight: bold; }
  .small { font-size: 6.5pt; color: #606874; }
  .late  { color: #C62828; font-weight: bold; }
  .good  { color: #1A7A3A; font-weight: bold; }
  .foot  { font-size: 6.5pt; color: #606874; text-align: center; }
</style>

{{-- Centred, not ranged left as on a letter: a work plan is a schedule
     tabled at a meeting, and the arms belong over the middle of it. --}}
<div class="crest">
  @if($letterhead)
    <img src="{{ $letterhead }}" width="520">
  @elseif($mark)
    <img src="{{ $mark }}" width="56">
  @endif
</div>
<div class="org">REPUBLIC OF RWANDA</div>
<div class="city">CITY OF KIGALI</div>
<div class="unit">Inspection Unit &mdash; Planned Inspections</div>

<h1>INSPECTION WORK PLAN &mdash; {{ mb_strtoupper($period->label) }}</h1>

<div class="ref">
  {{ $period->span }}
  <br>
  {{ $summary['tasks'] }} {{ \Illuminate\Support\Str::plural('task', $summary['tasks']) }} &middot;
  {{ $summary['planned'] }} {{ \Illuminate\Support\Str::plural('visit', $summary['planned']) }} to make &middot;
  {{ $summary['recorded'] }} recorded &middot;
  {{ $summary['sealed'] }} sealed &middot;
  {{ $summary['officers'] }} {{ \Illuminate\Support\Str::plural('officer', $summary['officers']) }}
  @if($summary['overdue'] > 0)
    &middot; <span class="late">{{ $summary['overdue'] }} past due</span>
  @endif
  <br>
  Ordered by {{ \Illuminate\Support\Str::lower(\App\Http\Controllers\WorkPlanController::SORTS[$sort]) }}@if($applied->isNotEmpty()), filtered &mdash; {{ $applied->implode(' &middot; ') }}@endif
</div>

<br>

@if($rows->isEmpty())
  <div class="ref">No work is planned over these dates.</div>
@else
<table border="1" cellpadding="2">
  <tr>
    <th width="4%">S/N</th>
    <th width="11%">Date</th>
    <th width="16%">Activity</th>
    <th width="19%">Assigned to</th>
    <th width="13%">Location</th>
    <th width="6%">Target</th>
    <th width="7%">Sealed</th>
    <th width="11%">Status</th>
    <th width="13%">Planned by</th>
  </tr>

  @foreach($rows as $row)
    @php $a = $row['assignment']; @endphp
    <tr>
      <td class="sn">{{ $loop->iteration }}</td>
      <td>
        @if($row['oneDay'])
          {{ $a->starts_on->format('j M Y') }}
        @else
          {{ $a->starts_on->format('j M') }} &ndash; {{ $a->due_on->format('j M Y') }}
          <br><span class="small">{{ $row['days'] }} days</span>
        @endif
      </td>
      <td>
        <span class="b">{{ $row['type']['name'] }}</span>
        <br><span class="small">{{ $row['type']['group'] ?? '' }}</span>
        @if($a->parent_id)
          <br><span class="small">Share of {{ $a->parent->assigner->name ?? 'a larger task' }}&rsquo;s task</span>
        @endif
      </td>
      <td>
        @foreach($a->members as $m)
          {{ $m->name }}<span class="small"> &middot; {{ $m->roles->pluck('name')->first() ?? '—' }}</span>@if(! $loop->last)<br>@endif
        @endforeach
        @if($row['delegated'] > 0)
          <br><span class="small">{{ $row['delegated'] }} of {{ $row['target'] }} passed further down</span>
        @endif
      </td>
      <td>{{ $a->areaLabel() }}</td>
      <td class="n">
        <span class="b">{{ $row['target'] }}</span>
        @if($row['delegated'] > 0)
          <br><span class="small">{{ $row['ownTarget'] }} here</span>
        @endif
      </td>
      <td class="n {{ $row['sealed'] >= $row['target'] ? 'good' : '' }}">
        {{ $row['sealed'] }} / {{ $row['target'] }}
      </td>
      <td>
        {{ \Illuminate\Support\Str::headline($row['status']) }}
        @if($row['overdue'])<br><span class="late">Overdue</span>@endif
      </td>
      <td>
        {{ $a->assigner->name ?? '—' }}
        <br><span class="small">{{ $a->assigner?->roles->pluck('name')->first() ?? '' }}</span>
      </td>
    </tr>
  @endforeach

</table>

@endif

<br><br>
<table border="0" cellpadding="2">
  <tr>
    <td width="33%" class="small">Drawn up / read by<br><br>...........................................<br>{{ $officer->name ?? '' }}</td>
    <td width="33%" class="small">Approved by<br><br>...........................................<br>&nbsp;</td>
    <td width="34%" class="small">Date<br><br>...........................................<br>&nbsp;</td>
  </tr>
</table>

<br>
<div class="foot">
  City of Kigali IDMS (Inspection Data Management System) &middot;
  printed {{ $printedAt->format('j M Y, H:i') }}
</div>
