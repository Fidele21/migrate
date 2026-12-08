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
         + $toSign->count()
         + ($lettersOwed ?? collect())->count()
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

<div class="page-head">
  <div>
    <div class="crumb">{{ $role }}</div>
    <h2>My Box</h2>
    <p>Everything on your desk &mdash; inspections in progress, reports and letters awaiting
       your action, and work you have sent onward.</p>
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
     page rather than one page having six different ones. --}}
<form method="get" class="fbar" id="fpanel"
      data-sector="{{ $filters['sector'] }}" data-cell="{{ $filters['cell'] }}">
  <div class="fb-fields">
    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district">
        <option value="">All districts</option>
        @foreach(array_keys(config('kigali')) as $d)
          <option value="{{ $d }}" @selected($filters['district'] === $d)>{{ $d }}</option>
        @endforeach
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
      <a href="{{ route('mybox') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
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
  @if($toSign->count())
    <a href="#to-sign" class="stat r"><b>{{ $toSign->count() }}</b><span>Awaiting my signature</span></a>
  @endif
  @if($canReview)
    <a href="#awaiting" class="stat r"><b>{{ $awaiting->count() }}</b><span>Awaiting my action</span></a>
  @endif

  {{-- Yours to finish --}}
  @if(($lettersOwed ?? collect())->count())
    <a href="#letters-owed" class="stat y"><b>{{ $lettersOwed->count() }}</b><span>Letters to write</span></a>
  @endif
  <a href="#returned" class="stat r"><b>{{ $returned->count() }}</b><span>Returned to me</span></a>
  <a href="#document-drafts" class="stat y"><b>{{ $documentDrafts->count() }}</b><span>Letters &amp; reports in draft</span></a>
  <a href="#drafts" class="stat y"><b>{{ $myDrafts->count() }}</b><span>Inspections in progress</span></a>

  {{-- Already moved on --}}
  <a href="#sent-on" class="stat"><b>{{ $sentOn->count() }}</b><span>Sent onward</span></a>
  <a href="#completed" class="stat g"><b>{{ $myCompleted->count() }}</b><span>Completed by me</span></a>
</div>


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

{{-- ══════════ Group 1: nothing moves until you act ══════════

     Everything here is blocked on this person and on nobody else. It
     comes first because it is the only part of the page where somebody
     else is waiting. --}}
@if($toSign->count() || ($canReview && $awaiting->count()) || ($appealsToRespond ?? collect())->count())
<div class="box-kicker">Act now &mdash; nothing moves until you do</div>
@endif

