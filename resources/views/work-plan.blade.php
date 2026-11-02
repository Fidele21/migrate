@extends('layouts.app')
@section('title', 'Inspection Work Plan')

@php
  /* Named in full rather than imported: a Blade view is compiled into
     the middle of a PHP file, where a use statement is not valid. */
  $scales = \App\Support\PlanPeriod::SCALES;
  $sorts  = \App\Http\Controllers\WorkPlanController::SORTS;

  $me = auth()->user();

  /* Every control on this page keeps whatever else is already chosen -
     stepping a week forward must not quietly drop the activity filter,
     and changing the activity must not throw the reader back to today.
     The two export links carry the same, so a file is what was on
     screen rather than a fresh unfiltered plan. */
  $carry = request()->query();
  $link  = fn (array $over) => route('workplan', array_merge($carry, $over));
  $clear = $link(['type' => null, 'district' => null, 'officer' => null]);
  $file  = fn (string $format) => route('workplan.export', array_merge($carry, ['format' => $format]));

  $tones = [
    'pending'   => 'muted',
    'completed' => 'weak',
    'submitted' => 'fair',
    'sealed'    => 'good',
  ];

  $stepNames = [
    \App\Support\PlanPeriod::DAY     => 'day',
    \App\Support\PlanPeriod::WEEK    => 'week',
    \App\Support\PlanPeriod::MONTH   => 'month',
    \App\Support\PlanPeriod::QUARTER => 'quarter',
  ];
  $step = $stepNames[$period->scale];

  /* Against the field total, not the sum of every level's target - see
     the note on counting once in WorkPlanController. */
  $planned = max(1, $summary['planned']);
  $pctDone = (int) round(100 * min($summary['recorded'], $planned) / $planned);
  $pctSeal = (int) round(100 * min($summary['sealed'], $planned) / $planned);
@endphp

@section('content')

<div class="page-head wp-head">
  <div>
    <div class="crumb">
      Inspection &middot;
      @if($me->mayAssignWork())
        <a href="{{ route('assignment.index') }}">Assign</a> &middot;
      @endif
      Work Plan
    </div>
    <h2>Inspection Work Plan</h2>
  </div>
  <div class="head-actions">
    <a href="{{ $file('csv') }}" class="btn btn-ghost btn-sm">Excel</a>
    <a href="{{ $file('pdf') }}" class="btn btn-ghost btn-sm">PDF</a>
    <button type="button" class="btn btn-ghost btn-sm" onclick="window.print()">Print</button>
    @if($me->mayAssignWork())
      <a href="{{ route('assignment.create') }}" class="btn btn-primary btn-sm">Assign work</a>
    @else
      <a href="{{ route('mybox') }}" class="btn btn-ghost btn-sm">My Box</a>
    @endif
  </div>
</div>

{{-- ══════════ The period, then the filters ══════════
     The scale is chosen and then walked, as plain links, so a
     particular week of the plan has an address that can be sent to
     somebody. Nothing here is pressed to take effect: the shared bar
     script (layouts.app) submits the form the moment a control changes
     - a select on change, the officer field on Enter or when it loses
     focus, the date on pick - so the Apply button below is inside
     <noscript>, for a browser that cannot do any of that. --}}
