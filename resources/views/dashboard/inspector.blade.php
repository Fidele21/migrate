@extends('layouts.app')
@section('title', 'Dashboard')

@section('content')

@php
  /* One tone per standing, stated once so the plan's figure, its meter
     and each task row below it cannot disagree about whether this
     officer is behind. */
  $planTone = $plan['overdue'] ? 'poor'
            : ($plan['target'] && $plan['progress'] >= 85 ? 'good'
            : ($plan['progress'] >= 50 ? 'fair' : 'weak'));
@endphp

{{-- ══════════ Filter line ══════════
     The executive overview's own filter: one outlined line of inline
     controls about 26px tall, rather than a block of labelled fields.
     Each control names itself in its own first option - "All
     districts", "Any activity" - so the labels above them are a row of
     type the page does not have to spend. That is the whole of why it
     is narrower: 26px against 59.

     It narrows the map, the worklist, the fines band and the trend.
     The indicator row at the top does NOT move with it: those are the
     officer's own totals, and a filter narrows what the page lists
     rather than what has happened.

     District and Sector are locked where the account is - see
     DashboardController::inspector(), which locks the query too. A
     disabled select is not a guard. --}}
{{-- The page's own shell, and the reason the desk below fits the
     window.

     .ops-grid asks for the height its parent has left (flex:1), and had
     no parent that had any: the shared .content and .container are
     plain blocks, so the grid was as tall as whatever was in it and the
     window scrolled. The filter line and the desk are the two children
     of this shell, it is given the window's height less the chrome
     above and around it, and the grid's flex:1 then means what it says.

     Only from 1100px up - see the media query in the styles. Below that
     the page is a plain stack and scrolling it is right. --}}
<div class="ops-page">

<form method="get" class="fbar ops-filters" id="fpanel"
      data-sector="{{ $filters['sector'] }}" data-cell="{{ $filters['cell'] }}">
  <div class="of-bar">
    {{-- The controls scroll sideways where the row runs out of width.
         The two things a reader acts on do not: Reset and Inspect are
         held outside that box, on the right, so they are on the screen
         at every window width and every zoom level.

         They used to sit at the end of the scrolling row itself, with
         its scrollbar hidden - so the first thing a narrow window or a
         125% zoom took away was the button that starts an inspection,
         and it went with no cue that anything was missing. --}}
    <div class="of-controls">
      <span class="of-fixed">Showing</span>

      <select name="district" id="district" class="of-sel" {{ $cityWide ? '' : 'disabled' }}>
        @if($cityWide)
          <option value="">All districts</option>
          @foreach(array_keys(config('kigali')) as $d)
            <option value="{{ $d }}" @selected($filters['district'] === $d)>{{ $d }}</option>
          @endforeach
        @else
          <option>{{ $district }}</option>
        @endif
      </select>

      <select name="sector" id="sector" class="of-sel {{ $filters['sector'] ? 'on' : '' }}"
              {{ $sectorLocked ? 'disabled' : '' }}>
        @if($sectorLocked)
          <option>{{ $sector }}</option>
        @else
          <option value="">All sectors</option>
        @endif
      </select>

      <select name="cell" id="cell" class="of-sel {{ $filters['cell'] ? 'on' : '' }}">
        <option value="">All cells</option>
      </select>

      {{-- A hairline between where the work is and what the work is -
           the two halves of the line answer different questions. --}}
      <span class="of-div"></span>

      {{-- Every activity that stands on its own, then each grouped one
           under its own heading. Hygiene Inspection is the six chapters
           of the hygiene instructions and wastewater management: all of
           them together at the top of the group, because "my hygiene
           work" is the question an officer asks far more often than any
           one chapter, and each on its own under that. See
           ActivityFilter. --}}
      <select name="type" id="type" class="of-sel of-wide {{ $filters['type'] ? 'on' : '' }}">
        <option value="">Any activity</option>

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

      <input type="text" name="upi" id="upi" class="of-upi {{ $filters['upi'] ? 'on' : '' }}"
             value="{{ $filters['upi'] }}" placeholder="UPI" aria-label="Parcel number">

    </div>

    {{-- Held out of the scrolling box: the two actions, and the date
         field with them.

         The date field is here for a second reason of its own. Its
         popover opens downward from the button (position:absolute,
         top:100%), and inside a box with overflow-y:hidden - which is
         what a sideways-scrolling row needs - it was clipped to
         nothing: the button opened a panel nobody could see. Out here
         it has room to open. --}}
    <div class="of-acts">

      {{-- One compact field rather than two - From and To behind a
           single button, the same date-popover every other filter bar in
           the app already uses. --}}
      <span class="of-date date-field">
        <button type="button" class="date-btn of-datebtn {{ ($filters['from'] || $filters['to']) ? 'on' : '' }}"
                id="date-btn" aria-expanded="false">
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
      </span>

      <a href="{{ route('dashboard') }}" class="of-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>

      {{-- The one button the page itself adds, at the end of the line
           after Reset. It sits inside the form safely: the partial
           carries no field of its own, and the panel it opens is
           position:fixed, so neither can be submitted with the filter
           nor clipped by it. --}}
      @can('inspection.create')
        <span class="of-go">@include('partials.inspect-button')</span>
      @endcan
    </div>
  </div>
</form>

{{-- ══════════ The desk ══════════
     The executive overview's own arrangement, carrying an officer's
     own work instead of the city's. Same shape, deliberately: that
     page already answers "fit one screen and put the map where the eye
     lands", and a second answer to the same question would only be a
     second thing to maintain. Its class names are kept too, so a reader
     who knows one page knows this one.

     What differs is every figure in it. The executive reads the city -
     inspections, compliant premises, fines, closures. This reads one
     officer - what they finished, where they stand against what they
     were given, what is still in their hands, and which premises owe
     them a return trip.

         ┌─ indicators: what I finished ─────────────┬─ owed ───┐
         ├─ where I ─┬─ today ──────────────────────┤  drafts  │
         │   stand   │           the map            │  visits  │
         │           ├─ still open: 3 figures ──────┤          │
         └───────────┴──────────────────────────────┴──────────┘

     Nothing scrolls the page: the grid takes the window's height and
     each panel scrolls inside itself. See .ops-grid in the styles. --}}