@if($toSign->count())
<section class="sign-due" id="to-sign">
  <div class="sd-head">
    <div>
      <h3>
        {{ $toSign->count() }} {{ Str::plural('report', $toSign->count()) }}
        awaiting your signature
      </h3>
      <div class="sd-desc">
        Nothing further can happen on these cases until they are signed &mdash;
        no letter can be transmitted without a sealed report. Each is shown with
        the letter it is sealed with, so the two are read together: that is the
        rule the seal rests on, and the row opens both side by side. A report
        still waiting on its letter is not listed here, because it cannot be
        sealed yet &mdash; it stays with the officers who conducted the visit
        until they have written it.
      </div>
    </div>
  </div>

  <div class="sd-list">
    @foreach($toSign as $row)
      @php
        /* The pair, built in MyBoxController: the report, the letter it
           is sealed with, and whether that letter is also this person's
           to verify now. Where it is, the row opens letter.review, which
           puts the two side by side; where it is not, the report's own
           page is the right place to land. */
        $d        = $row['report'];
        $letter   = $row['letter'];
        $together = $row['letterIsMine'];

        $i        = $d->inspection;
        $progress = $d->signatureProgress();
        $mine     = $i?->conductedBy(auth()->user());
      @endphp

      <a href="{{ $together ? route('letter.review', $letter) : route('inspection.show', $i->id) }}"
         class="sd-item">
        <div class="sd-main">
          <b>{{ $i->entity->name ?? $d->title }}</b>
          <span>
            {{ $i->locationLabel() }} ·
            inspected {{ $i->inspection_date?->format('j M Y') }} ·
            {{ round((float) $i->compliance, 1) }}%
          </span>

          {{-- The letter the report travels with, named on the same row.
               It used to sit in a different section of this page with
               nothing saying the two belonged together, so a Director
               checking one against the other had to find the second by
               hand. Three things can be true of it and each is said
               plainly: it is here with the report, it is further up the
               chain, or the inspection owes none at all. --}}
          <span class="sd-pair">
            @if($together)
              <b class="pair-live">Letter attached</b> &mdash;
              {{ \App\Services\LetterTemplates::typeName((string) $letter->letter_type) }}
              @if($letter->reference_number) &middot; {{ $letter->reference_number }} @endif
              &middot; verify it with this report
            @elseif($letter)
              <b>Letter</b> &middot;
              {{ \App\Services\LetterTemplates::typeName((string) $letter->letter_type) }}
              &middot; {{ Str::headline($letter->status) }}
            @elseif($i?->letterWaived())
              <b>No letter</b> &middot; the inspection team decided this premises
              does not have to be written to
            @else
              <b>No letter</b> &middot; none is owed on this inspection
            @endif
          </span>
        </div>

        <div class="sd-state">
          @if($mine)
            <span class="sd-tag officer">Your signature</span>
          @else
            <span class="sd-tag director">As Director</span>
          @endif

          @if($progress['awaiting'] > 0 && ! $mine)
            <span class="sd-note">{{ $progress['awaiting'] }} officer(s) still to sign</span>
          @else
            {{-- There is no "waiting on its letter" case to say here any
                 more. A report whose seal is refused for want of its
                 letter is no longer offered to whoever would seal it -
                 Document::awaitingSignatureFrom() - and is listed under
                 "waiting on their letters" for the team instead. --}}
            <span class="sd-note">
              Open since {{ $d->signatures_opened_at?->diffForHumans() }}
            </span>
          @endif
        </div>

        <span class="sd-go">{{ $together ? 'Review both' : 'Sign' }} &rsaquo;</span>
      </a>
    @endforeach
  </div>
</section>
@endif

@if($canReview && $awaiting->count())
<section class="urgent" id="awaiting">
  <h3>Awaiting your action <span class="count">{{ $awaiting->count() }}</span></h3>
  <div class="desc">These cannot move forward until you act on them</div>

  {{-- By the kind of inspection behind each one, so an officer whose
       work is really only one or two types can see at a glance how
       much of the pile is actually theirs - each a link to the same
       list narrowed to that type, see MyBoxController::$awaitingByType. --}}
  @if($awaitingByType->count() > 1)
  <div class="type-breakdown">
    @foreach($awaitingByType as $t)
      @if($t['code'] !== '')
        <a href="{{ route('mybox', array_filter(array_merge($filters, ['type' => $t['code']]))) }}#awaiting"
           class="type-chip {{ $filters['type'] === $t['code'] ? 'on' : '' }}">
          <b>{{ $t['count'] }}</b><span>{{ $t['name'] }}</span>
        </a>
      @else
        <span class="type-chip off"><b>{{ $t['count'] }}</b><span>{{ $t['name'] }}</span></span>
      @endif
    @endforeach
  </div>
  @endif

  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Document</th><th>Premises</th><th>Stage</th><th>From</th><th>Waiting</th><th></th></tr></thead>
      <tbody>
        @foreach($awaiting as $d)
          <tr>
            <td><strong>{{ ucfirst($d->type) }}</strong>@if($d->reference_number)<br><span class="ref">{{ $d->reference_number }}</span>@endif</td>
            <td>{{ $d->title }}
              @if($line = $context($d->inspection))<br><span class="mini">{{ $line }}</span>@endif
            </td>
            <td><span class="pill weak">{{ Str::headline(str_replace('pending_', 'With ', $d->status)) }}</span></td>
            <td style="font-size:12.5px">{{ $d->creator?->name ?? '—' }}</td>
            <td style="font-size:12.5px;color:var(--body-text)">{{ $d->submitted_at?->diffForHumans() ?? '—' }}</td>
            <td class="num"><a href="{{ route('letter.review', $d) }}" class="btn btn-primary btn-sm">Open</a></td>
          </tr>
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
@if(($lettersOwed ?? collect())->count() || $returned->count() || $documentDrafts->count() || $myDrafts->count())
<div class="box-kicker">Yours to finish</div>
@endif

