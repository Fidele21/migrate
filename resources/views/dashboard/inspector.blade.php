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
    {{-- The one button on this page - My Box is already in the
         topbar on every page, and Assign is in the sidebar, so
         neither needs a second door here too. --}}
    @can('inspection.create')
      @include('partials.inspect-button')
    @endcan
  </div>
</div>

{{-- ══════════ Today's task ══════════
     What a Director dispatched to this officer, covering today - the
     one thing meant to answer "what do I do now" without having to go
     looking for it. See DashboardController::inspector(). --}}
@if($todaysTasks->isNotEmpty())
  @foreach($todaysTasks as $t)
    @php $a = $t['assignment']; @endphp
    <section class="task-card">
      <div class="task-top">
        <div>
          <span class="task-eyebrow">Today's task</span>
          <h3>{{ $t['typeName'] }}</h3>
          <div class="task-meta">
            Assigned by {{ $a->assigner->name ?? 'the office' }}
            @if($a->areaLabel() !== '—') &middot; {{ $a->areaLabel() }} @endif
            &middot; due {{ $a->due_on->isToday() ? 'today' : $a->due_on->format('j M Y') }}
          </div>
        </div>
        <div class="task-actions">
          <a href="{{ route('entity.add', $a->type_code) }}" class="btn btn-success">Start inspection</a>
          <a href="{{ route('assignment.show', $a) }}" class="btn btn-ghost btn-sm">Details</a>
        </div>
      </div>

      @if($a->instructions)
        <p class="task-instructions">{{ $a->instructions }}</p>
      @endif

      @if($t['share'] > 1)
        <div class="task-progress">
          <div class="track"><div class="fill good" style="width:{{ $t['progress'] }}%"></div></div>
          <span>{{ $t['done'] }} of {{ $t['share'] }} done</span>
        </div>
      @endif
    </section>
  @endforeach
@else
  <section class="task-card none">
    <h3>No task assigned for today</h3>
    <p>Nothing has been dispatched to you for today. You can still start an inspection whenever one is needed.</p>
  </section>
@endif

{{-- ══════════ Filter bar ══════════
     Narrows "Continue where you left off", "My recent inspections" and
     the two panels beside them below - one filter, read by the lists and
     the charts alike, see DashboardController::inspector(). The tiles
     above stay the officer's true totals regardless: a filter narrows
     what is shown, not what has actually happened. --}}
<form method="get" class="fbar" id="fpanel"
      data-sector="{{ $filters['sector'] }}" data-cell="{{ $filters['cell'] }}">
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
      {{-- Every activity that stands on its own, then each grouped one
           under its own heading. Hygiene Inspection is the six chapters
           of the hygiene instructions and wastewater management: all of
           them together at the top of the group, because "my hygiene
           work" is the question an officer asks far more often than any
           one chapter, and each on its own under that. See
           ActivityFilter. --}}
      <select name="type" id="type">
        <option value="">Any type</option>

        @foreach($plainTypes as $code => $name)
          <option value="{{ $code }}" @selected($filters['type'] === $code)>{{ $name }}</option>
        @endforeach

        @foreach($typeGroups as $token => $group)
          <optgroup label="{{ $group['label'] }}">
            <option value="{{ $token }}" @selected($filters['type'] === $token)>
              All {{ strtolower($group['label']) }}s
            </option>
            @foreach(\App\Services\ActivityFilter::members($token) as $code => $name)
              @if(isset($types[$code]))
                <option value="{{ $code }}" @selected($filters['type'] === $code)>{{ $name }}</option>
              @endif
            @endforeach
          </optgroup>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="upi">UPI</label>
      <input type="text" name="upi" id="upi" value="{{ $filters['upi'] }}" placeholder="Parcel number">
    </div>

    {{-- One compact field rather than two - From and To behind a
         single button, the same date-popover every other filter bar
         in the app already uses, so the row stays one line. --}}
    <div class="fb-group date-field">
      <label for="date-btn">Dates</label>
      <button type="button" class="date-btn" id="date-btn" aria-expanded="false">
        <span>
          @if($filters['from'] || $filters['to'])
            {{ $filters['from'] ? \Carbon\Carbon::parse($filters['from'])->format('j M') : 'Any' }}
            &ndash;
            {{ $filters['to'] ? \Carbon\Carbon::parse($filters['to'])->format('j M') : 'now' }}
          @else
            Any date
          @endif
        </span>
        <i>&#9662;</i>
      </button>
      <div class="date-pop" id="date-pop">
        <div class="dp-custom" style="border-top:none">
          <div class="dp-row">
            <label for="from">From</label>
            <input type="date" name="from" id="from" max="{{ date('Y-m-d') }}" value="{{ $filters['from'] }}">
          </div>
          <div class="dp-row">
            <label for="to">To</label>
            <input type="date" name="to" id="to" max="{{ date('Y-m-d') }}" value="{{ $filters['to'] }}">
          </div>
          <button type="button" class="btn btn-primary btn-sm dp-apply" id="date-apply">Apply</button>
        </div>
      </div>
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('dashboard') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