<div class="wp-bar">
  <div class="wp-period">
    <div class="wp-scales" role="group" aria-label="How wide a period to read">
      @foreach($scales as $key => $label)
        <a href="{{ $link(['scale' => $key, 'on' => $period->anchor()]) }}"
           class="wp-scale {{ $period->scale === $key ? 'on' : '' }}"
           @if($period->scale === $key) aria-current="true" @endif>{{ $label }}</a>
      @endforeach
    </div>

    <div class="wp-walk">
      <a class="wp-step" href="{{ $link(['on' => $period->previous()]) }}"
         title="The {{ $step }} before" aria-label="Previous {{ $step }}">&lsaquo;</a>
      <div class="wp-when">
        <b>{{ $period->label }}</b>
        <span>{{ $period->span }}</span>
      </div>
      <a class="wp-step" href="{{ $link(['on' => $period->next()]) }}"
         title="The {{ $step }} after" aria-label="Next {{ $step }}">&rsaquo;</a>
    </div>

    @if($period->isCurrent())
      <span class="wp-now">Current {{ $step }}</span>
    @else
      <a class="wp-today" href="{{ $link(['on' => now()->toDateString()]) }}">Back to today</a>
    @endif
  </div>

  <form method="get" class="wp-filters" id="fpanel">
    <input type="hidden" name="scale" value="{{ $period->scale }}">

    <div class="fb-fields">
      <div class="fb-group">
        <label for="sort">Order by</label>
        <select name="sort" id="sort">
          @foreach($sorts as $key => $label)
            <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
          @endforeach
        </select>
      </div>

      <div class="fb-group wp-wide">
        <label for="type">Activity</label>
        <select name="type" id="type">
          <option value="">Any activity</option>
          @foreach($types as $groupLabel => $set)
            <optgroup label="{{ $groupLabel }}">
              @foreach($set as $code => $name)
                <option value="{{ $code }}" @selected($filters['type'] === $code)>{{ $name }}</option>
              @endforeach
            </optgroup>
          @endforeach
        </select>
      </div>

      @if($scope === 'city')
        <div class="fb-group">
          {{-- Deliberately not id="district": the shared filter-bar script
               treats that id as part of its district/sector/cell cascade
               and leaves it unbound where the other two are absent. --}}
          <label for="plan-district">District</label>
          <select name="district" id="plan-district">
            <option value="">All districts</option>
            @foreach($districts as $d)
              <option value="{{ $d->name }}" @selected($filters['district'] === $d->name)>{{ $d->name }}</option>
            @endforeach
          </select>
        </div>
      @endif

      <div class="fb-group">
        <label for="officer">Officer</label>
        <input type="text" name="officer" id="officer" value="{{ $filters['officer'] }}" placeholder="Any officer">
      </div>

      <div class="fb-group">
        <label for="on">Jump to</label>
        <input type="date" name="on" id="on" value="{{ $period->anchor() }}">
      </div>

      <div class="fb-group fb-end">
        <noscript><button type="submit" class="btn btn-secondary btn-sm">Apply</button></noscript>
        <a href="{{ $clear }}" class="fb-reset {{ $active ? 'live' : '' }}">
          Reset @if($active)<i>{{ $active }}</i>@endif
        </a>
      </div>
    </div>
  </form>
</div>

{{-- ══════════ The period at a glance ══════════
     Each card carries what it counts and the figure as data attributes:
     a card is a piece of design and gets reworked, and what is checked
     of it should be the figure rather than the markup around it. --}}
<div class="wp-metrics">
  <div class="wp-m" data-metric="tasks" data-value="{{ $summary['tasks'] }}">
    <span class="wp-m-cap">Tasks planned</span>
    <b class="wp-m-val">{{ $summary['tasks'] }}</b>
    <span class="wp-m-foot">{{ $summary['pending'] > 0 ? $summary['pending'] . ' not yet begun' : 'all under way' }}</span>
  </div>

  <div class="wp-m is-field" data-metric="planned" data-value="{{ $summary['planned'] }}">
    <span class="wp-m-cap">Visits to make</span>
    <b class="wp-m-val">{{ $summary['planned'] }}</b>
    <span class="wp-m-foot">field total, counted once</span>
  </div>

  <div class="wp-m is-live" data-metric="recorded" data-value="{{ $summary['recorded'] }}">
    <span class="wp-m-cap">Visits recorded</span>
    <b class="wp-m-val">{{ $summary['recorded'] }}</b>
    <span class="wp-m-foot">{{ $pctDone }}% of the plan</span>
  </div>

  <div class="wp-m is-done" data-metric="sealed" data-value="{{ $summary['sealed'] }}">
    <span class="wp-m-cap">Sealed by the Director</span>
    <b class="wp-m-val">{{ $summary['sealed'] }}</b>
    <span class="wp-m-foot">{{ $pctSeal }}% of the plan</span>
  </div>

  <div class="wp-m" data-metric="officers" data-value="{{ $summary['officers'] }}">
    <span class="wp-m-cap">Officers deployed</span>
    <b class="wp-m-val">{{ $summary['officers'] }}</b>
    <span class="wp-m-foot">
      @if($scope === 'city')
        across {{ $summary['districts'] }} {{ Str::plural('district', $summary['districts']) }}
      @else
        {{ $me->district->name ?? 'your area' }}
      @endif
    </span>
  </div>

  @if($summary['overdue'] > 0)
    <div class="wp-m is-late" data-metric="overdue" data-value="{{ $summary['overdue'] }}">
      <span class="wp-m-cap">Past due</span>
      <b class="wp-m-val">{{ $summary['overdue'] }}</b>
      <span class="wp-m-foot">not met by the date set</span>
    </div>
  @endif
