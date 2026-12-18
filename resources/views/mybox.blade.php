@extends('layouts.app')
@section('title', 'My Box')

@section('content')

@php
  /* What is on this desk, for the "your box is empty" test below.
     It counted three of the sections and there are now five, so an
     officer whose only outstanding work was a report to sign or a
     letter to write was told their box was empty - directly above the
     panel listing it. Every section that can hold work is counted. */
  $total = $myDrafts->count()
         + $awaiting->count()
         + $returned->count()
         + $documentDrafts->count()
         + $toSignCount
         + $lettersOwedCount
         + ($appealsToRespond ?? collect())->count();

  /* The inspection type's full name, for anyone reading this who does
     not already carry the type codes in their head. Falls back to the
     code itself rather than failing the whole page, in case a type is
     ever retired from config while old inspections still name it. */
  $typeName = function (?string $code) {
      if (! $code) return null;
      try {
          return \App\Http\Controllers\InspectionTypeController::resolve($code)['name'];
      } catch (\Throwable $e) {
          return Str::headline($code);
      }
  };

  /* "UPI · Inspection type", the one line every table below shows under
     a premises' name so a document can be placed and identified without
     opening it - the detail a Secretary or a Director asked for, read
     off the inspection a document rests on. */
  $context = function (?\App\Models\Inspection $inspection) use ($typeName) {
      if (! $inspection) return null;
      return collect([$inspection->entity?->upi, $typeName($inspection->type_code)])
          ->filter()->implode(' · ');
  };

  /* The compliance mark, where a mark means anything.
     ----------------------------------------------------------------
     Blank on a desk review and on a construction visit of either
     stage. A desk review reads an application against a checklist of
     what the file must contain; a construction visit checks works in
     progress against the approved permit. Neither proportion stands
     for the quality of anything - a foundation is laid correctly or it
     is not, and 62% of a permit's conditions is not a grade - so
     printing one as a percentage invites a reader to compare two
     things that do not compare.

     The figure is still computed and still stored. The rule is
     Inspection::scoreIsMeaningfulFor(); this only decides whether the
     cell prints it. */
  $mark = function (?\App\Models\Inspection $inspection) {
      if (! $inspection || ! $inspection->scoreIsMeaningful()) {
          return null;
      }

      return $inspection;
  };

  /* Zoning, building category, the team's decision and how long a
     row has waited now live in App\Services\MyBoxTable, which the
     export reads too. A column worked out here and worked out again
     there is how a file comes to disagree with the table it was
     downloaded from. */
  $tbl = \App\Services\MyBoxTable::class;

@endphp

{{-- ══════════════════════════════════════════════════════════════
     The page reads top to bottom in the order the work is urgent.

     It did not. The three panels of outstanding work were printed
     above the page's own title, so an officer landed halfway down
     their own desk and scrolled up to find out where they were, and
     the filter that narrows every section sat underneath the sections
     it narrows.

     The order now is: what the page is, the control that narrows it,
     a map of what is on it, and then the work itself in three groups -
     what cannot move without you, what is yours to finish, and what
     has already gone. Nothing that needs no action from you appears
     above something that does.
     ══════════════════════════════════════════════════════════════ --}}

{{-- ph-tight because there is no paragraph under the title any more:
     the shared rule already keeps less room beneath a head that does
     not explain its screen. --}}
<div class="page-head ph-tight">
  <div>
    <div class="crumb">{{ $role }}</div>
    {{-- No strapline. "Everything on your desk - inspections in
         progress, reports and letters awaiting your action, and work
         you have sent onward" described the page to somebody who was
         already looking at it, and cost two lines above the first row
         of work to do it. The sections name themselves. --}}
    <h2>My Box</h2>
  </div>
  <div class="head-actions">
    @can('inspection.create')
      @include('partials.inspect-button')
    @endcan
    <a href="{{ route('dashboard') }}" class="btn btn-ghost">Dashboard</a>
  </div>
</div>


{{-- ══════════ Filter bar ══════════
     Narrows every section below by the premises it concerns - district,
     sector, cell, UPI - and by the inspection itself - type, date. A
     letter or report is narrowed through the inspection it rests on, see
     MyBoxController::$onDocument, so one filter bar reaches the whole
     page rather than one page having six different ones.

     One row, and a shallow one. It stood two lines deep with a stacked
     caption over every control, which cost more vertical space than the
     first table beneath it - on a laptop an officer scrolled past the
     filter to reach the work. The captions are gone from the screen and
     kept for the screen reader: every select already says what it is in
     its own resting option ("All districts", "Any type"), and the two
     that do not - the dates - keep a short visible one, because a bare
     date box says nothing about which end of the range it is.

     The class is the shared one plus fbar-slim, so this page's own
     stylesheet can tighten it without touching the register, the work
     plan or any other screen that wears the same bar. --}}