{{-- Each count opens what it counted. Mean compliance is not dropped,
     it moves to "By inspection type" below, broken down the way it is
     actually useful - one figure per activity, not one figure
     covering activities that score on completely different things. --}}
<div class="stats">
  <a class="stat y" href="{{ route('mywork', 'drafts') }}"><b>{{ $mine['drafts'] }}</b><span>My drafts</span></a>
  <a class="stat r" href="{{ route('mywork', 'returned') }}"><b>{{ $returned }}</b><span>Returned to me</span></a>
  <a class="stat t" href="{{ route('mywork', 'reviewers') }}"><b>{{ $inReview }}</b><span>With reviewers</span></a>
  <a class="stat" href="{{ route('mywork', 'month') }}"><b>{{ $mine['this_month'] }}</b><span>Completed this month</span></a>
  <a class="stat g" href="{{ route('mywork', 'completed') }}"><b>{{ $mine['completed'] }}</b><span>Completed in total</span></a>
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

  {{-- ---------- By inspection type: what you have actually done,
       split the way your work is actually split - choosing a row
       narrows every other list on the page to that one activity. ---------- --}}
  <section>
    <h3>By inspection type</h3>
    <div class="desc">Completed, with your own mean compliance</div>
    @forelse($byType as $t)
      <a href="{{ route('dashboard', ['type' => $t['code']]) }}" class="row" style="text-decoration:none;color:inherit">
        <div class="nm">{{ $t['name'] }}<small>{{ $t['count'] }} {{ Str::plural('visit', $t['count']) }}</small></div>
        <div class="track"><div class="fill {{ \App\Services\InspectionStats::band($t['compliance']) }}"
             style="width:{{ $t['compliance'] }}%"></div></div>
        <div class="v">{{ $t['compliance'] }}%</div>
      </a>
    @empty
      <div class="empty" style="padding:30px">
        <b>No completed inspections yet</b>
        <span>Your work will appear here, split by activity.</span>
      </div>
    @endforelse
  </section>
</div>

{{-- ---------- Documents: the letter and the report an inspection
     turns into, from visits you were actually on - one compact card,
     not two, since both read the same four stages. ---------- --}}
<section class="docs-card">
  <h3>Letters &amp; reports</h3>
  <div class="desc">From inspections you were on</div>
  <div class="docs-grid">
    <div class="docs-col">
      <div class="docs-col-label">Letters</div>
      <div class="docs-figs">
        <a href="{{ route('mywork', 'drafts') }}"><b>{{ $letters['draft'] }}</b><span>Draft</span></a>
        <a href="{{ route('mywork', 'reviewers') }}"><b>{{ $letters['review'] }}</b><span>Review</span></a>
        <a class="{{ $letters['returned'] ? 'r' : '' }}" href="{{ route('mywork', 'returned') }}"><b>{{ $letters['returned'] }}</b><span>Returned</span></a>
        <a class="g" href="{{ route('mybox') }}"><b>{{ $letters['issued'] }}</b><span>Issued</span></a>
      </div>
    </div>
    <div class="docs-col">
      <div class="docs-col-label">Reports</div>
      <div class="docs-figs">
        <a href="{{ route('mywork', 'drafts') }}"><b>{{ $reports['draft'] }}</b><span>Draft</span></a>
        <a href="{{ route('mywork', 'reviewers') }}"><b>{{ $reports['review'] }}</b><span>Review</span></a>
        <a class="{{ $reports['returned'] ? 'r' : '' }}" href="{{ route('mywork', 'returned') }}"><b>{{ $reports['returned'] }}</b><span>Returned</span></a>
        <a class="g" href="{{ route('mybox') }}"><b>{{ $reports['issued'] }}</b><span>Sealed</span></a>
      </div>
    </div>
  </div>