<div class="ops-grid">
  <div class="ops-left">

    {{-- ─────── What I finished ───────
         The reference's indicator row: a caption at the top and the
         figure large underneath. Output, not activity - and read
         strictly. A letter counts when it has been issued and a report
         when it has been SEALED, not when it reached the last review
         stage: nothing is settled until the Director has signed. See
         DashboardController::inspector(), where both are counted, and
         Assignment::sealedCount() for the same rule applied to a
         target.

         These are the officer's own totals and do not move when the
         filter line above is used - a filter narrows what is listed,
         not what has happened. --}}
    <div class="ops-indicators">
      {{-- Two figures, two doors: the total and this month's slice
           open different lists. One anchor cannot hold another, so
           this tile is a box carrying two rather than a link with text
           in it. --}}
      <div class="stat">
        <a class="st-main" href="{{ route('mywork', 'completed') }}">
          <span>Inspections completed</span>
          <b>{{ $output['inspections'] }}</b>
        </a>
        <a class="st-sub" href="{{ route('mywork', 'month') }}">{{ $output['month'] }} this month</a>
      </div>
      <a class="stat" href="{{ route('mywork', 'completed') }}">
        <span>Premises covered</span>
        <b>{{ $output['premises'] }}</b>
        <em>@if($mine['mean'])mean {{ $mine['mean'] }}%@else not scored @endif</em>
      </a>
      <a class="stat" href="{{ route('mybox') }}">
        <span>Letters issued</span>
        <b>{{ $output['letters'] }}</b>
        <em>{{ $letters['draft'] + $letters['review'] }} in hand</em>
      </a>
      <a class="stat" href="{{ route('mybox') }}">
        <span>Reports sealed</span>
        <b>{{ $output['reports'] }}</b>
        <em>{{ $reports['draft'] + $reports['review'] }} in hand</em>
      </a>
    </div>

    <div class="ops-lower">

      {{-- ─────── Where I stand ───────
           The narrow card beside the map, where the reference keeps
           its own district breakdown. Sealed over target, not
           "completed" over target: a visit is not finished until the
           Director has signed its report, which is the rule the work
           plan itself is judged by - see Assignment::sealedCount(). --}}
      <section class="card stand-card">
        <div class="cd-head">
          <h3>Where I stand</h3>
          @if($plan['tasks'])
            <a class="cd-link" href="{{ route('workplan') }}">Plan</a>
          @endif
        </div>

        <div class="cd-body">
          @if($plan['target'])
            <div class="st-fig">{{ (int) round($plan['progress']) }}<i>%</i></div>
            <div class="st-cap">{{ $plan['sealed'] }} of {{ $plan['target'] }} sealed</div>
            {{-- The meter's unfilled track is a lighter step of the
                 colour its fill carries, so the state reads across the
                 whole bar rather than only along the filled part. --}}
            <div class="meter m-{{ $planTone }}">
              <div class="meter-fill" style="width:{{ min(100, $plan['progress']) }}%"></div>
            </div>

            <div class="st-figs">
              <div><b>{{ $plan['tasks'] }}</b><span>Tasks</span></div>
              <div><b>{{ $plan['met'] }}</b><span>Met</span></div>
              <div><b>{{ $plan['recorded'] }}</b><span>Recorded</span></div>
              <div class="{{ $plan['overdue'] ? 'bad' : '' }}"><b>{{ $plan['overdue'] }}</b><span>Past due</span></div>
            </div>
          @else
            {{-- Worded so it cannot be confused with the strip beside
                 the map, which says the same thing about today alone.
                 A test asserts this one. --}}
            <p class="cd-empty">No work plan has reached you yet. You can still
               start an inspection whenever one is needed.</p>
          @endif

          {{-- Timeliness, which is a different question from quantity:
               not how much was done but whether it closed on the date
               it was given. The same mark a Director reads about this
               officer on the staff screen. See InspectorMarks. --}}
          <div class="st-mark">
            <span class="st-mlab">Timeliness</span>
            @if($marks['pct'] !== null)
              <div class="track"><div class="fill {{ \App\Services\InspectionStats::band((float) $marks['pct']) }}"
                   style="width:{{ min(100, $marks['pct']) }}%"></div></div>
              <span class="st-mv">{{ $marks['pct'] }}%</span>
            @else
              <span class="st-mnone">nothing sealed against a task yet</span>
            @endif
          </div>

          {{-- ─────── Premises owing me a return trip ───────
               Under Timeliness because it belongs to the same
               question: not how much I have done, but what my own work
               has left outstanding. Nothing here is a flag anybody
               set - a letter issued with a deadline on it is a promise
               the City made in writing, a follow-up date written on a
               visit is the same kind of fact, and a score short of the
               line with nobody having been back is a weaker claim of
               the same sort. See FollowUpsDue, which also says why a
               colleague's return visit discharges it.

               The card is the same .chart-expand control the map's own
               full view uses, pointed at the list rather than at the
               map - one mechanism, so there is no second way for a
               panel to open. The list is hidden until it is inside the
               frame (see #followup-list in the styles), which is why
               it needs no script of its own. --}}
          <button type="button" class="fucard chart-expand {{ $followUpTally['overdue'] ? 'late' : '' }}"
                  data-chart="followup-list"
                  data-title="Follow-up required &mdash; {{ $followUpTally['total'] }} {{ Str::plural('premises', $followUpTally['total']) }} in {{ $scopeName }}"
                  @disabled(! $followUpTally['total'])>
            <span class="fu-cap">Follow-up required</span>
            <b>{{ $followUpTally['total'] }}</b>
            @if($followUpTally['total'])
              <span class="fu-why">
                @if($followUpTally['overdue'])
                  <span class="fu-chip poor">{{ $followUpTally['overdue'] }} past deadline</span>
                @endif
                @if($followUpTally['due'])
                  <span class="fu-chip weak">{{ $followUpTally['due'] }} due now</span>
                @endif
                @if($followUpTally['short'])
                  <span class="fu-chip fair">{{ $followUpTally['short'] }} scored short</span>
                @endif
              </span>
              <span class="fu-go">Open the list &rarr;</span>
            @else
              <span class="fu-none">Nothing owes a return visit.</span>
            @endif
          </button>
        </div>
      </section>

      <div class="ops-mapcol">

        {{-- What a Director dispatched to this officer, covering today
             - the one thing meant to answer "what do I do now" without
             having to go looking for it. A strip above the map rather
             than a card: it is a sentence and two buttons, and every
             pixel it does not take is a pixel the map gets.

             Nothing is drawn when nothing is dispatched. A strip
             reporting an absence is a line of chrome that says only
             "no news", and the map is worth more than the line. --}}
        @if($todaysTasks->isNotEmpty())
          @foreach($todaysTasks as $t)
            @php $a = $t['assignment']; @endphp
            <section class="today {{ $t['overdue'] ? 'late' : '' }}">
              <div class="td-body">
                <span class="td-eyebrow">Today's task</span>
                <strong>{{ $t['typeName'] }}</strong>
                <span class="td-meta">
                  Assigned by {{ $a->assigner->name ?? 'the office' }}
                  @if($a->areaLabel() !== '—') &middot; {{ $a->areaLabel() }} @endif
                  &middot; due {{ $a->due_on->isToday() ? 'today' : $a->due_on->format('j M Y') }}
                  @if($t['share'] > 1) &middot; {{ $t['done'] }} of {{ $t['share'] }} done @endif
                  @if($a->instructions) &middot; {{ $a->instructions }} @endif
                </span>
              </div>
              <div class="td-act">
                <a href="{{ route('entity.add', $a->type_code) }}" class="btn btn-success btn-sm">Start inspection</a>
                <a href="{{ route('assignment.show', $a) }}" class="btn btn-ghost btn-sm">Details</a>
              </div>
            </section>
          @endforeach
        @endif

        {{-- ══════════ The map ══════════
             The same map the executive overview carries - the city
             dimmed outside Kigali, a dot per premises coloured by where
             it stands, a search, the reader's own position, and the
             whole thing in a full frame - narrowed to what this role
             may read. An account bound to a district is shown that
             district and never another; the panel on the map switches
             between every premises in it and only this officer's own
             work, and both counts are stated on the panel so neither is
             a guess. See DashboardController::inspector(). --}}
        <section class="card map-card">
          @if(count($mapped))
            <div class="map-wrap">
              <div id="cok-map"></div>

              <div class="map-btns" id="map-btns">
                <button type="button" id="map-home"
                        title="Home &mdash; everything in scope again" aria-label="Home">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M8 1.5 1.3 7.3h1.9V14h3.3v-3.9h3V14h3.3V7.3h1.9z"/>
                  </svg>
                </button>

                {{-- Where the reader is standing - the one control on
                     this page an officer in the field uses more than
                     anybody at a desk. The browser asks their
                     permission the first time, and will refuse outright
                     unless the page is served over HTTPS - both of
                     which the script below says plainly rather than
                     leaving the button looking broken. --}}
                <button type="button" id="map-locate"
                        title="Show my location" aria-label="Show my location">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M8 4.6a3.4 3.4 0 1 0 0 6.8 3.4 3.4 0 0 0 0-6.8zm0 5a1.6 1.6 0 1 1 0-3.2 1.6 1.6 0 0 1 0 3.2z"/>
                    <path d="M14.8 7.1h-1.2A5.7 5.7 0 0 0 8.9 2.4V1.2H7.1v1.2A5.7 5.7 0 0 0 2.4 7.1H1.2v1.8h1.2A5.7 5.7 0 0 0 7.1 13.6v1.2h1.8v-1.2a5.7 5.7 0 0 0 4.7-4.7h1.2zM8 11.9A3.9 3.9 0 1 1 11.9 8 3.9 3.9 0 0 1 8 11.9z"/>
                  </svg>
                </button>

                <button type="button" id="map-find-toggle" aria-controls="map-find"
                        aria-expanded="false" title="Find a premises"
                        aria-label="Find a premises">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M6.9 1.3a5.6 5.6 0 1 0 3.4 10.05l3.2 3.2 1.25-1.25-3.2-3.2A5.6 5.6 0 0 0 6.9 1.3zm0 1.8a3.8 3.8 0 1 1 0 7.6 3.8 3.8 0 0 1 0-7.6z"/>
                  </svg>
                </button>

                <button type="button" id="map-tools-toggle" aria-controls="map-tools"
                        aria-expanded="false" title="What the map shows, and the legend"
                        aria-label="What the map shows, and the legend">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M1.3 2.2h13.4L9.5 8.5v5.3L6.5 12.2V8.5z"/>
                  </svg>
                </button>

                <button type="button" class="chart-expand map-expand" data-chart="cok-map"
                        data-title="{{ $filters['type'] ? ($types[$filters['type']] ?? 'Premises') : 'Premises' }} in {{ $scopeName }}"
                        title="Full view" aria-label="Full view">
                  <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path d="M1.2 1.2h5.3v1.8H3v3.5H1.2zM9.5 1.2h5.3v5.3H13V3H9.5zM1.2 9.5H3V13h3.5v1.8H1.2zM13 9.5h1.8v5.3H9.5V13H13z"/>
                  </svg>
                </button>
              </div>

              {{-- Name, owner or UPI, matched against the rows the map
                   already holds, so typing costs no request. --}}
              <div class="map-find" id="map-find" hidden>
                <label class="mf-lab" for="map-find-q">Find a premises</label>
                <input type="search" id="map-find-q" autocomplete="off"
                       placeholder="Name, owner or UPI">
                <div class="mf-hits" id="map-find-hits"></div>
              </div>

              {{-- One panel: what is drawn, and what the colours on it
                   mean. Every half of it filters the markers where they
                   stand - no reload, because they change what is drawn
                   and nothing else on the page claims to count the same
                   thing. --}}
              <div class="map-tools" id="map-tools" hidden>
                <section class="mt-sec">
                  <h4>Show</h4>
                  {{-- The role's own line, drawn as a choice rather
                       than enforced silently: this officer's work, or
                       everything standing in the area they answer for.
                       There is no third option, and no way to ask for
                       another district - the server never sent one. --}}
                  <label class="mt-row">
                    <input type="radio" name="mp-scope" class="mt-scope" value="area" checked>
                    <span>All in {{ $scopeName }}</span><b>{{ $areaCount }}</b>
                  </label>
                  <label class="mt-row">
                    <input type="radio" name="mp-scope" class="mt-scope" value="mine">
                    <span>Only my inspections</span><b>{{ $mineCount }}</b>
                  </label>
                </section>

                <section class="mt-sec" id="mt-type-picker">
                  <h4>Activity</h4>
                  <label class="mt-row mt-every">
                    <input type="checkbox" id="mt-type-all" checked>
                    <span>All activities</span>
                  </label>
                  <div id="mt-type-list"></div>
                </section>

                {{-- A key and a filter at once: the swatch is the
                     colour that band is drawn in on the map, and the
                     box beside it takes that band off the map. The
                     label is always printed beside the swatch - these
                     four are the app's own compliance bands and two
                     adjacent pairs of them are close enough that colour
                     alone would not separate them for a reader with
                     deuteranopia, so colour never carries the meaning
                     on its own. --}}
                <section class="mt-sec">
                  <h4>Legend</h4>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="good" checked>
                    <i style="background:#4CAF50"></i><span>85% and above</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="fair" checked>
                    <i style="background:#8BC34A"></i><span>70 to 84%</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="weak" checked>
                    <i style="background:#F39C12"></i><span>50 to 69%</span>
                  </label>
                  <label class="mt-row">
                    <input type="checkbox" class="mt-band" value="poor" checked>
                    <i style="background:#E74C3C"></i><span>Below 50%</span>
                  </label>
                </section>
              </div>
            </div>
          @else
            <div class="map-blank">
              <h3>Premises in {{ $scopeName }}</h3>
              <div class="empty" style="padding:26px 16px">
                <b>No coordinates in this scope</b>
                <span>Use <em>Capture Location</em> on the inspection form, and the
                      premises you inspect will appear here.</span>
              </div>
            </div>
          @endif
        </section>

        {{-- ─────── Money my own visits raised ───────
             Under the map, where the executive overview keeps its own.
             A fine is the enforcement end of an inspection, and an
             officer is entitled to see what came of theirs - traced
             back through the visit it was raised on, so only theirs.

             The three figures are composed exactly as the executive
             page composes them, so the two cannot disagree about what
             "owed" means: settled is confirmed, part-paid or paid; a
             proposed fine has no agreed amount yet and a waived one is
             no longer a debt. See DashboardController::inspector(). --}}
        <div class="ops-fines">
          <a class="fine-card" href="{{ route('fine.index') }}">
            <span class="fc-cap">Fines raised</span>
            <b>{{ $fines['raised'] }}</b>
            <small>from my inspections</small>
          </a>
          <a class="fine-card {{ $fines['overdue'] ? 'bad' : '' }}" href="{{ route('fine.index') }}">
            <span class="fc-cap">Still owed</span>
            <b>{{ number_format($fines['owed']) }}<i>RWF</i></b>
            <small>@if($fines['overdue']){{ $fines['overdue'] }} past its date @else none past its date @endif</small>
          </a>
          <a class="fine-card good" href="{{ route('fine.index') }}">
            <span class="fc-cap">Paid</span>
            <b>{{ number_format($fines['paid']) }}<i>RWF</i></b>
            <small>of {{ number_format($fines['total']) }} settled</small>
          </a>
        </div>
      </div>
    </div>
  </div>

  {{-- ─────── The right column ───────
       What the officer owes, and what their output has looked like. --}}
  <div class="ops-right">

    {{-- ─────── Where my paperwork has got to ───────
         Above the chart because it is the live question and the chart
         is the settled one: these three are work in flight, and each
         opens the pile it counts.

         Kept apart from the indicator row at the top on purpose -
         what is finished and what is still moving are different
         questions, and a reader should not have to tell them apart by
         reading the captions. --}}
    <div class="ops-open">
      <a class="open-card {{ $mine['drafts'] ? 'on' : '' }}" href="{{ route('mywork', 'drafts') }}">
        <span class="oc-cap">Draft</span>
        <b>{{ $mine['drafts'] }}</b>
        <small>mine to finish</small>
      </a>
      <a class="open-card {{ $inReview ? 'on' : '' }}" href="{{ route('mywork', 'reviewers') }}">
        <span class="oc-cap">In review</span>
        <b>{{ $inReview }}</b>
        <small>with the office</small>
      </a>
      <a class="open-card {{ $returned ? 'bad' : '' }}" href="{{ route('mywork', 'returned') }}">
        <span class="oc-cap">Returned</span>
        <b>{{ $returned }}</b>
        <small>to revise</small>
      </a>
    </div>

    {{-- Six months of output, as the one chart on the page: a single
         measure on a single axis. Mean compliance is not drawn beside
         it - visits and percentages share no unit, and a reader cannot
         honestly compare a bar's height against a line's. The mean is
         reported as its own figure in the indicator row instead. --}}
    <section class="card trend-card">
      <div class="cd-head">
        <h3>Visits I completed</h3>
        <span class="cd-note">6 months</span>
      </div>
      <div class="cd-body">
        @if(collect($monthly)->sum('inspections'))
          <div class="chart-box"><canvas id="cVisits"></canvas></div>
        @else
          <p class="cd-empty">No completed visits in the last six months.</p>
        @endif
      </div>
    </section>

    {{-- The same completed work read the other way: by activity rather
         than by month. The two sit one above the other because they
         answer two halves of one question - how much, and of what.

         Bars run across rather than up: an activity's name is several
         words ("Occupied Building", "Petrol Station") and a name
         turned on its side is a name nobody reads. --}}
    <section class="card type-card">
      <div class="cd-head">
        <h3>Completed by activity</h3>
        <span class="cd-note">{{ $byType->sum('count') }} total</span>
      </div>
      <div class="cd-body">
        @if($byType->isNotEmpty())
          <div class="chart-box"><canvas id="cByType"></canvas></div>
        @else
          <p class="cd-empty">
            No completed inspections in this scope
            @if($active) &mdash; widen the filter above. @else yet. @endif
          </p>
        @endif
      </div>
    </section>
  </div>
</div>

</div>{{-- /.ops-page --}}

{{-- ══════════ The premises that owe a return visit ══════════
     Hidden until the card above it is clicked, when the shared frame
     moves this element into itself - the same mechanism the map's full
     view uses, so a panel has one way of opening and not two. It is
     display:none everywhere but inside that frame (see #followup-list
     in the styles), which is why nothing here needs a script.

     A table, because here it has the whole window: the activity, where
     the premises is, when it was last seen, what it scored and why it
     is owed all fit, and an officer can sort out which trip to make
     first by reading rather than by guessing. Each row ends in the
     button that does the work - a follow-up visit to that premises,
     carrying the last visit's findings forward. --}}
<div id="followup-list">
  @if($followUps->isNotEmpty())
    <table class="futbl">
      <thead>
        <tr>
          <th>Premises</th>
          <th>Activity</th>
          <th>Where</th>
          <th>Last seen</th>
          <th>Score</th>
          <th>Why it is owed</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        @foreach($followUps as $f)
          @php
            $tier = \App\Services\FollowUpsDue::TIERS[$f['tier']];
            $e    = $f['entity'];
          @endphp
          <tr class="fu-{{ $f['tier'] }}">
            <td>
              <strong>{{ $e->name }}</strong>
              @if($e->upi)<span class="mini">{{ $e->upi }}</span>@endif
            </td>
            <td>{{ $types[$f['typeCode']] ?? Str::headline($f['typeCode']) }}</td>
            <td>{{ $e->sector ? $e->sector . ', ' : '' }}{{ $e->district }}</td>
            <td>
              {{ $f['inspection']->inspection_date->format('j M Y') }}
              <span class="mini">{{ $f['inspection']->inspection_date->diffForHumans() }}</span>
            </td>
            <td>
              {{-- A visit with nothing scored on it did not score
                   nothing; it was not scored. Printing 0% there would
                   be the page stating a finding the record does not
                   hold. See FollowUpsDue. --}}
              @if($f['scored'])
                <span class="pill {{ \App\Services\InspectionStats::band($f['compliance']) }}">{{ round($f['compliance'], 1) }}%</span>
              @else
                <span class="pill na" title="No checklist answers recorded on that visit">Not scored</span>
              @endif
            </td>
            <td>
              <span class="pill {{ $tier['tone'] }}">{{ $tier['label'] }}</span>
              <span class="mini">{{ $f['because'] }}</span>
            </td>
            <td class="num">
              @can('inspection.followup')
                <a href="{{ route('inspection.followup', [$f['typeCode'], $e]) }}"
                   class="btn btn-primary btn-sm">Follow up</a>
              @endcan
              <a href="{{ route('inspection.show', $f['inspection']) }}"
                 class="btn btn-ghost btn-sm">Last visit</a>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>

    @if($followUpTally['total'] > $followUps->count())
      <p class="fl-more">
        {{ $followUpTally['total'] - $followUps->count() }} more owed beyond these
        &mdash; the most pressing are listed first. Narrow the filter line to
        reach the rest.
      </p>
    @endif
  @endif
</div>
{{-- One shared frame. The map's own div is moved into it rather than a
     second map being drawn, so the full view can never disagree with
     the small one: there is only ever the one map. --}}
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

@push('scripts')
<script>
window.__charts = window.__charts || {};

/* ═══════ Visits I completed ═══════
   One measure on one axis. Mean compliance is deliberately NOT drawn
   beside it: visits and percentages share no unit, and a reader cannot
   honestly compare a bar's height against a line's. The mean is
   reported as its own figure on the board instead. One series, so the
   panel's own heading names it and no legend box is needed. */
(function () {
  if (! window.Chart) return;

  var C       = window.CoK || {};
  var monthly = @json($monthly);
  var labels  = monthly.map(function (m) { return m.month; });

  var axis = {
    grid:  { color: '#EFEFEF', drawBorder: false },
    ticks: { font: { size: 10.5 } }
  };

  /* The figure printed on top of its own bar. Chart.js draws no
     labels of its own and the datalabels plugin is a second script to
     fetch for one line of text, so it is done here: one pass over the
     bars after the chart has drawn, writing each value above its bar
     in the page's own black.

     A month with no visits still gets its 0, which is the point of
     printing them - a gap in a bar chart is ambiguous between "none"
     and "not measured", and the digit settles it. */
  var barValues = {
    id: 'barValues',
    afterDatasetsDraw: function (chart) {
      var ctx  = chart.ctx;
      var data = chart.data.datasets[0].data;

      ctx.save();
      ctx.fillStyle = '#000';
      ctx.font = '800 12px ' + getComputedStyle(document.body)
                   .getPropertyValue('--f-head').trim();
      ctx.textAlign = 'center';
      ctx.textBaseline = 'bottom';

      chart.getDatasetMeta(0).data.forEach(function (bar, i) {
        ctx.fillText(data[i], bar.x, bar.y - 5);
      });

      ctx.restore();
    }
  };

  var visitsEl = document.getElementById('cVisits');

  if (visitsEl) {
    window.__charts.cVisits = new Chart(visitsEl, {
      type: 'bar',
      plugins: [barValues],
      data: {
        labels: labels,
        datasets: [{
          label: 'Visits completed',
          data: monthly.map(function (m) { return m.inspections; }),
          backgroundColor: '#1565C0',
          /* Rounded only at the data end, so the bar stays anchored to
             the baseline it is measured from. */
          borderRadius: { topLeft: 4, topRight: 4, bottomLeft: 0, bottomRight: 0 },
          borderSkipped: 'bottom',
          /* The card's height is whatever the column has left, which
             on a large screen is a lot. Thin bars in a tall box read
             as a chart that has gone wrong, so they are allowed to
             widen - 56px is about where a six-bar month series stops
             looking sparse and starts looking deliberate. */
          maxBarThickness: 56
        }]
      },
      options: {
        maintainAspectRatio: false,
        /* Room for the figure above the tallest bar - without it the
           label on the month that set the scale is drawn off the top
           of the canvas and clipped away. */
        layout: { padding: { top: 18 } },
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                return ' ' + ctx.parsed.y + (ctx.parsed.y === 1 ? ' visit' : ' visits');
              }
            }
          }
        },
        scales: {
          x: { grid: { display: false }, ticks: axis.ticks },
          y: { beginAtZero: true, grid: axis.grid, ticks: { precision: 0, font: { size: 10.5 } } }
        }
      }
    });
  }

  /* ---------- Completed by activity ----------
     The same completed work split the other way. Horizontal bars,
     because an activity's name is several words and a name turned on
     its side is a name nobody reads - so the value plugin writes its
     figure at the END of each bar rather than above it, which is where
     the end of a horizontal bar is. */
  var byType = @json($byType);
  var typeEl = document.getElementById('cByType');

  if (typeEl && byType.length) {
    var rowValues = {
      id: 'rowValues',
      afterDatasetsDraw: function (chart) {
        var ctx  = chart.ctx;
        var data = chart.data.datasets[0].data;

        ctx.save();
        ctx.fillStyle = '#000';
        ctx.font = '800 12px ' + getComputedStyle(document.body)
                     .getPropertyValue('--f-head').trim();
        ctx.textAlign = 'left';
        ctx.textBaseline = 'middle';

        chart.getDatasetMeta(0).data.forEach(function (bar, i) {
          ctx.fillText(data[i], bar.x + 6, bar.y);
        });

        ctx.restore();
      }
    };

    window.__charts.cByType = new Chart(typeEl, {
      type: 'bar',
      plugins: [rowValues],
      data: {
        labels: byType.map(function (t) { return t.name; }),
        datasets: [{
          label: 'Completed',
          data: byType.map(function (t) { return t.count; }),
          backgroundColor: '#1565C0',
          /* Rounded only at the data end, so the bar stays anchored to
             the axis it is measured from. */
          borderRadius: { topLeft: 0, bottomLeft: 0, topRight: 4, bottomRight: 4 },
          borderSkipped: 'left',
          maxBarThickness: 26
        }]
      },
      options: {
        indexAxis: 'y',
        maintainAspectRatio: false,
        /* Room at the right-hand end for the figure the plugin writes
           there - without it the label on the longest bar is drawn off
           the canvas and clipped away. */
        layout: { padding: { right: 28 } },
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                return ' ' + ctx.parsed.x
                     + (ctx.parsed.x === 1 ? ' inspection' : ' inspections');
              }
            }
          }
        },
        scales: {
          x: { beginAtZero: true, grid: axis.grid,
               ticks: { precision: 0, font: { size: 10.5 } } },
          y: { grid: { display: false },
               ticks: { font: { size: 11, weight: '600' }, color: '#000' } }
        }
      }
    });
  }
})();