@if(($lettersOwed ?? collect())->count())
<section class="sign-due" id="letters-owed">
  <div class="sd-head">
    <div>
      <h3>
        {{ $lettersOwed->count() }} {{ Str::plural('report', $lettersOwed->count()) }}
        waiting on {{ $lettersOwed->count() === 1 ? 'its letter' : 'their letters' }}
      </h3>
      <div class="sd-desc">
        Every officer has signed {{ $lettersOwed->count() === 1 ? 'this report' : 'these reports' }},
        so nothing is outstanding from the inspection but the letter. It does not reach the
        Director of Inspection until the letter goes with it — the report is sealed with the
        letter in front of them, not before it exists.
      </div>
    </div>
  </div>

  <div class="sd-list">
    @foreach($lettersOwed as $i)
      @php
        /* At most one letter stands against an inspection at a time -
           Inspection::activeLetter(). Where one is already written the
           row leads to it, because what is left to do is finish and
           submit it rather than start another. */
        $pending = $i->accompanyingLetter();
      @endphp

      <a href="{{ $pending ? route('letter.show', $pending) : route('inspection.show', $i->id) }}"
         class="sd-item">
        <div class="sd-main">
          <b>{{ $i->entity->name ?? 'Premises' }}</b>
          <span>
            {{ $i->locationLabel() }} ·
            inspected {{ $i->inspection_date?->format('j M Y') }} ·
            {{ round((float) $i->compliance, 1) }}%
          </span>
        </div>

        <div class="sd-state">
          <span class="sd-tag officer">Your letter</span>
          <span class="sd-note">
            @if($pending)
              {{ $pending->status === \App\Models\Document::RETURNED
                  ? 'Returned for revision' : 'Drafted, not yet submitted' }}
            @else
              Not yet drafted
            @endif
          </span>
        </div>

        <span class="sd-go">{{ $pending ? 'Open' : 'Draft' }} the letter &rsaquo;</span>
      </a>
    @endforeach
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
              <span class="pill {{ \App\Services\InspectionStats::band((float) $i->compliance) }}">{{ round((float) $i->compliance, 1) }}%</span>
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

  section{scroll-margin-top:calc(var(--topbar-h) + 16px)}
  section.urgent{border-left:4px solid var(--danger)}
  .ref{font-family:var(--f-head);font-size:11px;color:var(--tertiary);letter-spacing:.5px}

  /* Awaiting action, split by inspection type - a box per type, each
     the count and a click straight to that slice of the table below. */
  .type-breakdown{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0 18px}
  .type-chip{display:flex;align-items:center;gap:8px;padding:7px 13px;
             background:var(--canvas);border:1px solid var(--border);
             text-decoration:none;transition:all .15s}
  .type-chip b{font-family:var(--f-head);font-size:15px;font-weight:800;color:var(--ink)}
  .type-chip span{font-size:11.5px;color:var(--body-text)}
  a.type-chip:hover{border-color:var(--primary);background:var(--white)}
  a.type-chip.on{background:var(--primary);border-color:var(--primary)}
  a.type-chip.on b,a.type-chip.on span{color:#fff}
  .type-chip.off{opacity:.65;cursor:default}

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