</section>

@endsection

@push('styles')
<style>
  /* ═══════ Minimize space - a working dashboard, not a report ═══════
     Every rule below only tightens what the shared layout already
     defines (less padding, smaller gaps) - nothing here changes any
     other page, since a pushed stylesheet only loads where it is
     pushed from. */
  .page-head{margin-bottom:12px}
  .page-head h2{font-size:22px}
  .stats{gap:8px;margin-bottom:12px}
  .stat{padding:10px 12px}
  .stat b{font-size:19px}
  .stat span{font-size:9.5px}
  section{padding:14px 16px;margin-bottom:12px}
  h3{font-size:13.5px;margin-bottom:2px}
  .desc{font-size:11.5px;margin-bottom:8px}
  .grid2{gap:12px}
  .row{padding:5px 0}
  .track{height:14px}
  .tbl-wrap{margin:0 -16px;padding:0 16px}
  th,td{padding:7px 10px!important}

  section.urgent{border-left:4px solid var(--warning)}

  /* The whole bar fits one row at a normal desktop width now that
     From/To share one field - these just trim the floor a little
     further so it stays one row sooner rather than later. */
  .fbar{padding:10px 16px;gap:14px}
  .fb-fields{gap:10px}
  .fb-group{min-width:112px}
  .fb-group input[type=text],.fb-group input[type=date]{width:100%;padding:8px 11px;
             border:1px solid var(--border);font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}

  /* ═══════ Today's task ═════ */
  .task-card{background:var(--white);box-shadow:var(--shadow-sm);border-left:4px solid var(--success);
             padding:12px 16px;margin-bottom:12px}
  .task-card.none{border-left-color:var(--border)}
  .task-card.none h3{margin-bottom:3px}
  .task-card.none p{font-size:12.5px;color:var(--body-text);margin:0}
  .task-top{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap}
  .task-eyebrow{display:block;font-family:var(--f-head);font-size:9.5px;font-weight:700;letter-spacing:1px;
               text-transform:uppercase;color:var(--success);margin-bottom:2px}
  .task-top h3{margin-bottom:3px}
  .task-meta{font-size:12px;color:var(--body-text)}
  .task-actions{display:flex;gap:8px;flex-shrink:0}
  .task-instructions{font-size:12.5px;color:var(--ink);background:var(--canvas);padding:8px 12px;
                     margin:10px 0 0;border-left:3px solid var(--border)}
  .task-progress{display:flex;align-items:center;gap:12px;margin-top:10px}
  .task-progress .track{flex:1;height:7px;background:var(--canvas);overflow:hidden}
  .task-progress .fill{height:100%}
  .task-progress span{font-size:11px;color:var(--tertiary);font-family:var(--f-head);
                      font-weight:600;white-space:nowrap}

  /* ═══════ Documents: one card, two columns, eight figures ═══════ */
  .docs-card{margin-bottom:0}
  .docs-grid{display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-top:4px}
  .docs-col{border-left:3px solid var(--border);padding-left:12px}
  .docs-col-label{font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.8px;
                  text-transform:uppercase;color:var(--tertiary);margin-bottom:7px}
  .docs-figs{display:grid;grid-template-columns:repeat(4,1fr);gap:7px}
  .docs-figs a{display:block;text-align:center;text-decoration:none;color:inherit;
              background:var(--canvas);padding:7px 2px;transition:background .15s}
  .docs-figs a:hover{background:var(--border)}
  .docs-figs a.r{background:rgba(231,76,60,.08)}
  .docs-figs a.g{background:rgba(76,175,80,.08)}
  .docs-figs a b{display:block;font-family:var(--f-head);font-size:16px;font-weight:800;color:var(--ink)}
  .docs-figs a.r b{color:var(--danger)}
  .docs-figs a.g b{color:var(--success)}
  .docs-figs a span{display:block;font-size:9px;font-family:var(--f-head);font-weight:600;
                    letter-spacing:.3px;text-transform:uppercase;color:var(--tertiary);margin-top:1px}
  @media(max-width:620px){.docs-grid{grid-template-columns:1fr}}
</style>
@endpush