/* ═══════ Two filters the shared bar never wired up ═══════
   The filter-bar script in layouts/app.blade.php submits the form when
   District, Sector or Cell change, and binds nothing to Activity or
   UPI - so choosing an activity on this page did nothing at all until
   something else happened to submit. It is bound here rather than
   there because the shared script serves several screens and this is
   the one that carries these two controls on the same line as the
   others, with no Apply button to fall back on. */
(function () {
  var panel = document.getElementById('fpanel');
  if (! panel) return;

  var go = function () { panel.submit(); };

  var type = document.getElementById('type');
  if (type) type.addEventListener('change', go);

  var upi = document.getElementById('upi');

  if (upi) {
    /* Enter submits, which is what anybody who has just typed a whole
       parcel number expects. change fires on blur where the value
       actually differs, so clicking away applies it too rather than
       silently discarding what was typed. */
    upi.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault();
      go();
    });
    upi.addEventListener('change', go);
  }
})();

/* ═══════ The map ═══════
   The executive overview's map, narrowed to this role's own scope. The
   rows came down with the page, so every panel on it filters markers
   where they stand: no reload, no refetch, and the position the reader
   panned to is never lost. */
(function () {
  var mapped = @json($mapped ?? []);
  var fined  = @json($finedEntityIds ?? []);
  var typeNames = @json($types);
  var mapEl  = document.getElementById('cok-map');

  /* Built from the route rather than written out: the page lives at
     /inspections/{id} and nowhere else, and a path typed into a string
     here is a 404 nobody sees until they click a dot. */
  var inspectionUrl = @json(url('/inspections'));
  var cityGeoUrl    = @json(asset('geo/kigali.json'));

  /* The four bands, stated once: the map's own marker colours and the
     legend panel's rows both read from here, so the two cannot drift
     apart. The same four the rest of the app uses - see
     InspectionStats::BANDS. */
  var BANDS = [
    { key: 'good', label: '85% and above', min: 85, color: '#4CAF50' },
    { key: 'fair', label: '70 to 84%',     min: 70, color: '#8BC34A' },
    { key: 'weak', label: '50 to 69%',     min: 50, color: '#F39C12' },
    { key: 'poor', label: 'Below 50%',     min: -1, color: '#E74C3C' }
  ];

  function bandIndex(pct) {
    for (var i = 0; i < BANDS.length; i++) {
      if (pct >= BANDS[i].min) return i;
    }
    return BANDS.length - 1;
  }

  if (! window.L || ! mapEl || ! mapped.length) return;

  /* No attribution bar on this map: the basemap layers still declare
     their attribution (see CoK.addBasemaps), there is simply no control
     here to print it over the premises nearest the bottom edge. */
  var map = L.map('cok-map', { scrollWheelZoom: false, attributionControl: false });

  /* Everything the map draws of its own - the dimming outside the city
     and the city's own outline - goes in a pane between the tiles (200)
     and the markers, which Leaflet draws in the overlay pane at 400.
     Without that the boundary arrives from the network after the
     markers are placed and is painted straight over them. */
  map.createPane('cokCity');
  map.getPane('cokCity').style.zIndex = '350';
  map.getPane('cokCity').style.pointerEvents = 'none';

  /* Handed to Leaflet so it stacks and positions them itself, and so
     they travel with the map into the full view. The buttons go up
     first and the panels last, which puts Leaflet's own basemap
     switcher - added between them - in the run of square buttons. */
  function asControl(el) {
    if (! el) return;
    L.DomEvent.disableClickPropagation(el);
    L.DomEvent.disableScrollPropagation(el);
    map.addControl(new (L.Control.extend({
      options: { position: 'topright' },
      onAdd: function () { return el; }
    }))());
  }

  asControl(document.getElementById('map-btns'));

  if (window.CoK.addBasemaps) window.CoK.addBasemaps(map, 'Gray');

  /* Every marker is made once and held in one layer the panels add to
     and take from. Filtering therefore never redraws the map, never
     refetches a tile, and never loses the position the reader had
     panned to. */
  var drawn  = L.layerGroup().addTo(map);
  var recs   = [];
  var bounds = [];

  mapped.forEach(function (p) {
    var lat = parseFloat(p.latitude), lng = parseFloat(p.longitude);
    if (isNaN(lat) || isNaN(lng)) return;

    var pct     = parseFloat(p.compliance) || 0;
    var ix      = bandIndex(pct);
    var hasFine = fined.indexOf(p.entity_id) !== -1;
    var mine    = p.mine === 1 || p.mine === '1' || p.mine === true;
    var code    = p.type_code || '';

    /* The band at a glance, and whether the visit was this officer's
       own. Small, with a thin ring: at this size on a grey basemap the
       ring is what separates one dot from the next where premises
       crowd together. The officer's own work gets a darker, thicker
       ring rather than a different fill - the fill already carries
       compliance and may not carry two things at once. */
    var marker = L.circleMarker([lat, lng], {
      radius: mine ? 6 : 5,
      weight: mine ? 2.5 : 1.5,
      color: mine ? '#2c3e50' : '#fff',
      opacity: .95,
      fillColor: BANDS[ix].color,
      fillOpacity: 1
    })
    .bindPopup(
      '<b>' + (p.name || 'Not named') + '</b>' +
      (typeNames[code] ? '<br>' + typeNames[code] : '') + '<br>' +
      (p.sector ? p.sector + ', ' : '') + (p.district || '') + '<br>' +
      'Compliance: <strong>' + pct.toFixed(1) + '%</strong><br>' +
      'Inspected ' + p.inspection_date +
      (mine ? '<br><strong style="color:#2c3e50">Your own visit</strong>' : '') +
      (hasFine ? '<br><strong style="color:#B8860B">Fine outstanding</strong>' : '') +
      '<br><a href="' + inspectionUrl + '/' + p.inspection_id + '">Open report</a>'
    );

    /* The row travels with the marker: the search panel reads from
       these, and the haystack is built once here rather than on every
       keystroke. */
    recs.push({
      marker: marker, type: code, bandIx: ix, mine: mine, at: [lat, lng], row: p,
      hay: ((p.name || '') + ' ' + (p.upi || '') + ' ' + (p.owner || '')).toLowerCase()
    });

    bounds.push([lat, lng]);
  });

  /* ---------- The map's own filters ----------
     null means every activity, so a dashboard nobody has touched asks
     nothing of the panel. Bands start all on, and the scope starts on
     the whole district - what the role may read, which is the honest
     default for a page that has to say "and this is everything else
     standing in your area". */
  var activeTypes = null;
  var activeBands = BANDS.map(function () { return true; });
  var onlyMine    = false;

  var listEl   = document.getElementById('mt-type-list');
  var allEl    = document.getElementById('mt-type-all');
  var pickerEl = document.getElementById('mt-type-picker');

  function shownRecs() {
    return recs.filter(function (r) {
      return activeBands[r.bandIx]
          && (! activeTypes || activeTypes[r.type])
          && (! onlyMine || r.mine);
    });
  }

  function apply() {
    drawn.clearLayers();
    shownRecs().forEach(function (r) { drawn.addLayer(r.marker); });
  }

  /* The activity rows are built from what the map actually holds, not
     from every activity the system offers - a panel listing activities
     with nothing on the map would be a list of empty choices. Where
     only one is present there is nothing to choose between, and the
     section takes itself away. */
  var counts = {};
  recs.forEach(function (r) { counts[r.type] = (counts[r.type] || 0) + 1; });

  var typeKeys = Object.keys(counts).sort(function (a, b) { return counts[b] - counts[a]; });

  if (listEl && typeKeys.length > 1) {
    typeKeys.forEach(function (code) {
      var row = document.createElement('label');
      row.className = 'mt-row';

      var box = document.createElement('input');
      box.type = 'checkbox';
      box.className = 'mt-type';
      box.value = code;
      box.checked = true;

      var name = document.createElement('span');
      name.textContent = typeNames[code] || code || 'Not recorded';

      var n = document.createElement('b');
      n.textContent = counts[code];

      row.appendChild(box);
      row.appendChild(name);
      row.appendChild(n);
      listEl.appendChild(row);
    });
  } else if (pickerEl) {
    pickerEl.hidden = true;
  }

  function syncTypes() {
    var boxes = listEl ? Array.prototype.slice.call(listEl.querySelectorAll('.mt-type')) : [];
    var on = {}, n = 0;

    boxes.forEach(function (b) { if (b.checked) { on[b.value] = true; n++; } });

    activeTypes = (n === boxes.length) ? null : on;

    if (allEl) {
      allEl.checked = n === boxes.length;
      allEl.indeterminate = n > 0 && n < boxes.length;
    }

    apply();
  }

  if (allEl) {
    allEl.addEventListener('change', function () {
      var boxes = listEl ? listEl.querySelectorAll('.mt-type') : [];
      Array.prototype.forEach.call(boxes, function (b) { b.checked = allEl.checked; });
      syncTypes();
    });
  }

  var tools = document.getElementById('map-tools');

  if (tools) {
    tools.addEventListener('change', function (e) {
      if (e.target.classList.contains('mt-type')) syncTypes();

      if (e.target.classList.contains('mt-scope')) {
        onlyMine = e.target.value === 'mine';
        apply();
      }

      if (e.target.classList.contains('mt-band')) {
        BANDS.forEach(function (b, i) {
          var box = tools.querySelector('.mt-band[value="' + b.key + '"]');
          activeBands[i] = ! box || box.checked;
        });
        apply();
      }
    });

    /* The whole panel folds away behind its own button, for a reader
       who wants the map and nothing else on it. */
    var toggle = document.getElementById('map-tools-toggle');

    if (toggle) {
      toggle.addEventListener('click', function () {
        var open = tools.hidden;
        tools.hidden = ! open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.classList.toggle('on', open);
      });
    }

    asControl(tools);
  }

  /* ---------- Finding one premises ----------
     Name, owner or UPI, matched against the rows the map already holds.
     A hit pans to the dot and opens it, which is the answer to the
     question a search on a map is actually asking: not "does this
     exist" but "where is it". */
  var findPanel = document.getElementById('map-find');
  var findInput = document.getElementById('map-find-q');
  var findHits  = document.getElementById('map-find-hits');
  var findBtn   = document.getElementById('map-find-toggle');

  if (findPanel && findInput && findHits) {
    var LIMIT = 12;

    var show = function (rec) {
      /* A dot a panel has filtered off the map cannot be panned to, so
         the panel gives way: the premises asked for is put back before
         the map is moved to it. */
      if (! drawn.hasLayer(rec.marker)) drawn.addLayer(rec.marker);

      map.setView(rec.at, Math.max(map.getZoom(), 16));
      rec.marker.openPopup();
    };

    var search = function () {
      var q = findInput.value.trim().toLowerCase();

      findHits.innerHTML = '';

      if (q.length < 2) {
        if (q.length) findHits.innerHTML = '<p class="mf-note">Two letters or more</p>';
        return;
      }

      var hits = recs.filter(function (r) { return r.hay.indexOf(q) !== -1; });

      if (! hits.length) {
        findHits.innerHTML = '<p class="mf-note">Nothing here by that name</p>';
        return;
      }

      hits.slice(0, LIMIT).forEach(function (r) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'mf-hit';

        var where = [r.row.sector, r.row.district].filter(Boolean).join(', ');

        b.innerHTML = '<b></b><span></span>';
        b.querySelector('b').textContent = r.row.name || 'Not named';
        b.querySelector('span').textContent =
          (r.row.upi ? r.row.upi + ' · ' : '') + (r.row.owner || where || '');

        b.addEventListener('click', function () { show(r); });
        findHits.appendChild(b);
      });

      if (hits.length > LIMIT) {
        var more = document.createElement('p');
        more.className = 'mf-note';
        more.textContent = (hits.length - LIMIT) + ' more - keep typing';
        findHits.appendChild(more);
      }
    };

    findInput.addEventListener('input', search);

    /* Enter takes the first hit, which is what a reader who typed a
       whole UPI expects and saves them a second gesture. */
    findInput.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault();
      var first = findHits.querySelector('.mf-hit');
      if (first) first.click();
    });

    if (findBtn) {
      findBtn.addEventListener('click', function () {
        var open = findPanel.hidden;
        findPanel.hidden = ! open;
        findBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        findBtn.classList.toggle('on', open);
        if (open) findInput.focus();
      });
    }

    asControl(findPanel);
  }

  /* Home is the view the map opens at - every located premises in
     scope - rather than whatever a panel has since narrowed it to. It
     is the same call either way, which is what makes the button honest:
     it goes back to exactly where the map began. */
  function goHome() {
    if (bounds.length === 1) map.setView(bounds[0], 15);
    else if (bounds.length) map.fitBounds(bounds, { padding: [40, 40] });
    else map.setView([-1.9441, 30.0619], 12);
  }

  document.getElementById('map-home')?.addEventListener('click', goHome);

  apply();
  goHome();

  /* The wheel zooms once the reader has clicked into the map, so
     scrolling the page past it does not scroll the map instead. */
  map.on('click', function () { map.scrollWheelZoom.enable(); });
  map.on('mouseout', function () { map.scrollWheelZoom.disable(); });

  /* The map is not a Chart.js canvas, so it registers its own resize -
     Leaflet calls it invalidateSize() - under the same lookup the
     full-view frame uses for every chart. Moving the map's own div into
     the frame (rather than drawing a second map) is also how the full
     view can never disagree with the small one: there is only ever the
     one map. */
  window.__charts['cok-map'] = { resize: function () { map.invalidateSize(); } };

  /* ---------- Where the reader is ----------
     Leaflet asks the browser, the browser asks the person, and the
     answer lands in one of the two handlers below. A refusal is told
     plainly on the button rather than left to look like a button that
     does nothing - and the commonest refusal is not a refusal at all
     but the page being served over plain HTTP, which every browser now
     turns down outright. */
  var locateBtn = document.getElementById('map-locate');
  var hereMark  = null;
  var hereRing  = null;

  if (locateBtn && navigator.geolocation) {
    locateBtn.addEventListener('click', function () {
      locateBtn.classList.add('busy');
      locateBtn.title = 'Finding you…';
      map.locate({ setView: true, maxZoom: 16, enableHighAccuracy: true, timeout: 12000 });
    });

    map.on('locationfound', function (e) {
      locateBtn.classList.remove('busy');
      locateBtn.classList.add('on');
      locateBtn.title = 'Show my location';

      if (hereMark) map.removeLayer(hereMark);
      if (hereRing) map.removeLayer(hereRing);

      /* The dot is where the device thinks it is; the ring is how sure
         it is. Drawn in a different colour from the premises for the
         one reason colour is worth spending here - this one point is
         not an inspection. */
      hereRing = L.circle(e.latlng, {
        radius: e.accuracy || 0, weight: 1,
        color: '#2980B9', fillColor: '#2980B9', fillOpacity: .12
      }).addTo(map);

      hereMark = L.circleMarker(e.latlng, {
        radius: 6, weight: 2, color: '#fff',
        fillColor: '#2980B9', fillOpacity: 1
      }).addTo(map).bindPopup('You are here').openPopup();
    });

    map.on('locationerror', function (e) {
      locateBtn.classList.remove('busy');
      locateBtn.title = window.isSecureContext === false
        ? 'Your browser only shares a location over HTTPS'
        : (e && e.message ? e.message : 'Could not find your location');

      /* Said once, where the reader is looking, rather than in a dialog
         they have to dismiss. */
      locateBtn.classList.add('failed');
      setTimeout(function () { locateBtn.classList.remove('failed'); }, 2500);
    });
  } else if (locateBtn) {
    locateBtn.disabled = true;
    locateBtn.title = 'This browser cannot share a location';
  }

  /* ---------- The city itself ----------
     Kigali in the clear and everywhere else dimmed, which is one shape
     drawn once: a rectangle over the world with the city's three
     districts punched out of it as holes. Fetched rather than inlined -
     it is the same 9KB on every load and the browser caches a file
     where it cannot cache markup. A failure here leaves the map exactly
     as it was without the highlight, which is why nothing below depends
     on it. */
  fetch(cityGeoUrl)
    .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
    .then(function (geo) {
      var holes = [];

      geo.features.forEach(function (f) {
        f.geometry.coordinates.forEach(function (ring) {
          holes.push(ring.map(function (c) { return [c[1], c[0]]; }));
        });
      });

      if (! holes.length) return;

      /* The outer ring stops at Mercator's own limit rather than at the
         pole, which has no place on this projection. */
      var world = [[-85, -180], [-85, 180], [85, 180], [85, -180]];

      L.polygon([world].concat(holes), {
        pane: 'cokCity', interactive: false, stroke: false,
        fillColor: '#8b908b', fillOpacity: .5
      }).addTo(map);

      /* And the city lifted a little out of the grey it sits in, with
         its district borders drawn on it. */
      L.geoJSON(geo, {
        pane: 'cokCity', interactive: false,
        style: { color: '#5e9a58', weight: 1.2, opacity: .95,
                 fillColor: '#ffffff', fillOpacity: .16 }
      }).addTo(map);
    })
    .catch(function () { /* no highlight, and the map is unharmed */ });
})();