</div>

@if($rows->isEmpty())
  <div class="empty">
    <b>Nothing planned for {{ $period->label }}</b>
    <span>
      @if($active)
        Nothing in this period matches the filter.
        <a href="{{ $clear }}">Reset it</a> to see the whole plan.
      @elseif($scope === 'own')
        No work has been assigned to you over these dates. Step to another
        {{ $step }} above, or widen the period.
      @elseif($me->mayAssignWork())
        No work has been given out over these dates &mdash;
        <a href="{{ route('assignment.create') }}">assign some</a> to start the plan.
      @else
        No work has been planned over these dates.
      @endif
    </span>
  </div>
@else

{{-- ══════════ The plan ══════════
     One plain table, ordered, and nothing in it but text and figures.
     No band over each day's rows - the Date column already carries the
     date - and no bars in the cells: this is a schedule that is read
     across, printed and signed off, and a drawn meter beside a figure
     tells a reader nothing the figure has not already told them, while
     costing the column the width its text needs. The columns and their
     order are the same here, in the spreadsheet and in the PDF. --}}
<section class="wp-plan">
  <div class="wp-plan-head">
    <h3>Planned inspections</h3>
    <span>{{ $period->label }} &middot; {{ $period->span }} &middot;
      ordered by {{ Str::lower($sorts[$sort]) }}</span>
  </div>

  <div class="tbl-wrap">
    <table class="wp-tbl">
      <thead>
        <tr>
          <th scope="col" class="sn">#</th>
          <th scope="col">Date</th>
          <th scope="col">Activity</th>
          <th scope="col">Assigned to</th>
          <th scope="col">Location</th>
          <th scope="col" class="n">Target</th>
          <th scope="col" class="n">Sealed</th>
          <th scope="col">Status</th>
          <th scope="col">Planned by</th>
          <th scope="col"><span class="sr">Open</span></th>
        </tr>
      </thead>
      <tbody>
        @foreach($rows as $row)
          @php $a = $row['assignment']; @endphp
          <tr class="{{ $loop->even ? 'alt' : '' }} {{ $row['overdue'] ? 'is-late' : '' }} {{ $row['isMine'] ? 'is-mine' : '' }}">
            <td class="sn">{{ $loop->iteration }}</td>

            <td class="wp-date">
              @if($row['oneDay'])
                {{ $a->starts_on->format('j M Y') }}
              @else
                {{ $a->starts_on->format('j M') }} &ndash; {{ $a->due_on->format('j M Y') }}
                <span class="sub">{{ $row['days'] }} days</span>
              @endif
              @if($a->starts_on->isToday())<span class="sub tdy">Today</span>@endif
            </td>

            <td>
              <a href="{{ route('assignment.show', $a) }}" class="wp-act">{{ $row['type']['name'] }}</a>
              <span class="sub">{{ $row['type']['group'] ?? '' }}</span>
              @if($a->parent_id)
                <span class="sub">Share of {{ $a->parent->assigner->name ?? 'a larger task' }}&rsquo;s task</span>
              @endif
            </td>

            <td>
              @foreach($a->members as $m)
                <span class="wp-who">{{ $m->name }}<i>{{ $m->roles->pluck('name')->first() ?? '—' }}</i></span>
              @endforeach
              @if($row['delegated'] > 0)
                <span class="sub down">{{ $row['delegated'] }} of {{ $row['target'] }} passed further down</span>
              @endif
            </td>

            <td class="wp-where">{{ $a->areaLabel() }}</td>

            <td class="n">
              <b>{{ $row['target'] }}</b>
              @if($row['delegated'] > 0)<span class="sub">{{ $row['ownTarget'] }} here</span>@endif
            </td>

            <td class="n">
              <b @class(['met' => $row['sealed'] >= $row['target']])>{{ $row['sealed'] }}</b>
              <span class="sub">of {{ $row['target'] }}</span>
            </td>

            <td class="wp-stand">
              <span class="pill {{ $tones[$row['status']] }}">{{ Str::headline($row['status']) }}</span>
              @if($row['overdue'])<span class="pill poor">Overdue</span>@endif
              @if($row['isMine'])<span class="pill mine">Yours</span>@endif
            </td>

            <td>
              <span class="wp-who">{{ $a->assigner->name ?? '—' }}<i>{{ $a->assigner?->roles->pluck('name')->first() ?? '' }}</i></span>
            </td>

            <td class="wp-go">
              <a href="{{ route('assignment.show', $a) }}"
                 title="Open this task" aria-label="Open {{ $row['type']['name'] }}">View</a>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>