<form method="get" class="fbar fbar-slim" id="fpanel"
      data-sector="{{ $filters['sector'] }}" data-cell="{{ $filters['cell'] }}">
  <div class="fb-fields">
    <div class="fb-group">
      <label for="district" class="sr-only">District</label>
      <select name="district" id="district" title="District">
        <option value="">All districts</option>
        @foreach(array_keys(config('kigali')) as $d)
          <option value="{{ $d }}" @selected($filters['district'] === $d)>{{ $d }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="sector" class="sr-only">Sector</label>
      <select name="sector" id="sector" title="Sector"><option value="">All sectors</option></select>
    </div>

    <div class="fb-group">
      <label for="cell" class="sr-only">Cell</label>
      <select name="cell" id="cell" title="Cell"><option value="">All cells</option></select>
    </div>

    <div class="fb-group">
      <label for="type" class="sr-only">Inspection type</label>
      <select name="type" id="type" title="Inspection type">
        <option value="">Any type</option>
        @foreach($types as $code => $name)
          <option value="{{ $code }}" @selected($filters['type'] === $code)>{{ $name }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="upi" class="sr-only">UPI</label>
      <input type="text" name="upi" id="upi" value="{{ $filters['upi'] }}"
             title="Parcel number" placeholder="UPI">
    </div>

    {{-- What was found, rather than where it was found.
         ----------------------------------------------------------
         A Director clearing a backlog works through one kind of
         finding at a time: every permanent closure, every Category 1
         building, every plot in a wetland. Until these existed the
         only way to do that was to read the whole queue.

         "Not yet decided" is its own choice rather than a blank,
         because it is a real state of the work - the team has not
         answered - and it is the pile a Director most often wants.
         It is not the same as a low score: the queue prints the
         score's band where the team decided nothing, but a band is
         arithmetic and not a finding to narrow a desk by. --}}
    <div class="fb-group">
      <label for="decision" class="sr-only">Decision</label>
      <select name="decision" id="decision" title="What the inspection team decided">
        <option value="">Any decision</option>
        <option value="none" @selected($filters['decision'] === 'none')>Not yet decided</option>
        @foreach(\App\Models\Inspection::DECISIONS as $code => $d)
          <option value="{{ $code }}" @selected($filters['decision'] === $code)>{{ $d['label'] }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="zoning" class="sr-only">Zoning</label>
      <select name="zoning" id="zoning" title="Master Plan zoning">
        <option value="">Any zoning</option>
        @foreach(config('zoning', []) as $groupName => $codes)
          <optgroup label="{{ $groupName }}">
            @foreach($codes as $code => $name)
              <option value="{{ $code }}" @selected($filters['zoning'] === $code)>{{ $code }} &mdash; {{ $name }}</option>
            @endforeach
          </optgroup>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="category" class="sr-only">Building category</label>
      <select name="category" id="category" title="Building category">
        <option value="">Any category</option>
        @foreach(\App\Support\BuildingCategory::all() as $c)
          <option value="{{ $c }}" @selected($filters['category'] === $c)>{{ $c }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group fb-inline">
      <label for="from">From</label>
      <input type="date" name="from" id="from" max="{{ date('Y-m-d') }}" value="{{ $filters['from'] }}">
    </div>

    <div class="fb-group fb-inline">
      <label for="to">To</label>
      <input type="date" name="to" id="to" max="{{ date('Y-m-d') }}" value="{{ $filters['to'] }}">
    </div>

    <div class="fb-group fb-end">
      <a href="{{ route('mybox') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>

  {{-- The desk as a file, narrowed exactly as the screen is.
       ----------------------------------------------------------------
       A Director is asked for the list - by the Mayor's office, at a
       Monday meeting, by a colleague taking the desk over - and the
       only answer used to be a screenshot. The links carry the query
       string the page was read with, so the spreadsheet is the queue as
       it stood and not the whole desk again. Both inspection-backed
       queues go into one file, each under its own heading, because that
       is how the desk was read.

       Outside the fields rather than among them: that row scrolls
       sideways on a narrow window, and a download a reader has to go
       looking for is a download they do not know is there.

       One control rather than three. The word Download and the three
       formats beside it spent four slots of a bar that already scrolls
       sideways, and asked the reader to choose a file format before
       they had decided to take a file at all. Export is the decision;
       the format is the detail, and it waits inside.

       Built on <details> rather than on a script, so it opens with no
       JavaScript at all and the keyboard reaches it the way it reaches
       any other control. The script below only closes it again on a
       click elsewhere or on Escape, which is courtesy rather than
       function. --}}
  @if($toSignCount || $lettersOwedCount)
    <details class="fb-dl" id="fb-export">
      <summary class="fb-reset" title="Export this desk as a file">
        Export
        {{-- The caret, drawn rather than typed: a character would
             inherit the uppercase letter-spacing around it and sit
             crooked. --}}
        <svg width="9" height="6" viewBox="0 0 9 6" aria-hidden="true" focusable="false">
          <path d="M1 1l3.5 3.5L8 1" fill="none" stroke="currentColor"
                stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </summary>
      <div class="fb-dl-menu" role="group" aria-label="File format">
        @foreach([
          'excel' => ['Excel', 'A spreadsheet, to sort and total'],
          'pdf'   => ['PDF',   'To print or table at a meeting'],
          'word'  => ['Word',  'To paste into a report'],
        ] as $format => $f)
          <a href="{{ route('mybox.export', ['format' => $format] + request()->query()) }}">
            <b>{{ $f[0] }}</b><span>{{ $f[1] }}</span>
          </a>
        @endforeach
      </div>
    </details>
  @endif
</form>

{{-- ---------- Summary ----------
     The figure and the detail it opens are one click apart: every tile
     jumps straight to the section it counts, so the summary is a map of
     the page rather than a number an officer has to go hunting for
     underneath. Assignments lead the row when there are any: work given
     to you by someone else is the one thing here you did not choose to
     start, and the one most easily forgotten. --}}

<div class="box-kicker kicker-lead">At a glance</div>
<div class="stats">
  {{-- In the order the sections themselves run, so the row reads as a
       map of the page rather than a set of numbers in their own order.
       Each tile jumps to the section it counts. A tile is printed only
       where its section exists for this person: a figure that opens
       nothing is worse than no figure. --}}
  @if(($assignmentCount ?? 0) > 0)
    {{-- Opens the Work Plan rather than the Assignments list: an
         Inspector never gives work out, so what they want from here is
         what they are down to do and when - the plan as it was planned
         for them. --}}
    <a href="{{ route('workplan') }}" class="stat asg-stat">
      <b>{{ $assignmentCount }}</b><span>{{ Str::plural('Assignment', $assignmentCount) }} to work</span>
    </a>
  @endif

  {{-- Act now --}}
  @if($toSignCount)
    <a href="#to-sign" class="stat r"><b>{{ $toSignCount }}</b><span>Awaiting my signature</span></a>
  @endif
  @if($canReview)
    <a href="#awaiting" class="stat r"><b>{{ $awaiting->count() }}</b><span>Awaiting my action</span></a>
  @endif

  {{-- Yours to finish --}}
  @if($lettersOwedCount)
    <a href="#letters-owed" class="stat y"><b>{{ $lettersOwedCount }}</b><span>Letters to write</span></a>
  @endif
  @if($canDraft)
    <a href="#returned" class="stat r"><b>{{ $returned->count() }}</b><span>Returned to me</span></a>
    <a href="#document-drafts" class="stat y"><b>{{ $documentDrafts->count() }}</b><span>Letters &amp; reports in draft</span></a>
  @endif
  @if($canInspect)
    <a href="#drafts" class="stat y"><b>{{ $myDrafts->count() }}</b><span>Inspections in progress</span></a>
  @endif

  {{-- Already moved on --}}
  @if($canDraft)
    <a href="#sent-on" class="stat"><b>{{ $sentOn->count() }}</b><span>Sent onward</span></a>
  @endif
  @if($canInspect)
    <a href="#completed" class="stat g"><b>{{ $myCompleted->count() }}</b><span>Completed by me</span></a>
  @endif
</div>


{{-- ---------- This desk's own clock ----------
     Where the desk has one. A Director is marked on how promptly they
     close the reviews the inspection teams send up - owed by 13:00 on
     the day after each report arrives - which is the other half of the
     mark those teams are given for handing it up. It sits directly
     under the summary because it is a figure about this desk rather
     than a queue of work, and above the queues because the two counts
     on it that matter - what is waiting, and what is already past its
     hour - are answered by working through exactly those queues. --}}
@if($marking ?? null)
  @include('partials.director-marking-card')
@endif


@if($total === 0 && $myCompleted->count() === 0)
  <section>
    <div class="empty">
      @if($active)
        <b>No work matches this filter</b>
        <span>
          Nothing on your desk fits the {{ $active }} {{ Str::plural('filter', $active) }} chosen above.
          <a href="{{ route('mybox') }}">Reset the filter</a> to see everything again.
        </span>
      @elseif(($assignmentCount ?? 0) > 0)
        <b>Your box is empty</b>
        <span>
          Nothing is in progress, but
          {{ $assignmentCount }} {{ Str::plural('assignment', $assignmentCount) }}
          {{ $assignmentCount === 1 ? 'is' : 'are' }} waiting on you.
          <a href="{{ route('workplan') }}">See your work plan</a>.
        </span>
      @else
        <b>Your box is empty</b>
        <span>Nothing is waiting on you. Start an inspection and it will appear here while in progress.</span>
      @endif
      @can('inspection.create')
        {{-- The header already carries Inspect with its panel. A second
             include would put two panels in the page with the same ids,
             and only the first would respond. --}}
        <div style="margin-top:24px">
          <button type="button" class="btn btn-success"
                  onclick="document.getElementById('inspect-btn').click()">Inspect</button>
        </div>
      @endcan
    </div>
  </section>
@endif

{{-- ---------- Pick a kind of work ----------

     A Director with twenty-four reports to sign and a dozen letters to
     verify meets a page several screens deep, and the three petrol
     stations they came in to deal with are somewhere in the middle of
     it. Every kind is on one row here with its count, and choosing one
     narrows both queues below where the reader stands.

     It acts on what is already on the page rather than reloading it.
     The filter bar above does the other thing - it goes back to the
     server and narrows the whole desk, history included - and it
     cannot make this distinction anyway: a foundation visit and an
     ongoing one share the type code "construction" and differ only by
     stage, which is exactly the split this offers. See
     Inspection::categoryLabelFor().

     It governs every queue of work waiting on this person - a report
     to sign, a document to verify, a letter still to write - which is
     why it sits above the first of them rather than inside one. The
     counts span all three for the same reason: the question is "how
     much petrol station work is on my desk", not "how much of it is a
     report rather than a letter". The tables still say which is
     which, and each heading recounts itself as the choice changes. --}}
@if($actionBands->count() > 1)
<div class="band-pick" id="band-pick" role="group" aria-label="Narrow to one kind of work">
  <button type="button" class="bp on" data-band="">
    All <i>{{ $actionBands->sum('count') }}</i>
  </button>
  @foreach($actionBands as $band)
    <button type="button" class="bp" data-band="{{ $band['name'] }}">
      {{ $band['name'] }} <i>{{ $band['count'] }}</i>
    </button>
  @endforeach
</div>
@endif

{{-- ══════════ Group 1: nothing moves until you act ══════════

     Everything here is blocked on this person and on nobody else. It
     comes first because it is the only part of the page where somebody
     else is waiting. --}}
@if($toSignCount || ($canReview && $awaiting->count()) || ($appealsToRespond ?? collect())->count())
<div class="box-kicker" data-kicker-for="to-sign awaiting appeals">Act now &mdash; nothing moves until you do</div>
@endif


@if($toSignCount)
<section class="sign-due" id="to-sign" data-queue>
  <div class="sd-head">
    <h3><span data-live-count>{{ $toSignCount }}</span> <span data-live-noun data-one="report" data-many="reports">{{ Str::plural('report', $toSignCount) }}</span> awaiting your signature</h3>
    <div class="sd-desc">
      Each shown with the letter it is sealed with, so the two are read together.
      Longest waiting first, by inspection type.
    </div>
  </div>

  <div class="tbl-wrap">
    <table class="qtbl">
      <thead>
        <tr>
          <th>Premises</th>
          <th>Location</th>
          <th>Zoning</th>
          <th>Category</th>
          <th>Inspected</th>
          <th>Decision</th>
          <th>Letter</th>
          <th>Waiting</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        @foreach($toSign as $group)
          {{-- One band per inspection type. The work is not
               interchangeable - a petrol station and a desk review are
               read against different checklists - and an officer going
               down a queue does it one kind at a time. --}}
          <tr class="grp" data-band="{{ $group['name'] }}">
            <th colspan="9">{{ $group['name'] }}<i>{{ $group['rows']->count() }}</i></th>
          </tr>

          @foreach($group['rows'] as $row)
            {{-- The row itself is App\Services\MyBoxTable's, so the
                 file a reader downloads carries the same cells this
                 table shows. --}}
            @php $r = $tbl::signature($row, auth()->user()); @endphp
            <tr data-band="{{ $group['name'] }}">
              <td class="premises">
                <strong>{{ $r['premises'] }}</strong>
                <span class="mini">{{ $r['upi'] ? $r['upi'] . ' · ' : '' }}{{ $r['who'] }}</span>
              </td>
              <td class="sm">{{ $r['location'] }}</td>
              <td class="sm code">{{ $r['zoning'] }}</td>
              <td class="sm code">{{ $r['category'] }}</td>
              <td class="sm nw">{{ $r['inspected'] }}</td>
              <td class="sm verdict">
                <span class="pill {{ $r['decision']['tone'] }} {{ $r['decision']['decided'] ? '' : 'inferred' }}"
                      title="{{ $r['decision']['full'] }}">{{ $r['decision']['label'] }}</span>
              </td>
              <td class="sm nw {{ $r['letter']['tone'] === 'live' ? 'pair-live' : '' }}"
                  @if($r['letter']['detail']) title="{{ $r['letter']['detail'] }}" @endif>{{ $r['letter']['label'] }}</td>
              <td class="nw"><span class="wait {{ $r['waited']['tone'] }}"
                    title="{{ $r['waited']['title'] }}">{{ $r['waited']['label'] }}</span></td>
              <td class="num">
                <a href="{{ $r['link'] }}" class="btn btn-primary btn-sm">{{ $r['action'] }}</a>
              </td>
            </tr>
          @endforeach
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

@if($canReview && $awaiting->count())
<section class="urgent" id="awaiting" data-queue>
  <div class="sd-head">
    <h3><span data-live-count>{{ $awaiting->count() }}</span> <span data-live-noun data-one="document" data-many="documents">{{ Str::plural('document', $awaiting->count()) }}</span> awaiting your action</h3>
    <div class="sd-desc">
      These cannot move forward until you act on them. Longest waiting first, by inspection type.
    </div>
  </div>

  {{-- The counting chips that stood here are gone. They said how much
       of the pile was petrol stations, which the bands inside the table
       now say in the same glance and without a row of boxes above it -
       and the table beneath them said nothing at all about what had
       been sitting longest, which is the question somebody opening this
       section is actually asking. --}}
  <div class="tbl-wrap">
    <table class="qtbl">
      <thead>
        <tr>
          <th>Document</th>
          <th>Premises</th>
          <th>Stage</th>
          <th>From</th>
          <th>Waiting</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        @foreach($awaitingByType as $group)
          <tr class="grp" data-band="{{ $group['name'] }}">
            <th colspan="6">{{ $group['name'] }}<i>{{ $group['rows']->count() }}</i></th>
          </tr>

          @foreach($group['rows'] as $row)
            @php
              $d = $row['document'];
              $w = $tbl::waited($row['since']);
            @endphp
            <tr data-band="{{ $group['name'] }}">
              <td class="sm">
                <strong>{{ $d->type === 'letter'
                    ? \App\Services\LetterTemplates::typeName((string) $d->letter_type)
                    : ucfirst($d->type) }}</strong>
                @if($d->reference_number)<span class="ref">{{ $d->reference_number }}</span>@endif
              </td>
              <td>
                <strong>{{ $d->title }}</strong>
                @if($d->inspection?->entity?->upi)<span class="mini">{{ $d->inspection->entity->upi }}</span>@endif
              </td>
              <td class="sm"><span class="pill weak">{{ Str::headline(str_replace('pending_', 'With ', $d->status)) }}</span></td>
              <td class="sm">{{ $d->creator?->name ?? '—' }}</td>
              <td class="nw"><span class="wait {{ $w['tone'] }}" title="{{ $w['title'] }}">{{ $w['label'] }}</span></td>
              <td class="num"><a href="{{ route('letter.review', $d) }}" class="btn btn-primary btn-sm">Open</a></td>
            </tr>
          @endforeach
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

@if(($appealsToRespond ?? collect())->count())
<section class="sign-due" id="appeals">
  <div class="sd-head">
    <div>
      <h3>
        {{ $appealsToRespond->count() }} {{ Str::plural('appeal', $appealsToRespond->count()) }}
        awaiting your response
      </h3>
      <div class="sd-desc">
        An owner has disputed a fine already served. Nothing further happens on these
        until a response is drafted.
      </div>
    </div>
  </div>

  <div class="sd-list">
    @foreach($appealsToRespond as $a)
      <a href="{{ route('appeal.show', $a) }}" class="sd-item">
        <div class="sd-main">
          <b>{{ $a->fine->entity->name ?? 'Premises' }}</b>
          <span>
            Filed {{ $a->filed_on->format('j M Y') }} ·
            FRW {{ number_format((float) $a->fine->amount) }}
          </span>
        </div>
        <div class="sd-state">
          <span class="sd-tag director">Your response</span>
        </div>
        <span class="sd-go">Respond &rsaquo;</span>
      </a>
    @endforeach
  </div>
</section>
@endif

{{-- ══════════ Group 2: yours to finish ══════════

     Work that is on this desk and stuck there, but with nobody else
     held up by it yet: a letter still to write, a document sent back,
     an inspection part-filled. --}}
@if($lettersOwedCount || $returned->count() || $documentDrafts->count() || $myDrafts->count())
<div class="box-kicker" data-kicker-for="letters-owed returned document-drafts drafts">Yours to finish</div>
@endif

@if($lettersOwedCount)
<section class="sign-due" id="letters-owed" data-queue>
  <div class="sd-head">
    <h3>
      <span data-live-count>{{ $lettersOwedCount }}</span>
      <span data-live-noun data-one="report" data-many="reports">{{ Str::plural('report', $lettersOwedCount) }}</span>
      waiting on {{ $lettersOwedCount === 1 ? 'its letter' : 'their letters' }}
    </h3>
    <div class="sd-desc">
      Every officer has signed, so nothing is outstanding but the letter &mdash; and the
      report does not reach the Director of Inspection until it goes with it.
      Longest waiting first, by inspection type.
    </div>
  </div>

  <div class="tbl-wrap">
    <table class="qtbl">
      <thead>
        <tr>
          <th>Premises</th>
          <th>Location</th>
          <th>Zoning</th>
          <th>Category</th>
          <th>Inspected</th>
          <th>Decision</th>
          <th>Letter</th>
          <th>Waiting</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        @foreach($lettersOwed as $group)
          <tr class="grp" data-band="{{ $group['name'] }}">
            <th colspan="9">{{ $group['name'] }}<i>{{ $group['rows']->count() }}</i></th>
          </tr>

          @foreach($group['rows'] as $row)
            @php $r = $tbl::letter($row); @endphp
            <tr data-band="{{ $group['name'] }}">
              <td class="premises">
                <strong>{{ $r['premises'] }}</strong>
                <span class="mini">{{ $r['upi'] ? $r['upi'] . ' · ' : '' }}{{ $r['who'] }}</span>
              </td>
              <td class="sm">{{ $r['location'] }}</td>
              <td class="sm code">{{ $r['zoning'] }}</td>
              <td class="sm code">{{ $r['category'] }}</td>
              <td class="sm nw">{{ $r['inspected'] }}</td>
              <td class="sm verdict">
                <span class="pill {{ $r['decision']['tone'] }} {{ $r['decision']['decided'] ? '' : 'inferred' }}"
                      title="{{ $r['decision']['full'] }}">{{ $r['decision']['label'] }}</span>
              </td>
              <td class="sm nw {{ $r['letter']['tone'] === 'live' ? 'pair-live' : '' }}"
                  @if($r['letter']['detail']) title="{{ $r['letter']['detail'] }}" @endif>{{ $r['letter']['label'] }}</td>
              <td class="nw"><span class="wait {{ $r['waited']['tone'] }}"
                    title="{{ $r['waited']['title'] }}">{{ $r['waited']['label'] }}</span></td>
              <td class="num">
                <a href="{{ $r['link'] }}" class="btn btn-primary btn-sm">{{ $r['action'] }}</a>
              </td>
            </tr>
          @endforeach
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

{{--
  ---------- Returned to me ----------

  Only documents a reviewer actually sent back. This listed every draft
  the officer had started as well, under this heading and over this
  button, so ordinary unfinished work was reported as a rejection and the
  reason column showed when it was last touched rather than why it came
  back. Their own drafts have their own panel below.
--}}
@if($returned->count())
<section id="returned">
  <h3>Returned for revision <span class="count">{{ $returned->count() }}</span></h3>
  <div class="desc">Sent back by a reviewer &mdash; read the reason, correct it and resubmit</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Document</th><th>Premises</th><th>Returned by</th><th>Reason given</th><th></th></tr></thead>
      <tbody>
        @foreach($returned as $d)
          @php $sentBack = $d->transitionLog->last(); @endphp
          <tr>
            <td><strong>{{ $d->type === 'letter' ? \App\Services\LetterTemplates::typeName($d->letter_type) : ucfirst($d->type) }}</strong></td>
            <td>{{ $d->title }}
              @if($line = $context($d->inspection))<br><span class="mini">{{ $line }}</span>@endif
            </td>
            <td style="font-size:12.5px">
              {{ $sentBack?->actor?->name ?? '—' }}
              <br><span class="mini">{{ $d->updated_at->diffForHumans() }}</span>
            </td>
            <td style="font-size:12.5px">{{ $sentBack?->comment ?: 'No reason was recorded.' }}</td>
            <td class="num">
              {{-- The letter's own form. This pointed at the general
                   editor, which only redirected here anyway. --}}
              <a href="{{ $d->type === 'letter' ? route('letter.edit', $d) : route('editor.edit', $d) }}"
                 class="btn btn-primary btn-sm">Revise</a>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

{{-- ---------- My own drafts, not yet submitted ---------- --}}
@if($documentDrafts->count())
<section id="document-drafts">
  <h3>Letters and reports in draft <span class="count">{{ $documentDrafts->count() }}</span></h3>
  <div class="desc">Started but not yet submitted for review &mdash; nobody is waiting on these</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Document</th><th>Premises</th><th>Last edited</th><th></th></tr></thead>
      <tbody>
        @foreach($documentDrafts as $d)
          <tr>
            <td><strong>{{ $d->type === 'letter' ? \App\Services\LetterTemplates::typeName($d->letter_type) : ucfirst($d->type) }}</strong></td>
            <td>{{ $d->title }}
              @if($line = $context($d->inspection))<br><span class="mini">{{ $line }}</span>@endif
            </td>
            <td style="font-size:12.5px;color:var(--body-text)">{{ $d->updated_at->diffForHumans() }}</td>
            <td class="num">
              <a href="{{ $d->type === 'letter' ? route('letter.show', $d) : route('editor.edit', $d) }}"
                 class="btn btn-ghost btn-sm">Open</a>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

{{-- ---------- My drafts ---------- --}}
@if($myDrafts->count())
<section id="drafts">
  <h3>Inspections in progress <span class="count">{{ $myDrafts->count() }}</span></h3>
  <div class="desc">Drafts you started but have not yet completed</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Premises</th><th>Type &amp; location</th><th>Date</th><th style="text-align:center">Progress</th><th>Last edited</th><th></th></tr></thead>
      <tbody>
        @foreach($myDrafts as $d)
          @php
            $answered = $d->answers()->whereNotNull('status')->count();
            $totalItems = $d->template?->sections->sum(fn($s) => $s->items->count()) ?? 0;
            $pct = $totalItems ? round(100 * $answered / $totalItems) : 0;
          @endphp
          <tr>
            <td><strong>{{ $d->entity->name }}</strong>
              @if($d->visit_type === 'followup')<br><span class="pill weak">Follow-up</span>@endif
              @if($d->entity->upi)<br><span class="mini">{{ $d->entity->upi }}</span>@endif
            </td>
            <td style="font-size:12.5px">{{ $typeName($d->type_code) }}
              <br><span class="mini">{{ collect([$d->entity->district, $d->entity->sector])->filter()->implode(' · ') }}</span>
            </td>
            <td style="font-size:12.5px;white-space:nowrap">{{ $d->inspection_date->format('j M Y') }}</td>
            <td style="text-align:center;min-width:120px">
              <div class="ins-progress"><div class="ins-progress-fill" style="width:{{ $pct }}%"></div></div>
              <span style="font-size:11.5px;color:var(--body-text)">{{ $answered }} / {{ $totalItems }}</span>
            </td>
            <td style="font-size:12px;color:var(--body-text);white-space:nowrap">{{ $d->updated_at->diffForHumans() }}</td>
            <td class="num"><a href="{{ route('inspection.edit', $d) }}" class="btn btn-primary btn-sm">Continue</a></td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

{{-- ══════════ Group 3: gone from this desk ══════════ --}}
@if($sentOn->count() || $myCompleted->count())
<div class="box-kicker">Already moved on</div>
@endif

{{-- ---------- Sent onward ---------- --}}
@if($sentOn->count())
<section id="sent-on">
  <h3>Sent onward <span class="count">{{ $sentOn->count() }}</span></h3>
  <div class="desc">Submitted and now with someone else in the chain</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Document</th><th>Premises</th><th>Now with</th><th>Submitted</th></tr></thead>
      <tbody>
        @foreach($sentOn as $d)
          <tr>
            <td><strong>{{ ucfirst($d->type) }}</strong></td>
            <td>{{ $d->title }}
              @if($line = $context($d->inspection))<br><span class="mini">{{ $line }}</span>@endif
            </td>
            <td><span class="pill fair">{{ Str::headline(str_replace('pending_', '', $d->status)) }}</span></td>
            <td style="font-size:12.5px;color:var(--body-text)">{{ $d->submitted_at?->diffForHumans() ?? '—' }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

{{-- ---------- Completed ---------- --}}
@if($myCompleted->count())
<section id="completed">
  <h3>Completed by me <span class="count">{{ $myCompleted->count() }}</span></h3>
  <div class="desc">Your most recent {{ $myCompleted->count() }} inspections</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Premises</th><th>Type &amp; location</th><th>Date</th><th style="text-align:right">Compliance</th><th></th></tr></thead>
      <tbody>
        @foreach($myCompleted as $i)
          <tr>
            <td><strong>{{ $i->entity->name }}</strong>
              @if($i->visit_number > 1)<br><span style="color:var(--body-text);font-size:11.5px">Visit {{ $i->visit_number }}</span>@endif
              @if($i->entity->upi)<br><span class="mini">{{ $i->entity->upi }}</span>@endif
            </td>
            <td style="font-size:12.5px">{{ $typeName($i->type_code) }}
              <br><span class="mini">{{ collect([$i->entity->district, $i->entity->sector])->filter()->implode(' · ') }}</span>
            </td>
            <td style="font-size:12.5px;white-space:nowrap">{{ $i->inspection_date->format('j M Y') }}</td>
            <td class="num">
              @if($mark($i))
                <span class="pill {{ \App\Services\InspectionStats::band((float) $i->compliance) }}">{{ round((float) $i->compliance, 1) }}%</span>
              @else
                <span class="nomark" title="A percentage is not a grade on this kind of inspection">&mdash;</span>
              @endif
            </td>
            <td class="num">
              <a href="{{ route('inspection.show', $i) }}" class="btn btn-ghost btn-sm">Report</a>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

<script>
/* Export closes itself.
   ------------------------------------------------------------------
   <details> opens and closes on its own summary, which is the whole of
   what it has to do; this only adds what a reader expects of anything
   that drops down - that clicking elsewhere, or pressing Escape, puts
   it away. Nothing here is load-bearing: with the script gone the
   control still opens, still lists the three formats, and still
   downloads. */
(function () {
  var ex = document.getElementById('fb-export');
  if (!ex) return;

  document.addEventListener('click', function (e) {
    if (ex.open && !ex.contains(e.target)) ex.open = false;
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && ex.open) {
      ex.open = false;
      /* Back to the control that opened it, or the reader is left with
         the focus nowhere. */
      ex.querySelector('summary').focus();
    }
  });
})();

/* The kind-of-work picker.
   ------------------------------------------------------------------
   Narrows every queue on the page to one band and recounts their
   headings, without going back to the server: the rows are already
   here, and a reader deciding which pile to start on should not wait
   for a page load to find out.

   The filter bar above is the other thing and stays the other thing -
   it narrows the whole desk, history included, and comes back from the
   server. This only hides rows that are already on the screen, so
   nothing it does can be mistaken for the record changing.

   A band is named by its label rather than by a type code, because one
   code is two bands: a foundation visit and an ongoing one are both
   "construction" and differ only by stage. See
   Inspection::categoryLabelFor(). */
(function () {
  var pick = document.getElementById('band-pick');
  if (!pick) return;

  var buttons = Array.prototype.slice.call(pick.querySelectorAll('.bp'));
  var queues  = Array.prototype.slice.call(document.querySelectorAll('section[data-queue]'));

  function apply(band) {
    buttons.forEach(function (b) {
      var on = b.dataset.band === band;
      b.classList.toggle('on', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });

    queues.forEach(function (section) {
      var shown = 0;

      section.querySelectorAll('tr[data-band]').forEach(function (tr) {
        var keep = band === '' || tr.dataset.band === band;
        tr.hidden = !keep;

        /* The band's own heading row is not a row of work, so it must
           not be counted as one - otherwise a heading recounts itself
           into its own total. */
        if (keep && !tr.classList.contains('grp')) shown++;
      });

      /* A queue with nothing left in it is put away whole. An empty
         table under a live heading reads as a fault in the page. */
      section.hidden = shown === 0;

      var count = section.querySelector('[data-live-count]');
      if (count) count.textContent = shown;

      var noun = section.querySelector('[data-live-noun]');
      if (noun) noun.textContent = shown === 1 ? noun.dataset.one : noun.dataset.many;
    });

    /* The group rules above the queues would otherwise be left
       labelling nothing. */
    document.querySelectorAll('.box-kicker[data-kicker-for]').forEach(function (rule) {
      var live = rule.dataset.kickerFor.split(' ').some(function (id) {
        var s = document.getElementById(id);
        return s && !s.hidden;
      });
      rule.hidden = !live;
    });
  }

  buttons.forEach(function (b) {
    b.addEventListener('click', function () { apply(b.dataset.band); });
  });
})();
</script>

@endsection

@push('styles')
{{-- The same skin the dashboards wear - typeface, text colours,
     the white panel and the green topbar. See partials/unit-skin.

     This screen is the one every officer opens first, so it is the one
     a mismatched typeface or a white bar shows up on hardest: the
     dashboard it is reached from and the letter it sends you to both
     wear this already. --}}
@include('partials.unit-skin')

<style>
  .fb-group input[type=text],.fb-group input[type=date]{width:100%;padding:8px 11px;
             border:1px solid var(--border);font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}

  /* ── A shallower page ───────────────────────────────────────────
     Everything below tightens the shared filter bar and summary row
     for this screen only. The same classes dress the register, the
     work plan and several dashboards, and those are not this page's
     to change - so the overrides live here, in My Box's own pushed
     stylesheet, rather than in the layout where the originals are.

     The complaint they answer is simple: the header, the filter and
     the summary together filled a laptop screen, so an officer opening
     their own desk had to scroll before seeing a single row of work. */

  /* Available to a screen reader, invisible on the page. The filter's
     captions moved here: a select whose resting option reads "All
     districts" does not need the word District printed above it, but
     somebody listening to the page still does. */
  .sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;
           overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}

  /* One row, one line deep. Scrolls sideways rather than wrapping to a
     second line on a narrow window - a filter that changes height as
     the window changes width moves the whole page under the reader. */
  .fbar-slim{padding:9px 12px;margin-bottom:16px;gap:10px}
  .fbar-slim .fb-fields{flex-wrap:nowrap;align-items:center;gap:7px;overflow-x:auto;
                        padding-bottom:1px}
  .fbar-slim .fb-group{flex:1 1 0;min-width:104px}
  /* What was found, rather than where. Their options are sentences -
     "Improvement notice and fine", "R1 - Low Density Residential" -
     and at a district's width they read as truncation. */
  .fbar-slim .fb-group:has(> #decision),
  .fbar-slim .fb-group:has(> #zoning),
  .fbar-slim .fb-group:has(> #category){min-width:126px}
  .fbar-slim .fb-group select,
  .fbar-slim .fb-group input[type=text],
  .fbar-slim .fb-group input[type=date]{height:31px;padding:5px 8px;font-size:12.5px}

  /* The two that keep a visible caption, set beside the control rather
     than over it so the row stays one line deep. */
  .fbar-slim .fb-inline{flex-direction:row;align-items:center;gap:5px;flex:0 0 auto}
  .fbar-slim .fb-inline label{margin:0;white-space:nowrap;font-size:9px}
  .fbar-slim .fb-inline input[type=date]{width:128px}
  .fbar-slim .fb-end{flex:0 0 auto;min-width:0}
  .fbar-slim .fb-reset{height:31px;padding:0 11px;font-size:11px}

  /* The summary on one row. Tiles share the width rather than reflowing
     onto a second and third line, which is what the grid did as soon as
     a reader held more than four kinds of work - and the row is a map
     of the page, so a map that rewraps is a map that moves.

     The caption is set small and tight enough to hold on one line at
     this width. It is the tallest thing in the row when it wraps, and
     because the tiles are a grid of equal height one wrapped caption
     made every tile taller. */
  .stats{display:flex;flex-wrap:nowrap;gap:7px;overflow-x:auto;margin-bottom:10px}
  .stats .stat{flex:1 1 0;min-width:96px;padding:7px 10px;border-top-width:2px}
  .stats .stat b{font-size:18px;line-height:1.1}
  .stats .stat span{font-size:9px;letter-spacing:.25px;line-height:1.25;margin-top:2px}
  .asg-stat{padding-left:18px !important}
  .asg-stat::before{top:10px;width:7px;height:7px}

  /* ── The space above the first row of work ──────────────────────
     The header, the filter, the summary and the picker are four
     things a reader passes before reaching any work at all, and each
     of them carried a margin sized for a page with one or two. Taken
     together they cost most of a screen.

     None of them is removed - each earns its place - but the air
     between them is set for four stacked controls rather than for a
     single banner. */
  .page-head.ph-tight{margin-bottom:12px}
  .page-head h2{font-size:23px;margin-bottom:0}
  .crumb{margin-bottom:3px}
  .fbar-slim{margin-bottom:10px}
  .band-pick{margin-bottom:10px}

  /* Tighter rules between the groups, now that there are more of them. */
  .box-kicker{margin:14px 0 7px}
  .box-kicker.kicker-lead{margin-top:0;margin-bottom:5px}
  .sign-due{margin-bottom:12px}
  section.urgent{margin-bottom:12px}
  .sd-head{margin-bottom:7px}
  .sd-head h3{font-size:16px}
  .sd-desc{font-size:11.5px;margin-top:1px;line-height:1.45}

  /* ── Row height ─────────────────────────────────────────────────
     The shared cell padding is 12px top and bottom, which with a
     second line under the premises name makes a row near fifty pixels
     tall - so a queue of twenty fills a screen and a half on its own.
     Halved here, for this page only: these tables are read by running
     an eye down a column and comparing, and the vertical air that
     helps a three-row table hurts a thirty-row one.

     Everything the rows are built from comes down with the padding -
     the muted second line, the compliance pill, the row button - or
     the cell gets shorter while its contents do not, and nothing is
     saved. */
  .tbl-wrap td{padding:6px 10px}
  .tbl-wrap th{padding:7px 10px}
  .tbl-wrap .mini{font-size:11px;line-height:1.25;margin-top:0}
  .tbl-wrap .pill{padding:1px 8px;font-size:10.5px}
  .tbl-wrap .ref{display:block;margin-top:1px}
  .tbl-wrap .btn-sm{padding:3px 10px;font-size:11px}
  .tbl-wrap .ins-progress{height:5px;margin-bottom:2px}

  /* ── The two queues, as tables ──────────────────────────────────
     They were cards, one tall block each, which read well at three
     rows and not at sixty. A table puts the same facts in a line an
     eye can run down and compare, which is what a queue is for. */
  .qtbl td{vertical-align:middle}
  .qtbl .sm{font-size:12px}
  .qtbl .nw{white-space:nowrap}
  .qtbl .mini{margin-top:1px}

  /* ── One line a cell ────────────────────────────────────────────
     Every column but the premises carries a single value now. They
     carried a muted sentence underneath as well - which letter it was,
     whose verdict it was - and at thirty rows that is thirty
     repetitions of the same sentence standing between the reader and
     the column they came for. The sentence is on the cell instead, as
     the title a reader asks for by hovering, and spelled out in full
     in the file they download. The premises keeps its second line
     because the UPI and whose signature it is are what identify the
     row.

     The width given to each is what its content actually needs: the
     place and the premises take what is left, and the five short
     columns between them are held narrow so the eye runs straight
     down each one. */
  .qtbl .premises{min-width:190px}
  .qtbl .code{white-space:nowrap;font-family:var(--f-head);font-size:11.5px;
              letter-spacing:.3px;color:var(--body-text)}
  .qtbl .verdict .pill{white-space:nowrap}

  /* A verdict nobody reached is drawn as an outline rather than a
     filled pill. The team's own decision is a finding and is stated
     as one; a band worked out from a score is the platform's
     arithmetic standing in until somebody decides, and the two should
     not look identical on a row an officer is about to sign. */
  .qtbl .pill.inferred{background:transparent;box-shadow:inset 0 0 0 1px currentColor;opacity:.75}

  /* The date, the verdict, the letter and the wait are all short and
     all read by running an eye down them, so none of them wraps and
     none of them takes more width than it needs. What is left goes to
     the premises and the place, which are the two columns that
     actually vary in length. */
  .qtbl .code, .qtbl .verdict, .qtbl td.nw{width:1%}

  /* The band naming an inspection type, inside the table rather than
     above it, so one scroll carries the reader through every type in
     the queue without the heading leaving the screen. */
  .qtbl tr.grp th{background:var(--canvas);font-family:var(--f-head);font-size:10px;
                  font-weight:700;letter-spacing:1.1px;text-transform:uppercase;
                  color:var(--tertiary);padding:4px 10px;text-align:left;
                  border-top:1px solid var(--border)}
  .qtbl tr.grp:first-child th{border-top:0}
  .qtbl tr.grp th i{display:inline-flex;align-items:center;justify-content:center;
                    min-width:17px;height:15px;padding:0 5px;margin-left:7px;
                    background:var(--white);border:1px solid var(--border);
                    border-radius:8px;font-style:normal;font-size:10px;color:var(--ink)}

  /* How long this row has been somebody's to act on. The figure is the
     reason the queue is in the order it is in, so it is set apart from
     the quiet columns around it - and coloured, because a fortnight and
     an afternoon are not the same fact and the reader should not have
     to do that arithmetic. */
  /* Export: one control beside Reset, wearing Reset's own shape so the
     bar ends in two matching things rather than in a word and three
     links. It sits in the filter bar because that is what the file
     obeys - the desk as the reader narrowed it. */
  .fb-dl{position:relative;flex:0 0 auto;padding-left:12px;
         border-left:1px solid var(--border)}
  /* The disclosure triangle a browser draws for itself, removed in the
     two spellings that exist. */
  .fb-dl > summary{list-style:none;cursor:pointer}
  .fb-dl > summary::-webkit-details-marker{display:none}
  .fb-dl[open] > summary{border-color:var(--primary);color:var(--primary)}
  .fb-dl > summary svg{transition:transform .15s}
  .fb-dl[open] > summary svg{transform:rotate(180deg)}

  /* The formats, under the button rather than beside it. Right-aligned
     because the control sits at the end of the bar, and a panel that
     opened leftward would hang off the page. */
  .fb-dl-menu{position:absolute;top:calc(100% + 5px);right:0;z-index:40;
              min-width:210px;background:var(--white);border:1px solid var(--border);
              box-shadow:var(--shadow);padding:5px 0}
  .fb-dl-menu a{display:block;padding:8px 14px;text-decoration:none;color:inherit}
  .fb-dl-menu a:hover{background:var(--canvas)}
  .fb-dl-menu a:focus-visible{outline:2px solid var(--primary);outline-offset:-2px}
  .fb-dl-menu b{display:block;font-family:var(--f-head);font-size:12.5px;
                font-weight:700;color:var(--ink)}
  /* What each format is for. A reader who knows which they want reads
     the name alone; one who does not should not have to try all three. */
  .fb-dl-menu span{display:block;font-size:10.5px;color:var(--tertiary);margin-top:1px}

  .wait{display:inline-block;padding:1px 7px;font-family:var(--f-head);font-size:11px;
        font-weight:700;border:1px solid transparent;white-space:nowrap}
  .wait.fresh{color:var(--body-text);border-color:var(--border)}
  .wait.slow{color:#8a5a00;background:#fff4e0;border-color:#f0d9ac}
  .wait.late{color:#8c1d18;background:#fdecea;border-color:#f3c5c0}
  .wait.none{color:var(--tertiary)}
  .pair-live{color:var(--primary)}

  section{scroll-margin-top:calc(var(--topbar-h) + 16px)}
  section.urgent{border-left:4px solid var(--danger)}
  .ref{font-family:var(--f-head);font-size:11px;color:var(--tertiary);letter-spacing:.5px}

  /* The counting chips over the review queue are gone: the table is
     banded by inspection type now, which says the same thing in the
     same glance and costs no row of its own. Their styles went with
     them. */

  /* The kind-of-work picker: one row of pills above the queues, each
     a band and its count across every queue on the page. Sits where a
     reader lands rather than inside a section, because it governs them
     all - see the script at the foot of this page. */
  .band-pick{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 14px}
  .bp{display:inline-flex;align-items:center;gap:7px;padding:5px 11px;cursor:pointer;
      background:var(--white);border:1px solid var(--border);color:var(--body-text);
      font-family:var(--f-head);font-size:11px;font-weight:600;letter-spacing:.3px;
      transition:all .12s}
  .bp:hover{border-color:var(--primary);color:var(--ink)}
  .bp i{display:inline-flex;align-items:center;justify-content:center;min-width:18px;
        height:16px;padding:0 5px;background:var(--canvas);border-radius:8px;
        font-style:normal;font-size:10.5px;font-weight:700;color:var(--ink)}
  .bp.on{background:var(--primary);border-color:var(--primary);color:#fff}
  .bp.on i{background:rgba(255,255,255,.22);color:#fff}

  /* A row the picker has put away. Spelled out because a table row's
     own display value is not none, so [hidden] alone loses to it in
     some browsers. */
  tr[hidden]{display:none !important}

  /* A mark the platform declines to print. A desk review and a
     construction visit of either stage record a percentage that is not
     a grade - see Inspection::scoreIsMeaningfulFor() - and a dash that
     explains itself on hover is honest where a figure would not be. */
  .nomark{color:var(--tertiary);cursor:help}

  /* The muted second line under a name - a UPI, an inspection type, a
     location, who sent something back and when - the same small, quiet
     style wherever a row needs one more fact without competing with the
     name above it. */
  .mini{display:block;font-size:11.5px;color:var(--tertiary);margin-top:2px;line-height:1.4}

  /* A checklist's own completion bar, renamed so it no longer shared the
     name "mini" with the muted text line above it - the two meant two
     different things under the one name, and a progress bar seven
     pixels tall is what the muted text was silently rendered as. */
  .ins-progress{height:7px;background:var(--canvas);overflow:hidden;margin-bottom:4px}
  .ins-progress-fill{height:100%;background:var(--warning)}

  /* A section's row count, read at the heading rather than counted down
     a table - the detail a summary tile promises, confirmed the moment
     the detail itself is in view. */
  .count{display:inline-flex;align-items:center;justify-content:center;min-width:22px;
         height:20px;padding:0 6px;margin-left:6px;background:var(--canvas);
         color:var(--tertiary);border-radius:10px;font-family:var(--f-head);
         font-size:11.5px;font-weight:700;vertical-align:middle}

  /* A labelled rule between groups of sections - what is pressing, what
     is this officer's own unfinished work, and what is already behind
     them - so the page reads as three questions answered in order
     rather than seven tables of equal weight. */
  .box-kicker{display:flex;align-items:center;gap:10px;margin:32px 0 14px;
              font-family:var(--f-head);font-size:10.5px;font-weight:700;
              letter-spacing:1.3px;text-transform:uppercase;color:var(--tertiary)}
  .box-kicker::after{content:'';flex:1;height:1px;background:var(--border)}
  .box-kicker.kicker-lead{margin-top:0}

  /* Work given to you by someone else — the one figure here you did not
     choose to start, so it carries a mark of its own rather than sitting
     as another quiet number in the row. */
  .asg-stat{text-decoration:none;position:relative;padding-left:15px}
  .asg-stat b{color:var(--danger)}
  .asg-stat::before{content:'';position:absolute;left:0;top:7px;width:8px;height:8px;
                    border-radius:50%;background:var(--danger)}
  .asg-stat:hover span{text-decoration:underline}

  .sign-due{border-left:4px solid var(--warning);margin-bottom:22px}
  .sd-head{margin-bottom:14px}
  .sd-head h3{color:var(--ink)}
  .sd-desc{font-size:13px;color:var(--body-text);margin-top:3px;max-width:620px;line-height:1.6}
  .sd-list{display:flex;flex-direction:column;gap:1px;background:var(--border)}
  .sd-item{display:flex;align-items:center;gap:16px;padding:13px 15px;background:var(--white);
           text-decoration:none;transition:background .18s}
  .sd-item:hover{background:var(--canvas)}
  .sd-main{flex:1;min-width:0}
  .sd-main b{display:block;font-family:var(--f-head);font-size:14px;color:var(--ink)}
  .sd-main span{display:block;font-size:12px;color:var(--body-text);margin-top:2px}
  .sd-state{text-align:right;flex-shrink:0}
  .sd-tag{display:inline-block;padding:2px 9px;font-family:var(--f-head);font-size:9.5px;
          font-weight:600;letter-spacing:.5px;text-transform:uppercase;color:#fff}
  .sd-tag.officer{background:var(--primary)}
  .sd-tag.director{background:var(--tertiary)}
  .sd-note{display:block;font-size:11px;color:var(--tertiary);margin-top:3px}

  /* The letter named on the report's own row. Set apart from the
     location line above it by a rule rather than by spacing alone, so
     the pair reads as one row carrying two documents rather than as
     three lines of detail about one. */
  .sd-pair{display:block;font-size:11.5px;color:var(--body-text);margin-top:6px;
           padding-top:5px;border-top:1px dotted var(--border)}
  .sd-pair b{font-family:var(--f-head);font-size:10.5px;letter-spacing:.3px;
             text-transform:uppercase;color:var(--tertiary)}
  .sd-pair b.pair-live{color:var(--primary)}
  .sd-go{font-family:var(--f-head);font-size:11px;font-weight:600;letter-spacing:.7px;
         text-transform:uppercase;color:var(--primary);flex-shrink:0}

  @media(max-width:640px){
    .sd-item{flex-wrap:wrap;gap:8px}
    .sd-state{text-align:left;width:100%}
    .sd-go{width:100%}
  }
</style>
@endpush