/* ═══════ Full view ═══════
   Whatever the button names is moved into the shared frame as it
   stands, rather than redrawn there, so the full view can never show
   something different from the small one - it is the same widget, only
   bigger. A Chart.js canvas and a Leaflet map both answer to resize()
   through window.__charts. */
(function () {
  var modal = document.getElementById('chart-modal');
  if (! modal) return;

  var body     = document.getElementById('chart-modal-body');
  var title    = document.getElementById('chart-modal-title');
  var closeBtn = document.getElementById('chart-modal-close');

  var homeParent = null, homeNext = null, openEl = null, openKey = null;

  function resizeOpen() {
    var w = openKey && window.__charts ? window.__charts[openKey] : null;
    if (w && typeof w.resize === 'function') w.resize();
  }

  function open(btn) {
    var key = btn.dataset.chart;
    var el  = document.getElementById(key);
    if (! el || openEl === el) return;

    openEl     = el;
    openKey    = key;
    homeParent = el.parentElement;
    homeNext   = el.nextSibling;

    title.textContent = btn.dataset.title || '';

    body.appendChild(el);
    modal.classList.add('on');
    document.documentElement.style.overflow = 'hidden';

    /* Resizing in the same tick as the display change measures the
       frame before the browser has laid it out, so the widget redraws
       at the old, small size. Two animation frames - one for the
       display change to take effect, one for the resize - is the
       reliable way to wait for that layout. */
    requestAnimationFrame(function () { requestAnimationFrame(resizeOpen); });
  }

  function dismiss() {
    if (! openEl) return;

    if (homeNext) homeParent.insertBefore(openEl, homeNext);
    else homeParent.appendChild(openEl);

    modal.classList.remove('on');
    document.documentElement.style.overflow = '';
    resizeOpen();
    openEl = null;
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

  window.addEventListener('resize', function () {
    if (modal.classList.contains('on')) resizeOpen();
  });
})();
</script>
@endpush

@push('styles')
{{-- The executive overview's own type stack, taken whole.

     Inter was here before, and on the narrow question of legibility at
     11px it is the better face - a taller x-height, and 1, l and I
     drawn as three different shapes. But the two dashboards are opened
     by the same people on the same machines, and a product that
     changes its lettering between two screens reads as two products.
     Consistency is worth more than the margin, so this page now sets
     the same four faces the executive page sets, in the same order.

     Avenir Next is Esri's own and is installed on Macs; Nunito Sans is
     the closest free stand-in and is what actually renders on Windows,
     where Avenir Next never is. Segoe UI backs both up if the web font
     does not arrive.

     To go back to Inter it is this link and the two --f- lines below,
     and nothing else. --}}
<link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
  /* ═══════════════════════════════════════════════════════════════
     An officer's desk, arranged the way the executive overview is

     That page already solved this: fit one screen, give the map the
     middle and the most room, keep the gaps tight because every pixel
     between two cards is a pixel the map does not get. Its class names
     are reused here on purpose - .ops-grid, .ops-left, .ops-lower,
     .ops-mapcol, .ops-right, .ops-indicators - so a reader who knows
     one page knows this one, and the sizing below is the same sizing
     that page proved.

     What is NOT taken from it is the Esri skin: the grey-green page and
     the green header belong to a screen whose topbar carries nothing,
     and this one's topbar carries My Box - which is where an officer's
     returned letters and owed signatures are, and the only place they
     are now. So the page keeps the app's own colours and its own
     topbar, and borrows the arrangement.

     All of it is scoped to this page by living in a pushed block - no
     other screen moves with it.
     ═══════════════════════════════════════════════════════════════ */

  /* ═══════ Type ═══════
     One face, one scale, and a floor. Every size on this page comes
     from the six steps below, and the smallest of them is 10.5px -
     below that an uppercase label is decoration rather than
     information.

     --f-head and --f-body are the same face here. The app sets the
     second to a serif, which is right for the pages that hold prose
     and wrong for a grid of figures: a serif's strokes thin out at
     11px and its figures are drawn for running text, not columns. */
  body{
    --f-head:'Avenir Next','Avenir Next LT Pro','Nunito Sans','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Avenir Next','Avenir Next LT Pro','Nunito Sans','Segoe UI',Helvetica,Arial,sans-serif;

    /* The steps, for reference - the rules below state their own
       sizes so each can be read where it is used, but nothing on this
       page sits between them:
         10.5  labels and captions, uppercase, the floor
         11.5  secondary lines
         12.5  rows and body text
         13    card headings
         17-26 the figures inside cards
         32-34 the two figures the page leads with            */
    font-size:13px;
  }

  /* Proportional figures read better at display sizes - a tabular 121
     looks loose at 32px - so tabular is asked for only where numbers
     have to line up down a column. */
  .futbl,.st-mv,.mt-row b,.fu-chip,.pill{font-variant-numeric:tabular-nums}

  /* ═══════ Header ═══════
     The executive overview's header, which the app's own topbar
     becomes here rather than a second bar being stacked under it:
     white on green, title and subtitle on one line, and 48px tall
     instead of 64. Sixteen pixels is a sixteenth of the map's height
     on a laptop, which is what buys it.

     --topbar-h drives the sidebar's own offset and the backdrop's
     (see :root in layouts/app.blade.php, where the 64 is set), so
     changing it here keeps all three in step.

     One deliberate difference from the executive page: it hides My
     Box, because the oversight roles work out of a panel on the
     dashboard itself. This page does not - with the notices feed
     gone, the topbar's badges are the ONLY place an officer is told
     about a returned letter or an owed signature, so the button stays
     and is restyled to read on green rather than removed. */
  body{
    --topbar-h:48px;

    /* ─── The page's own palette ───
       Full white where white is meant: the app's --canvas is #F7F9FB,
       an off-white that reads as grubby next to a map. Cards, tiles
       and figures all sit on #FFFFFF here, and the only greys left
       are the ones doing a job - a card's head band and a table's
       header row, where grey is the separation.

       Every value is measured against the surface it carries text on:
         ink on white        #000000  21.0:1
         body on white       #333333  12.6:1
         label on white      #5A6470   5.6:1
         white on head green #4A7A45   5.1:1   (AA at any size)
       The green the executive page uses for its header, #7bb974, is
       2.3:1 under white text - it fails, so this page uses the darker
       step of the same hue rather than copying the failure. */
    --paper:#FFFFFF;
    --band:#EDF1F4;
    --line:#D7DEE4;
    --ink:#000000;
    --body-text:#333333;
    --label:#5A6470;
    --head-green:#4A7A45;

    /* Status, at full strength. These four are the app's own
       compliance bands and are not retuned here - the map draws
       markers in them, and a dashboard whose card disagreed with its
       own map about what "poor" looks like would be worse than a
       dull one. */
    --ok:#2E7D32;
    /* One step darker than it looks like it needs: --warn is used as a
       bar, where nothing sits on it, AND as the follow-up card's head
       band, where 10.5px white text does. #C25E00 was 4.29:1 under
       white - just under the 4.5:1 floor for text that size. This is
       5.16:1, same hue. */
    --warn:#AE5400;
    --bad:#C62828;
    --accent:#1565C0;
  }

  /* Full white, and a firmer hairline than the app's #E0E0E0 - at
     this density the border is what separates one card from the next,
     so it has to be seen. */
  body{--white:var(--paper); --canvas:var(--paper); --border:var(--line)}

  .topbar{background:var(--head-green);padding:0 12px;box-shadow:none;border-bottom:0}
  .topbar .brand>div{display:flex;align-items:baseline;gap:9px;flex-wrap:wrap}
  .topbar .brand h1{font-size:14px;font-weight:700;letter-spacing:0;color:#fff}
  .topbar .brand p{font-size:10.5px;font-weight:600;letter-spacing:.6px;
                   color:rgb(255 255 255 / 88%)}
  /* The City's mark, with nothing behind it. The artwork carries its
     own transparency; the panel the app puts behind it was there to
     separate it from a white bar and is only in the way on a coloured
     one. The lettered fallback keeps a faint panel, because three
     white letters on green need an edge to sit on - but the real logo
     gets none. */
  .topbar .mark-img{width:28px;height:28px;background:none;object-fit:contain}
  .topbar .mark{width:24px;height:24px;background:rgb(255 255 255 / 22%);font-size:10.5px}
  .menu-toggle{border-color:rgb(255 255 255 / 55%);color:#fff;padding:5px 9px}
  .menu-toggle:hover{background:rgb(255 255 255 / 18%);color:#fff}
  .menu-toggle .bars i{background:#fff}
  .menu-toggle .lbl{display:none}

  /* Who is reading - the only place the page says so now that the
     greeting has gone, so it stays rather than being hidden. */
  .tb-right{gap:9px}
  .tb-right .who b{font-size:11.5px;color:#fff}
  .tb-right .who span{font-size:10.5px;color:rgb(255 255 255 / 85%)}
  .tb-btn{font-size:10.5px;padding:6px 11px;border-color:rgb(255 255 255 / 55%);color:#fff}
  .tb-btn:hover{background:rgb(255 255 255 / 18%);border-color:#fff;color:#fff}
  /* My Box is the one button on the bar that is a destination rather
     than a utility, so it is solid where the others are outlined. */
  .tb-btn.tb-box{background:var(--paper);border-color:var(--paper);
                 color:#2F5A2B;font-weight:700}
  .tb-btn.tb-box:hover,.tb-btn.tb-box.on{background:#EAF2E8;color:#22401F}

  /* The window's height, handed down rather than measured. The content
     box takes the viewport minus the app's own topbar, lays its
     children in a column, and the grid is told to take whatever is
     left - exact by construction, with no panel height to keep in step.

     overflow-y:auto rather than hidden, because the grid carries a
     floor of its own: on a short window it holds that floor and the
     page scrolls, which beats panels squeezed to nothing. */
  .content{display:flex;flex-direction:column;padding:8px 10px;
           height:calc(100vh - var(--topbar-h));overflow-y:auto}
  .container{display:flex;flex-direction:column;flex:1;min-height:0;
             max-width:none;margin:0}

  /* ═══════ The filter line ═══════
     The executive overview's filter, in its own shape: one outlined
     line of inline controls about 26px tall, each naming itself in its
     first option so the row of labels above them is a row the page
     does not spend. 26px against the 59px the labelled version took.

     A control with something chosen in it lights up, which is the
     whole of the feedback - there is no second place that says what is
     in force. */
  .ops-filters{background:var(--paper);border:1px solid var(--line);
               border-top:2px solid var(--head-green);
               margin:0 0 8px;padding:3px 8px;flex-shrink:0;
               display:block;box-shadow:none}
  /* One row, and one row only. nowrap rather than wrap, because a
     filter that becomes two lines on a narrow window takes the second
     line off the map - and the map is the panel that suffers most from
     losing it. Where the row genuinely runs out of width the controls
     scroll sideways instead, which is what the executive page does with
     its own activity control; the scrollbar is hidden because a control
     half off the edge is its own cue.

     What scrolls is the controls alone. The actions beside them - Reset
     and Inspect - are pinned to the right of the row and never move:
     they are what a reader goes to the line to press, and with the
     scrollbar hidden anything that scrolls out of sight is gone
     silently. A 125% browser zoom was enough to take both of them. */
  .of-bar{display:flex;align-items:center;gap:6px;min-height:28px}
  .of-controls{flex:1 1 auto;min-width:0;display:flex;align-items:center;gap:6px;
               flex-wrap:nowrap;overflow-x:auto;overflow-y:hidden;scrollbar-width:none}
  .of-controls::-webkit-scrollbar{display:none}
  .of-acts{flex:0 0 auto;display:flex;align-items:center;gap:6px;margin-left:auto}
  /* Each control may give up width down to its own content before the
     row resorts to scrolling. */
  .of-sel,.of-upi,.of-datebtn{min-width:0}
  .of-fixed{font-family:var(--f-head);font-size:11.5px;font-weight:700;color:var(--ink);
            white-space:nowrap;flex-shrink:0;padding:0 2px}

  .of-sel{font-family:var(--f-head);font-size:11.5px;font-weight:600;color:var(--ink);
          background:var(--paper);border:1px solid var(--line);
          height:24px;padding:0 4px;max-width:132px;flex-shrink:0;cursor:pointer}
  .of-sel.of-wide{max-width:168px}
  .of-sel:hover:not(:disabled){border-color:var(--head-green)}
  .of-sel:focus{outline:none;border-color:var(--head-green)}
  .of-sel:disabled{color:var(--body-text);background:var(--band);cursor:default}
  .of-sel.on{background:var(--head-green);border-color:var(--head-green);color:var(--paper)}

  .of-upi{font-family:var(--f-body);font-size:11.5px;color:var(--ink);
          background:var(--paper);border:1px solid var(--line);
          height:24px;padding:0 7px;width:92px;flex-shrink:0}
  .of-upi:focus{outline:none;border-color:var(--head-green)}
  .of-upi.on{border-color:var(--head-green);font-weight:700}

  /* A hairline between where the work is and what the work is. */
  .of-div{width:1px;height:16px;background:var(--line);flex-shrink:0}

  /* The popover keeps the app's own styling; only the button that
     opens it is brought down to this line's height. */
  .of-date{flex-shrink:0;position:relative}
  .of-datebtn{height:24px;min-width:0;width:auto;padding:0 7px;gap:6px;
              font-family:var(--f-head);font-size:11.5px;font-weight:600;
              background:var(--paper);border-color:var(--line);color:var(--ink)}
  .of-datebtn:hover{border-color:var(--head-green)}
  .of-datebtn.on{background:var(--head-green);border-color:var(--head-green);color:var(--paper)}
  .of-datebtn.on i{color:var(--paper)}
  .ops-filters .date-pop{width:216px;max-height:none;overflow:visible}

  .of-reset{display:inline-flex;align-items:center;gap:5px;height:24px;padding:0 9px;
            border:1px solid var(--line);background:var(--paper);
            font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.6px;
            text-transform:uppercase;color:var(--label);text-decoration:none;
            flex-shrink:0;transition:all .15s}
  .of-reset:hover,.of-reset.live{border-color:var(--head-green);color:var(--head-green)}
  .of-reset i{display:inline-flex;align-items:center;justify-content:center;min-width:15px;
              height:15px;background:var(--head-green);color:var(--paper);font-style:normal;
              font-size:10.5px;font-weight:700}

  /* Inspect closes the line, after Reset. The whole action group is
     already pushed right by .of-acts, so this no longer carries an
     auto margin of its own - inside that group it would have pushed
     Inspect away from Reset. */
  .of-go{flex-shrink:0}
  .of-go #inspect-btn{height:24px;padding:0 13px;font-size:10.5px;letter-spacing:.7px;
                      display:inline-flex;align-items:center}

  /* ═══════ The grid ═══════
     A plain stack under 1100px - this many panels cannot both fit one
     screen and stay readable at that width, and the executive overview
     gives up on it too. The real arrangement is from 1100px up. */
  .ops-grid{display:flex;flex-direction:column;gap:8px}
  .ops-left,.ops-lower,.ops-mapcol,.ops-right{display:flex;flex-direction:column;gap:8px;min-width:0}
  /* 164px is what an indicator needs at this type scale: the
     longest caption - "Inspections completed" - wraps to two lines
     below it, and a tile that is two lines tall beside three that are
     one is the row looking broken. */
  .ops-indicators{display:grid;gap:8px;grid-template-columns:repeat(auto-fit,minmax(164px,1fr))}

  @media(min-width:1100px){
    /* The shell that gives the desk a height to divide.
       The window, less the topbar above it and .content's own padding
       (22px over, 40px under). Without this the grid's flex:1 below
       asked for a share of nothing - .content and .container are plain
       blocks - and the page scrolled instead of fitting. */
    .ops-page{display:flex;flex-direction:column;
              height:calc(100vh - var(--topbar-h) - 62px)}

    /* One screen: whatever the column above has left, and a floor
       under it - below 520px the panels are cramped rather than dense,
       so the grid keeps its height and .content scrolls instead. */
    .ops-grid{flex-direction:row;align-items:stretch;flex:1;min-height:520px}
    .ops-left{flex:0 0 70%;max-width:70%}
    .ops-right{flex:1;min-width:268px}
    .ops-indicators{flex:0 0 auto}
    .ops-lower{flex-direction:row;align-items:stretch;flex:1;min-height:0}
    /* The narrow card beside the map, the share the reference gives
       its own breakdown. */
    .ops-lower .stand-card{flex:0 0 26%;max-width:26%;min-height:0}
    .ops-mapcol{flex:1;gap:5px;min-height:0}
    /* The map takes what the strip above and the band below do not.
       Both of those are sized by their content, so the map is the one
       panel that grows with the window - which is the point. */
    .map-card{flex:1;min-height:0}
    /* The three status cards are sized by their own content; the two
       charts divide what is left. The trend takes the larger share: it
       carries six labelled bars where the activity chart carries two
       or three rows. */
    .ops-right .ops-open{flex:0 0 auto}
    .ops-right .trend-card{flex:55;min-height:0}
    .ops-right .type-card{flex:45;min-height:0}
    .type-card .chart-box{min-height:0}
    /* One screen means the column's height is fixed and the cards
       divide it, so the chart box has to be free to shrink - a floor
       of its own would push the card past its share and give the page
       a scrollbar on a shorter screen. The floor below stays for the
       stacked layout, where nothing constrains the height and a chart
       would otherwise collapse to nothing. */
    .trend-card .chart-box{min-height:0}
  }

  /* ═══════ A card ═══════
     Outlined rather than shadowed, and square: at this density a
     shadow on every card turns the page grey. The head is a fixed
     row and the body takes the rest. Nothing on the page scrolls
     inside a card any more - the two lists that used to are gone, and
     what is left either fits or fills. */
  .card{display:flex;flex-direction:column;min-height:0;background:var(--paper);
        border:1px solid var(--line);box-shadow:none;margin:0;padding:0;overflow:hidden}
  /* The one grey on the page that is deliberate: a card's head band,
     where the tint and the hairline together are what separate the
     title from the figures under it. */
  .cd-head{display:flex;align-items:center;gap:9px;flex-shrink:0;
           padding:6px 10px;border-bottom:1px solid var(--line);background:var(--band)}
  .cd-head h3{font-family:var(--f-head);font-size:13px;font-weight:800;letter-spacing:.2px;
              color:var(--ink);margin:0;flex:1;min-width:0;
              overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .cd-note{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.7px;
           text-transform:uppercase;color:var(--label);flex-shrink:0}
  .cd-link{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.4px;
           color:var(--accent);text-decoration:none;flex-shrink:0}
  .cd-link:hover{text-decoration:underline}
  .cd-body{padding:8px 10px;min-height:0;display:flex;flex-direction:column}
  .cd-empty{font-size:11.5px;color:var(--body-text);line-height:1.5;margin:0}
  .cd-body{background:var(--paper)}

  /* ═══════ Indicators ═══════
     The reference's indicator widget: its caption at the top, the
     figure large and centred underneath, and one quiet line of context
     below it. Plain ink, not a band colour - colour on this page
     belongs to the map and to the claims on the worklist. */
  .ops-indicators .stat{display:flex;flex-direction:column;background:var(--paper);
        border:1px solid var(--line);border-top:3px solid var(--accent);
        box-shadow:none;padding:6px 11px 8px;min-height:0;text-decoration:none;
        transition:background .15s}
  .ops-indicators .stat:hover{background:#F4F8FC}
  .ops-indicators .stat span{font-family:var(--f-head);font-size:11.5px;font-weight:700;
        letter-spacing:0;text-transform:none;color:var(--ink);margin:0;line-height:1.25}
  /* Proportional figures, not tabular: a number this size set on
     0-widths reads loose. Tabular is for columns that must align. */
  .ops-indicators .stat b{flex:1;display:flex;align-items:center;justify-content:center;
        font-family:var(--f-head);font-size:32px;font-weight:800;letter-spacing:-1.4px;
        color:var(--ink);line-height:1;padding:3px 0}
  .ops-indicators .stat em{font-style:normal;font-size:10.5px;color:var(--body-text);
        text-align:center;line-height:1.3}
  /* The one tile that carries two links rather than being one; the
     inner anchor takes the flex growth the figure needs so the tile
     still sizes like its neighbours. */
  .ops-indicators .st-main{display:flex;flex-direction:column;flex:1;min-height:0;
        text-decoration:none;color:inherit}
  .ops-indicators .st-sub{font-size:10.5px;color:var(--body-text);text-align:center;
        line-height:1.3;text-decoration:none;border-bottom:1px solid var(--line);
        align-self:center}
  .ops-indicators .st-sub:hover{color:var(--accent);border-bottom-color:var(--accent)}

  /* ═══════ Where I stand ═══════ */
  /* The one card on the page whose content can genuinely outgrow its
     share of a short window: a figure, a meter, four counts, the
     Timeliness mark and the follow-up card under it. A .card is
     overflow:hidden, so what did not fit was not merely below the fold
     - it was cut off and unreachable, and the follow-up card is last in
     the column, which is to say it was the piece that disappeared.
     The body takes the card's remaining height and scrolls inside
     itself if it has to. The page itself still does not scroll. */
  .stand-card .cd-body{gap:0;flex:1;min-height:0;overflow-y:auto}
  .st-fig{font-family:var(--f-head);font-size:34px;font-weight:800;line-height:1;
          letter-spacing:-1.8px;text-align:center;color:var(--ink)}
  .st-fig i{font-style:normal;font-size:16px;font-weight:700;letter-spacing:0}
  .st-cap{font-family:var(--f-head);font-size:10.5px;font-weight:700;color:var(--label);
          text-align:center;margin:5px 0 6px}
  /* The tone classes no longer paint the figure - every number on
     this page is solid black, because the number is what a reader came
     for and black on white is 21:1. State is carried beside the digits
     instead: the meter under them, the accent along the card's top
     edge, and the pills. The one figure still allowed a colour is a
     count that IS a warning - see .st-figs div.bad below. */
  /* The meter's unfilled track is a lighter step of the colour its
     fill carries, so the state reads across the whole bar rather than
     only along the filled part. */
  .meter{height:9px;overflow:hidden}
  .meter-fill{height:100%;transition:width .6s cubic-bezier(.645,.045,.355,1)}
  .meter{background:var(--band);border:1px solid var(--line)}
  .m-good .meter-fill{background:var(--ok)}
  .m-fair .meter-fill{background:#558B2F}
  .m-weak .meter-fill{background:var(--warn)}
  .m-poor .meter-fill{background:var(--bad)}

  .st-figs{display:grid;grid-template-columns:1fr 1fr;gap:5px;margin-top:9px}
  .st-figs div{background:var(--paper);border:1px solid var(--line);
               padding:7px 4px;text-align:center}
  /* The one figure that keeps a colour: a count of work past its date
     is a warning, and a warning that looks like every other number is
     not a warning. */
  .st-figs div.bad{background:#FFF4F3;border-color:var(--bad)}
  .st-figs b{display:block;font-family:var(--f-head);font-size:17px;font-weight:800;
             color:var(--ink);line-height:1}
  .st-figs div.bad b{color:var(--bad)}
  .st-figs span{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:700;
                letter-spacing:.4px;text-transform:uppercase;color:var(--label);margin-top:2px}

  .st-mark{margin-top:auto;padding-top:9px;border-top:1px solid var(--border);
           display:flex;align-items:center;gap:7px;flex-wrap:wrap}
  .st-mlab{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.9px;
           text-transform:uppercase;color:var(--label);flex-shrink:0}
  .st-mark .track{flex:1;min-width:52px;height:8px;background:var(--band);
                  border:1px solid var(--line);overflow:hidden}
  .st-mark .fill{height:100%}
  .st-mv{font-family:var(--f-head);font-size:11.5px;font-weight:700;color:var(--ink);
         font-variant-numeric:tabular-nums;flex-shrink:0}
  .st-mnone{font-size:10.5px;color:var(--label);flex:1 1 100%}

  /* ═══════ Today's task ═══════
     A strip, not a card: it is a sentence and two buttons, and every
     pixel it does not take is a pixel the map gets. */
  /* margin:0 is not decoration - the strip is a <section>, and the
     shared layout gives a bare section 22px of bottom margin. Without
     this the column's own 5px gap would read as 27px, and the map
     would start a line and a half lower than it should. */
  .today{display:flex;align-items:center;gap:12px;flex-wrap:wrap;flex-shrink:0;margin:0;
         background:var(--white);border:1px solid var(--border);
         border-left:3px solid var(--ok);padding:5px 10px}
  .today.late{border-left-color:var(--bad)}
  .td-body{flex:1;min-width:0;line-height:1.3}
  .td-eyebrow{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:1.1px;
              text-transform:uppercase;color:var(--ok);margin-right:7px}
  .today.late .td-eyebrow{color:var(--bad)}
  .td-body strong{font-family:var(--f-head);font-size:12.5px;font-weight:700;color:var(--ink)}
  .td-meta{display:block;font-size:10.5px;color:var(--body-text)}
  .td-act{display:flex;gap:6px;flex-shrink:0}

  /* ═══════ Draft, In review, Returned ═══════
     Three cards above the trend, built like the indicators at the
     top: caption, figure, one quiet line under it. The figure is black
     like every other on the page; the state is the bar down the left
     edge, which is where a reader's eye goes for "is this a problem"
     without having to read a colour off a digit. */
  .ops-open{display:grid;gap:6px;grid-template-columns:repeat(3,1fr);flex-shrink:0}
  .open-card{display:flex;flex-direction:column;align-items:center;
             background:var(--paper);border:1px solid var(--line);
             border-left:3px solid var(--line);padding:6px 8px 7px;
             text-decoration:none;transition:all .15s}
  .open-card:hover{background:var(--band)}
  .open-card.on{border-left-color:var(--warn)}
  .open-card.bad{border-left-color:var(--bad)}
  .oc-cap{font-family:var(--f-head);font-size:11.5px;font-weight:800;color:var(--ink);
          line-height:1.2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:100%}
  .open-card b{font-family:var(--f-head);font-size:24px;font-weight:800;line-height:1.1;
               color:var(--ink);letter-spacing:-.9px}
  .open-card small{font-size:10.5px;color:var(--body-text);line-height:1.2;white-space:nowrap;
                   overflow:hidden;text-overflow:ellipsis;max-width:100%}

  /* ═══════ Money my own visits raised ═══════
     The band under the map, three cards wide. An amount is a number
     too, so it is black; the unit rides small and quiet beside it so
     the digits are what the eye lands on. */
  .ops-fines{display:grid;gap:6px;grid-template-columns:repeat(3,1fr);flex-shrink:0}
  .fine-card{display:flex;flex-direction:column;align-items:center;
             background:var(--paper);border:1px solid var(--line);
             border-left:3px solid var(--line);padding:6px 8px 7px;
             text-decoration:none;transition:all .15s;min-width:0}
  .fine-card:hover{background:var(--band)}
  .fine-card.good{border-left-color:var(--ok)}
  .fine-card.bad{border-left-color:var(--bad)}
  .fc-cap{font-family:var(--f-head);font-size:11.5px;font-weight:800;color:var(--ink);
          line-height:1.2;white-space:nowrap}
  .fine-card b{display:flex;align-items:baseline;gap:4px;font-family:var(--f-head);
               font-size:20px;font-weight:800;line-height:1.15;color:var(--ink);
               letter-spacing:-.7px;font-variant-numeric:tabular-nums;
               max-width:100%;overflow:hidden}
  .fine-card b i{font-style:normal;font-size:10.5px;font-weight:700;letter-spacing:.4px;
                 color:var(--label)}
  .fine-card small{font-size:10.5px;color:var(--body-text);line-height:1.2;white-space:nowrap;
                   overflow:hidden;text-overflow:ellipsis;max-width:100%}

  /* ═══════ Follow-up required ═══════
     The card now sits under Timeliness, in the narrow column, so it is
     laid out down the page rather than across: caption, figure, the
     claims, the way in. The figure is black like every other on the
     page and the amber edge carries the state.

     The claim is always named in words beside its colour, never by
     colour alone - two adjacent pairs of the app's compliance bands
     are close enough that a reader with deuteranopia could not
     separate them. */
  /* It sits inside "Where I stand", under Timeliness - and it has to
     announce itself there, or a reader looking for it scans past it as
     one more line of the panel above. So it is given the full amber
     head band a card gets anywhere else on this page, not a hairline:
     at a glance it reads as its own card inside the panel, which is
     what it is. */
  /* Sticky to the foot of the panel, not merely last in it. Where the
     body above has to scroll, this stays in view: it is the one thing
     in the card that is a way through to somewhere else, and a reader
     cannot go looking for a control they have no reason to believe is
     there. Its own background and border are what let it sit over the
     rows sliding under it. */
  .fucard{display:block;width:100%;text-align:left;cursor:pointer;flex-shrink:0;
          position:sticky;bottom:0;z-index:2;height:auto;margin-top:9px;
          background:var(--paper);border:1px solid var(--warn);
          padding:0;transition:all .15s}
  .fucard.late{border-color:var(--bad)}
  .fucard:hover:not(:disabled){box-shadow:0 0 0 2px #FFF1E0}
  .fucard:disabled{cursor:default;border-color:var(--line)}
  .fucard:focus-visible{outline:2px solid var(--accent);outline-offset:1px}

  .fu-cap{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:800;
          letter-spacing:.8px;text-transform:uppercase;color:var(--paper);
          background:var(--warn);padding:4px 8px;text-align:left}
  .fucard.late .fu-cap{background:var(--bad)}
  .fucard:disabled .fu-cap{background:var(--label)}
  .fucard b{display:block;font-family:var(--f-head);font-size:28px;font-weight:800;
            line-height:1.05;letter-spacing:-1.1px;color:var(--ink);padding:5px 8px 2px}
  .fu-why{display:flex;gap:4px;flex-wrap:wrap;padding:0 8px}
  .fu-go{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:800;
         letter-spacing:.7px;text-transform:uppercase;color:var(--accent);
         padding:5px 8px 6px}
  .fu-none{display:block;font-size:10.5px;color:var(--body-text);line-height:1.4;
           padding:0 8px 7px}

  /* The three claims, each at full strength against a tint of itself -
     measured, not guessed: 7.0:1, 6.4:1 and 5.6:1 respectively. */
  .fu-chip{font-family:var(--f-head);font-size:10.5px;font-weight:800;letter-spacing:.2px;
           padding:3px 7px;white-space:nowrap}
  .fu-chip.poor{background:#FDECEA;color:#A81B1B}
  .fu-chip.weak{background:#FFF1E0;color:#9A4A00}
  .fu-chip.fair{background:#EEF6E4;color:#3D6B1F}

  /* ---- The list, which exists only inside the full-view frame ----
     display:none everywhere else, so the card needs no script to show
     and hide it: the frame moves the element in, and the rule below is
     what makes it appear. Moved back out, it disappears again. */
  #followup-list{display:none}
  .chart-modal-body #followup-list{display:block;padding:14px 16px}

  table.futbl{width:100%;border-collapse:collapse;font-size:13px}
  table.futbl th{text-align:left;padding:9px 11px;background:var(--band);
                 font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.8px;
                 text-transform:uppercase;color:var(--label);
                 border-bottom:2px solid var(--line);white-space:nowrap;
                 position:sticky;top:0;z-index:1}
  table.futbl td{padding:9px 11px;border-bottom:1px solid var(--line);
                 color:var(--body-text);background:var(--paper);vertical-align:top}
  table.futbl td strong{font-family:var(--f-head);color:var(--ink);font-weight:700}
  table.futbl tbody tr:hover td{background:var(--band)}
  table.futbl .num{text-align:right;white-space:nowrap}
  table.futbl .num .btn+.btn{margin-left:5px}
  table.futbl .pill{white-space:nowrap}
  .mini{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:600;
        letter-spacing:.2px;color:var(--label);margin-top:2px}
  /* A hairline in the claim's own colour down the left of the row, so
     the three groups read apart when the list is long. */
  tr.fu-overdue td:first-child{box-shadow:inset 3px 0 0 var(--bad)}
  tr.fu-due td:first-child{box-shadow:inset 3px 0 0 var(--warn)}
  tr.fu-short td:first-child{box-shadow:inset 3px 0 0 #8BC34A}
  .fl-more{font-size:12.5px;color:var(--body-text);margin-top:11px}

  /* The chart fills whatever its card was given; Chart.js is already
     running with maintainAspectRatio:false, so it follows. A floor
     under it for the stacked layout, where nothing constrains the
     height - below about 110px a six-bar chart stops being readable. */
  .trend-card .chart-box{position:relative;flex:1;min-height:110px;height:auto}

  /* ═══════ Pills, shared ═══════ */
  .pill{display:inline-block;padding:2px 8px;font-family:var(--f-head);font-size:10.5px;
        font-weight:700;letter-spacing:.2px}

  /* ═══════ The map ═══════
     z-index:0 rather than nothing: it makes the map's own box a
     stacking context, which keeps everything Leaflet draws inside it
     inside it. Leaflet gives its controls z-index 1000, and a plain
     position:relative parent is not a stacking context - so without
     this those controls are stacked against the whole page and paint
     over whatever sits above the map, the full-view frame included.

     The panels the map carries wear a neutral skin of their own: a map
     is a grey surface, and a panel in the page's own white on top of
     it reads as a hole rather than as a control. The four local tokens
     are declared on BOTH boxes deliberately - the buttons and panels
     start as children of .map-wrap and are then handed to Leaflet,
     which moves them inside #cok-map's own corners, and the full view
     moves #cok-map itself out of .map-wrap altogether. Tokens on the
     wrapper alone would stop being inherited at exactly that point,
     leaving the panels unskinned in the one view where they are
     largest. */
  .map-wrap,#cok-map{--mp-el:#f3f6f3; --mp-line:#d3d6d3; --mp-text:#343734; --mp-on:#5e9a58}

  /* The map card carries the map and nothing else, so it gives up its
     own padding: the map runs to the card's outline. The branch with
     no coordinates keeps the padding, having words in it. */
  .map-card .map-wrap{position:relative;z-index:0;flex:1;min-height:360px}
  .map-card #cok-map{height:100%;width:100%;background:var(--canvas)}
  .map-blank{padding:10px 12px}
  .map-blank h3{font-family:var(--f-head);font-size:12.5px;font-weight:700;color:var(--ink);
                margin-bottom:4px}
  @media(min-width:1100px){.map-card .map-wrap{min-height:0}}

  .map-tools{position:absolute;top:110px;right:8px;z-index:450;width:200px;
             max-height:62vh;overflow-y:auto;font-family:var(--f-head);
             background:var(--mp-el);border:1px solid var(--mp-line);
             box-shadow:0 1px 4px rgb(0 0 0 / 14%);padding:7px 9px 8px}
  /* Handed to Leaflet as one of the map's own controls (see the
     script), which positions and stacks it itself and carries it along
     when the map is moved into the full view. The absolute placement
     above is what holds it in the corner until then - and if Leaflet
     never loaded at all. */
  .map-tools.leaflet-control{position:static;z-index:auto;margin:6px 10px 0;clear:both;
                             max-height:calc(100% - 150px)}
  /* Leaflet's corner holds no height of its own, so a panel taller
     than the map was cut off at its edge rather than scrolling inside
     it - the max-height above has nothing to measure against until the
     corner has one. The corner ignores pointer events (Leaflet's own
     rule); only the control inside it takes them, so filling the
     height costs the map no clicks. */
  #cok-map .leaflet-top.leaflet-right{height:100%}

  /* The panel's own groups are <section> elements, and the shared
     layout styles a bare <section> as a card - white, padded and
     shadowed. Inside a panel on a map that reads as three stacked
     cards rather than three groups, so the card styling is taken back
     off here explicitly rather than left to specificity. */
  .map-tools .mt-sec{background:none;box-shadow:none;padding:0;margin:0;border:0;display:block}
  .mt-sec+.mt-sec{margin-top:7px;padding-top:7px;border-top:1px solid var(--mp-line)}
  .mt-sec h4{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.9px;
             text-transform:uppercase;color:var(--mp-text);margin:0 0 3px}
  .mt-row{display:flex;align-items:center;gap:7px;padding:4px 0;cursor:pointer;
          font-size:12.5px;font-weight:600;color:var(--mp-text);line-height:1.3}
  .mt-row input{margin:0;accent-color:var(--mp-on);flex-shrink:0;cursor:pointer}
  .mt-row i{display:inline-block;width:11px;height:11px;border-radius:50%;flex-shrink:0;
            box-shadow:0 0 0 1.5px #fff,0 0 0 2px rgb(0 0 0 / 12%)}
  .mt-row span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mt-row b{font-size:11.5px;font-weight:700;color:#6b6f6b;font-variant-numeric:tabular-nums}
  .mt-every{border-bottom:1px solid var(--mp-line);margin-bottom:3px;padding-bottom:5px}

  /* Square, symbol only, stacked as one bar in the map's corner - the
     shape Leaflet gives its own zoom control, so the basemap switcher
     Leaflet adds between them belongs to the same run of buttons
     rather than looking like a stray. */
  .map-btns{position:absolute;top:8px;right:8px;z-index:450;
            display:flex;flex-direction:column;background:var(--mp-el);
            border:1px solid var(--mp-line);box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  .map-btns.leaflet-control{position:static;z-index:auto;margin:10px 10px 0;clear:both}
  .map-btns button{width:30px;height:30px;display:flex;align-items:center;justify-content:center;
                   padding:0;border:0;background:none;cursor:pointer;color:var(--mp-text);
                   transition:background .15s,color .15s}
  .map-btns button+button{border-top:1px solid var(--mp-line)}
  .map-btns button svg{width:15px;height:15px;fill:currentColor;display:block}
  .map-btns button:hover{background:#eaf3e6;color:var(--mp-on)}
  .map-btns button.on{background:#7bb974;color:#fff}
  .map-btns button.busy{background:#eaf3e6;color:var(--mp-on);opacity:.7}
  .map-btns button.failed{background:#FDECEA;color:#C62828}
  .map-btns button:disabled{opacity:.45;cursor:not-allowed}
  .map-btns .chart-expand{position:static;width:30px;height:30px;border:0;background:none;
                          color:var(--mp-text)}
  .map-btns .chart-expand svg{width:15px;height:15px}
  .map-btns .chart-expand:hover{background:#eaf3e6;color:var(--mp-on)}

  /* Leaflet's own two controls, squared off to match the buttons they
     now sit among. */
  #cok-map .leaflet-control-layers{background:var(--mp-el);border:1px solid var(--mp-line);
                                   border-radius:0;box-shadow:0 1px 4px rgb(0 0 0 / 14%);
                                   margin:6px 10px 0}
  #cok-map .leaflet-control-layers-toggle{width:28px;height:28px;background-size:17px 17px}
  #cok-map .leaflet-bar{border:1px solid var(--mp-line);border-radius:0;
                        box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  #cok-map .leaflet-bar a{border-radius:0;color:var(--mp-text);background:var(--mp-el);
                          width:28px;height:28px;line-height:28px}
  #cok-map .leaflet-bar a:hover{background:#eaf3e6;color:var(--mp-on)}

  /* Find a premises: the tools panel's own skin, in the same corner,
     so the map carries one kind of panel rather than two. */
  .map-find{position:absolute;top:110px;right:8px;z-index:451;width:216px;
            font-family:var(--f-head);background:var(--mp-el);
            border:1px solid var(--mp-line);box-shadow:0 1px 4px rgb(0 0 0 / 14%);
            padding:7px 9px 8px}
  .map-find.leaflet-control{position:static;z-index:auto;margin:6px 10px 0;clear:both}
  .mf-lab{display:block;font-size:10.5px;font-weight:700;letter-spacing:.9px;
          text-transform:uppercase;color:var(--mp-text);margin-bottom:4px}
  #map-find-q{width:100%;height:26px;padding:0 7px;font-family:var(--f-body);font-size:12.5px;
              color:var(--mp-text);background:#fff;border:1px solid var(--mp-line)}
  #map-find-q:focus{outline:none;border-color:#7bb974}
  .mf-hits{max-height:40vh;overflow-y:auto;margin-top:5px}
  .mf-hit{display:block;width:100%;text-align:left;border:0;background:none;cursor:pointer;
          padding:5px 6px;border-top:1px solid var(--mp-line);line-height:1.3}
  .mf-hit:first-child{border-top:0}
  .mf-hit:hover{background:#eaf3e6}
  .mf-hit b{display:block;font-size:11.5px;font-weight:700;color:var(--mp-text);
            overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mf-hit span{display:block;font-size:10.5px;font-weight:600;color:#6b6f6b;
               overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mf-note{font-size:10.5px;font-weight:600;color:#6b6f6b;padding:5px 6px;margin:0}

  @media(max-width:699px){.map-tools{width:164px}.map-find{width:180px}}

  /* ═══════ Full view ═══════ */
  .chart-expand{position:absolute;top:0;right:0;z-index:5;width:28px;height:28px;
                display:flex;align-items:center;justify-content:center;
                border:1px solid var(--line);background:var(--paper);color:var(--label);
                cursor:pointer;font-size:14px;line-height:1;transition:all .15s}
  .chart-modal{display:none;position:fixed;inset:0;z-index:1200;background:rgba(20,24,28,.72)}
  .chart-modal.on{display:flex;align-items:stretch;justify-content:stretch}
  .chart-modal-card{background:var(--white);width:100%;max-width:none;height:100vh;
                    display:flex;flex-direction:column}
  .chart-modal-head{display:flex;align-items:center;justify-content:space-between;gap:14px;
                    padding:9px 16px;background:var(--head-green)}
  .chart-modal-head span{font-family:var(--f-head);font-size:14px;font-weight:700;color:#fff}
  .chart-modal-head button{border:0;background:none;font-size:24px;line-height:1;
                           color:#fff;cursor:pointer;padding:0 4px;opacity:.85}
  .chart-modal-head button:hover{opacity:1}
  /* The map's own div is what gets moved in here, so the frame hands
     it the whole remaining height rather than a fixed one. */
  .chart-modal-body{flex:1;position:relative;padding:0;min-height:0;overflow:auto}
  .chart-modal-body #cok-map{height:100%}
  .chart-modal-body canvas{max-height:100%}

  /* ═══════ Stacked, under 1100px ═══════
     The grid gives up the viewport height and the page scrolls - a
     column of panels each 160px tall is worse than a page that
     scrolls. */
  @media(max-width:1099px){
    .content{display:block;height:auto;overflow-y:visible}
    .container{display:block;min-height:0}
    .ops-lower{gap:8px}
  }
  @media(max-width:620px){
    .ops-open{grid-template-columns:1fr}
    .st-figs{grid-template-columns:1fr 1fr}
  }

  @media print{
    .fbar,.chart-expand,.chart-modal,.map-btns,.map-tools,.map-find{display:none!important}
    .content{display:block;height:auto;overflow:visible}
    .container{display:block}
    .ops-grid,.ops-lower{display:block}
  }
</style>
@endpush