</section>
@endif

@endsection

@push('styles')
<style>
  /* Everything here is prefixed wp- so nothing collides with the shared
     .stat/.pcard/.row rules in the layout. */

  .wp-head{margin-bottom:14px}

  /* ══════ Period and filters, one card ══════ */
  .wp-bar{background:var(--white);box-shadow:var(--shadow-sm);border-top:3px solid var(--primary);
          margin-bottom:12px}

  .wp-period{display:flex;align-items:center;gap:16px;flex-wrap:wrap;
             padding:9px 14px;border-bottom:1px solid var(--border)}

  .wp-scales{display:inline-flex;border:1px solid var(--border);flex-shrink:0}
  .wp-scale{font-family:var(--f-head);font-size:10.5px;font-weight:600;letter-spacing:.8px;
            text-transform:uppercase;padding:7px 14px;color:var(--tertiary);
            text-decoration:none;background:var(--white);transition:background .15s,color .15s}
  .wp-scale+.wp-scale{border-left:1px solid var(--border)}
  .wp-scale:hover{background:var(--canvas);color:var(--primary)}
  .wp-scale.on{background:var(--primary);color:var(--white)}

  .wp-walk{display:flex;align-items:center;gap:10px;margin:0 auto}
  .wp-step{width:26px;height:26px;display:inline-flex;align-items:center;justify-content:center;
           border:1px solid var(--border);color:var(--primary);text-decoration:none;
           font-size:16px;line-height:1;flex-shrink:0;transition:all .18s}
  .wp-step:hover{background:var(--primary);color:var(--white);border-color:var(--primary)}
  .wp-when{text-align:center;min-width:196px;line-height:1.25}
  .wp-when b{display:block;font-family:var(--f-head);font-size:14.5px;font-weight:700;
             color:var(--ink);letter-spacing:-.2px}
  .wp-when span{display:block;font-size:10.5px;color:var(--tertiary)}

  .wp-now,.wp-today{font-family:var(--f-head);font-size:9.5px;font-weight:600;letter-spacing:.9px;
                    text-transform:uppercase;padding:6px 11px;white-space:nowrap;flex-shrink:0}
  .wp-now{color:#1A7A3A;border:1px solid #BFE3C8;background:#EAF6EE}
  .wp-today{color:var(--primary);border:1px solid var(--primary);text-decoration:none}
  .wp-today:hover{background:var(--primary);color:var(--white)}

  /* One row, and nothing to press. */
  .wp-filters{padding:9px 14px 11px}
  /* The shared bar script marks the form busy while it submits; the
     layout's rule for that is written against .fbar, which this bar is
     not - it is one card with the period strip above it. */
  .wp-filters.fp-busy{opacity:.45;pointer-events:none;transition:opacity .15s}
  .wp-filters .fb-fields{display:flex;flex-wrap:nowrap;gap:10px;align-items:flex-end}
  .wp-filters .fb-group{display:flex;flex-direction:column;min-width:0;flex:1 1 0}
  .wp-filters .fb-group.wp-wide{flex:1.7 1 0}
  .wp-filters .fb-group.fb-end{flex:0 0 auto;justify-content:flex-end}
  .wp-filters label{font-family:var(--f-head);font-size:8.5px;font-weight:600;letter-spacing:.9px;
                    text-transform:uppercase;color:var(--tertiary);margin-bottom:4px;
                    white-space:nowrap;display:block}
  .wp-filters select,
  .wp-filters input[type=text],
  .wp-filters input[type=date]{width:100%;height:32px;padding:6px 9px;border:1px solid var(--border);
            background:var(--white);font-family:var(--f-body);font-size:12.5px;color:var(--ink)}
  .wp-filters select:focus,.wp-filters input:focus{outline:none;border-color:var(--primary)}
  .wp-filters .fb-reset{height:32px}
  @media(max-width:1180px){
    .wp-filters .fb-fields{flex-wrap:wrap}
    .wp-filters .fb-group{flex:1 1 146px}
  }

  /* ══════ Metric cards ══════ */
  .wp-metrics{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(168px,1fr));
              margin-bottom:12px}
  .wp-m{background:var(--white);border:1px solid var(--border);border-left:3px solid var(--primary);
        padding:11px 13px 10px;display:flex;flex-direction:column;gap:2px;
        box-shadow:var(--shadow-sm);transition:box-shadow .2s}
  .wp-m:hover{box-shadow:var(--shadow)}
  .wp-m-cap{font-family:var(--f-head);font-size:9px;font-weight:600;letter-spacing:1px;
            text-transform:uppercase;color:var(--tertiary)}
  .wp-m-val{font-family:var(--f-head);font-size:24px;font-weight:800;line-height:1.1;
            color:var(--ink);font-variant-numeric:tabular-nums;letter-spacing:-.5px}
  .wp-m-foot{font-size:10.5px;color:var(--body-text);line-height:1.35}

  .wp-m.is-field{border-left-color:var(--tertiary)}
  .wp-m.is-field .wp-m-val{color:#8A6A34}
  .wp-m.is-live{border-left-color:#E0A800}
  .wp-m.is-done{border-left-color:var(--success)}
  .wp-m.is-done .wp-m-val{color:#1A7A3A}
  .wp-m.is-late{border-left-color:var(--danger)}
  .wp-m.is-late .wp-m-val{color:var(--danger)}

  /* ══════ The plan ══════ */
  .wp-plan{background:var(--white);box-shadow:var(--shadow-sm);padding:0 0 2px;margin-bottom:20px}
  .wp-plan .tbl-wrap{margin:0;padding:0}
  .wp-plan-head{display:flex;align-items:baseline;gap:12px;flex-wrap:wrap;
                padding:14px 16px 11px;border-bottom:1px solid var(--border)}
  .wp-plan-head h3{margin:0;font-size:15px;font-weight:700;letter-spacing:-.2px}
  .wp-plan-head span{font-size:11.5px;color:var(--tertiary)}

  /* Sized to its content rather than to fixed percentages: the
     activity names run from "Desk Review" to "Hygiene in Factories,
     Workshops, Garages & Car Washes", and a fixed grid either breaks
     the long ones over four lines or wastes the width on the short
     ones. There is only one table on the page now, so nothing needs a
     shared grid to line up with. */
  .wp-tbl{width:100%;table-layout:auto;border-collapse:collapse}

  .wp-tbl thead th{background:var(--canvas);font-family:var(--f-head);font-size:9px;
                   font-weight:600;letter-spacing:.9px;text-transform:uppercase;
                   color:var(--tertiary);text-align:left;padding:8px 9px;
                   border-bottom:2px solid var(--border);white-space:nowrap}
  .wp-tbl thead th.n{text-align:right}
  .wp-tbl thead th.sn,.wp-tbl td.sn{text-align:center}

  .wp-tbl tbody td{padding:7px 10px;border-bottom:1px solid var(--border);font-size:12px;
                   line-height:1.4;color:var(--body-text);vertical-align:top}
  /* Nothing is cut off and nothing is truncated with an ellipsis: the
     long cells wrap inside whatever width the auto layout gives them,
     and break-word steps in only for a single run of text too long for
     its column at all - a UPI, say - rather than hyphenating ordinary
     names. The short columns never wrap, so a date or a figure is
     always read on one line. */
  .wp-tbl td,.wp-tbl th{overflow-wrap:break-word}
  .wp-tbl td.sn,.wp-tbl td.n,.wp-tbl td.wp-date,
  .wp-tbl td.wp-stand,.wp-tbl td.wp-go,.wp-tbl th{white-space:nowrap}
  .wp-tbl td.wp-stand .pill{display:inline-block}

  /* Room for the names to breathe without one long activity title
     taking the width off everything else. */
  .wp-tbl td:nth-child(3),.wp-tbl th:nth-child(3){min-width:150px}
  .wp-tbl td:nth-child(4),.wp-tbl th:nth-child(4){min-width:140px}
  .wp-tbl td:nth-child(5),.wp-tbl th:nth-child(5){min-width:92px}
  .wp-tbl td:nth-child(9),.wp-tbl th:nth-child(9){min-width:120px}
  .wp-tbl tbody tr.alt td{background:#FBFCFD}
  .wp-tbl tbody tr:hover td{background:#F1F8FC}
  .wp-tbl td.sn{font-family:var(--f-head);font-size:10.5px;color:var(--tertiary);
                font-variant-numeric:tabular-nums}
  .wp-tbl td.n{text-align:right;white-space:nowrap}
  .wp-tbl td.n b{font-family:var(--f-head);font-size:14.5px;font-weight:700;color:var(--ink);
                 font-variant-numeric:tabular-nums}
  .wp-tbl td.n .sub{display:inline;margin-left:3px}

  .wp-date{white-space:nowrap;font-family:var(--f-head);font-size:11.5px;
           font-weight:600;color:var(--ink)}
  .wp-where{color:var(--ink)}

  .sub{display:block;color:var(--tertiary);font-family:var(--f-body);font-size:10px;
       font-weight:400;margin-top:1px;white-space:normal}
  .sub.down{color:var(--primary);margin-top:4px}
  .sub.tdy{color:var(--primary);font-family:var(--f-head);font-size:8.5px;font-weight:600;
           letter-spacing:.8px;text-transform:uppercase}

  .wp-act{font-family:var(--f-head);font-weight:700;font-size:12.5px;color:var(--primary);
          text-decoration:none}
  .wp-act:hover{text-decoration:underline}

  /* Name over role on one block, so three officers in a cell read as
     three people rather than six lines. */
  .wp-who{display:block;font-family:var(--f-head);font-size:11.5px;font-weight:600;
          color:var(--ink);line-height:1.3}
  .wp-who+.wp-who{margin-top:5px}
  .wp-who i{display:block;font-family:var(--f-body);font-style:normal;font-size:10px;
            font-weight:400;color:var(--tertiary)}

  .wp-tbl td.n b.met{color:#1A7A3A}

  .wp-stand{white-space:nowrap}
  .pill{display:inline-block;padding:1px 9px;border-radius:10px;font-family:var(--f-head);
        font-weight:600;font-size:10px;line-height:17px;white-space:nowrap}
  .pill.good{background:#E3F5E9;color:#1A7A3A}
  .pill.weak{background:#FFF3D6;color:#8A6D00}
  .pill.fair{background:#E5F0FB;color:#1A5A8A}
  .pill.poor{background:#FDE8E8;color:#B71C1C;margin-top:3px}
  .pill.mine{background:#E8F4FA;color:var(--primary-dark);margin-top:3px}
  .pill.muted{background:var(--canvas);color:var(--tertiary)}

  .wp-go a{font-family:var(--f-head);font-size:9.5px;font-weight:600;letter-spacing:.8px;
           text-transform:uppercase;color:var(--primary);text-decoration:none;
           border:1px solid var(--border);padding:4px 9px;display:inline-block;
           transition:all .18s;white-space:nowrap}
  .wp-go a:hover{background:var(--primary);color:var(--white);border-color:var(--primary)}

  .wp-tbl tbody tr.is-late td{background:#FFF8F7}
  .wp-tbl tbody tr.is-mine td:first-child{box-shadow:inset 3px 0 0 var(--primary)}

  .sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);
      white-space:nowrap}

  @media(max-width:860px){
    .wp-period{flex-direction:column;align-items:stretch;gap:10px}
    .wp-scales{justify-content:space-between}
    .wp-scale{flex:1;text-align:center;padding:8px 5px}
    .wp-walk{margin:0;justify-content:space-between}
    .wp-when{min-width:0}
    .wp-now,.wp-today{text-align:center}
  }

  /* ══════ On paper ══════
     The page prints as the plan and nothing else - the Print button is
     the quick way to the same table the PDF export carries. */
  @media print{
    .topbar,.sidebar,.wp-bar,.head-actions,
    .wp-go,.wp-tbl th:last-child{display:none !important}
    body{background:var(--white)}
    .content{padding:0}
    .wp-plan{box-shadow:none}
    .wp-metrics{grid-template-columns:repeat(6,1fr);gap:6px;margin-bottom:10px}
    .wp-m{box-shadow:none;padding:7px 9px}
    .wp-m-val{font-size:17px}
    .wp-tbl{min-width:0;font-size:9.5px}
    .wp-tbl tbody td{padding:5px 6px;font-size:9.5px}
    .wp-tbl tbody tr{break-inside:avoid}
    .tbl-wrap{overflow:visible;margin:0;padding:0}
  }
</style>
@endpush
