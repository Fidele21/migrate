@extends('layouts.app')
@section('title', 'Parcel ' . $upi)

@section('content')

{{--
  One parcel, whole.

  This is the screen the portal exists for. An officer at the counter has
  a parcel number in front of them, and the order the page is read in is
  the order the question is actually asked: is there anything wrong with
  this plot, what did the Unit find, what did we do about it, what did we
  permit, and what stands there.

  So it opens on what is outstanding. The permits came first once, which
  read as a filing cabinet rather than an answer: the first thing anybody
  needs to know about a parcel is whether it is carrying a fine, a
  removal order or a fault, and that is now the first thing on the page.

  A UPI is a parcel and not a building. One parcel can carry several
  buildings in separate occupancy, each inspected and fined on its own,
  so the page is headed by the parcel and lists the premises standing on
  it rather than pretending the plot is one address.
--}}

@php
  /* What this office did, grouped against the review it answers, so
     each review carries its own answer rather than sending the reader
     to a separate list to work out which row belongs to which. */
  $answers = $actions->groupBy('inspection_id');

  /* Anything recorded against the parcel rather than against a review
     the parcel still holds - a review since withdrawn, say. Rare, and
     not a thing to drop silently. */
  $loose = $actions->whereNotIn('inspection_id', $reviews->pluck('id'))->values();

  $owedMoney = $owed > 0;
  $anything  = $owedMoney || $removals || $faults->count() || $owedReports->count();
@endphp

<div class="page-head ph-tight">
  <div>
    <div class="crumb">One Stop Center &middot; Parcel</div>
    <h2 class="upi-head">{{ $upi }}</h2>
    <p>
      @if($premises->count() === 1)
        {{ $premises->first()->fullName() }}
        @if($premises->first()->owner) &mdash; {{ $premises->first()->owner }} @endif
      @elseif($premises->count() > 1)
        {{ $premises->count() }} premises stand on this parcel.
      @else
        No premises is recorded on this parcel yet.
      @endif
    </p>
  </div>
  <div class="head-actions">
    @if($mayLoad)
      <a href="{{ route('osc.permit.create', ['upi' => $upi]) }}" class="btn btn-primary">Load a permit here</a>
    @endif
    <a href="{{ route('osc.issues') }}" class="btn btn-ghost">Issue register</a>
  </div>
</div>

{{-- The search box and the four screens, the same as every other page
     in the portal: a reader who has just answered one parcel usually
     has another to look up. --}}
@include('osc.partials.find')

<div class="osc-stats">
  <div class="stat {{ $owedMoney ? 'r' : 'g' }}">
    <b class="money">{{ $owed > 0 ? number_format($owed) : '0' }}</b><span>FRW outstanding</span>
  </div>
  <div class="stat {{ $removals ? 'r' : '' }}">
    <b>{{ number_format($removals) }}</b><span>Removals ordered</span>
  </div>
  <div class="stat {{ $faults->count() ? 'r' : '' }}">
    <b>{{ number_format($faults->count()) }}</b><span>Faults recorded</span>
  </div>
  <div class="stat {{ $owedReports->count() ? 'a' : 'g' }}">
    <b>{{ number_format($owedReports->count()) }}</b><span>Awaiting our report</span>
  </div>
  <div class="stat"><b>{{ number_format($reviews->count()) }}</b><span>Desk reviews</span></div>
  <div class="stat"><b>{{ number_format($permits->count()) }}</b><span>Permits given</span></div>
</div>

{{-- ---------------------------------------------------------------
     1. What is outstanding. First, because it is the question.
     --------------------------------------------------------------- --}}

@if($owedReports->count())
  <div class="callout">
    <b>This office owes an answer</b>
    <p>{{ $owedReports->count() }}
      {{ Str::plural('desk review', $owedReports->count()) }} on this parcel
      {{ $owedReports->count() === 1 ? 'was' : 'were' }} found incompliant with nothing
      on record that closes the matter.</p>
    @if($mayReport)
      <small>
        @foreach($owedReports as $r)
          <a href="{{ route('osc.report', $r) }}">Report on the review of
            {{ $r->inspection_date?->format('j M Y') }}</a>@if(! $loop->last) &middot; @endif
        @endforeach
      </small>
    @endif
  </div>
@endif

<section class="dense lead-section">
  <div class="sec-head">
    <h3>What is outstanding on this parcel</h3>
    <span class="sec-note">A confirmed fine not yet settled, or a fault on the record.</span>
  </div>

  @unless($anything)
    <div class="clear-note">
      <b>Nothing outstanding</b>
      No fine is owed on this parcel, nothing has been ordered removed, no fault
      stands on the record, and this office owes no report.
    </div>
  @endunless

  @if($fines->count())
    <h4>Fines</h4>
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>Letter</th><th>Fine reference</th><th>Status</th><th>Reason</th>
            <th class="num">Amount</th><th class="num">Outstanding</th>
          </tr>
        </thead>
        <tbody>
          @foreach($fines as $fine)
            @php
              /* The enforcement letter this fine was served on. Loaded
                 with the fines - see OscRegister::upiFile() - so this
                 costs no query per row. */
              $letter = $fine->letter();
              $settled = in_array($fine->status, [\App\Models\Fine::PAID, \App\Models\Fine::WAIVED], true);
            @endphp
            <tr>
              <td>
                @if($letter?->reference_number)
                  @if($letter->hasScan())
                    {{-- The signed, stamped copy that was actually
                         served. Opened through the portal's own route,
                         which the Unit's document policy would refuse
                         this office - see OscController::letterScan(). --}}
                    <a class="ref" href="{{ route('osc.letter.scan', $letter) }}" target="_blank"
                       title="Open the signed copy">{{ $letter->reference_number }}</a>
                  @else
                    <span class="ref ref-flat">{{ $letter->reference_number }}</span>
                    <small class="osc-sub">No signed copy on file</small>
                  @endif
                @elseif($letter)
                  <span class="osc-sub">Letter not yet referenced</span>
                @else
                  <span class="osc-sub">No letter on record</span>
                @endif
              </td>
              <td><strong>{{ $fine->reference ?: '—' }}</strong></td>
              <td>
                <span class="pill {{ $settled ? 'good' : 'weak' }}">{{ Str::headline($fine->status) }}</span>
                @if($fine->removal_ordered)
                  <span class="pill poor">Removal ordered</span>
                @endif
              </td>
              <td>{{ $fine->reason ?: '—' }}</td>
              <td class="num">{{ number_format((float) $fine->amount) }}</td>
              <td class="num {{ $fine->outstanding() > 0 ? 'num-owed' : '' }}">
                {{ $fine->outstanding() > 0 ? number_format($fine->outstanding()) : '—' }}
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif

  @if($faults->count())
    <h4>Faults recorded</h4>
    <div class="tbl-wrap">
      <table>
        <thead><tr><th>Fault</th><th>Where</th><th>Action required</th><th class="num">Schedule</th></tr></thead>
        <tbody>
          @foreach($faults as $fault)
            <tr>
              <td>
                <strong>{{ $fault->fault?->title ?? '—' }}</strong>
                @if($fault->note)<small class="osc-sub">{{ $fault->note }}</small>@endif
              </td>
              <td>{{ $fault->scope ?: '—' }}</td>
              <td>{{ $fault->action ?: '—' }}</td>
              <td class="num">{{ $fault->amountLabel() }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
</section>

{{-- ---------------------------------------------------------------
     2. What the Unit found, and what this office did about it.

     One card per review, carrying the finding and the answer together.
     They were two separate lists once, which left a reader matching
     dates between them to work out which answer belonged to which
     review.
     --------------------------------------------------------------- --}}
<section class="dense">
  <div class="sec-head">
    <h3>Desk reviews</h3>
    <span class="sec-note">The Inspection Unit's judgement on the file. Never editable from this portal.</span>
  </div>

  @if($reviews->count())
    @foreach($reviews as $review)
      @php
        $incompliant = $review->status === \App\Models\Inspection::COMPLETED
            && $review->hasDecision(\App\Models\Inspection::DECISION_INCOMPLIANT);
        $mine = $answers[$review->id] ?? collect();
        $closed = $mine->firstWhere('resolved', true);
      @endphp

      <article class="rev-card {{ $incompliant ? ($closed ? 'rc-answered' : 'rc-owed') : 'rc-clear' }}">
        <header class="rc-head">
          <div>
            <b>{{ config('construction.desk_review_kinds.' . $review->stage, 'Desk review') }}</b>
            <small>
              {{ $review->entity?->fullName() }}
              &middot; reviewed {{ ($review->reviewed_on ?? $review->inspection_date)?->format('j M Y') }}
              {{-- Not by whom. The finding is the Unit's, carried on a
                   report the Unit has signed off, and which officer
                   held the pen is the Unit's business - the Center has
                   never had to answer it at the counter. --}}
              @if($review->case_reference) &middot; {{ $review->case_reference }} @endif
            </small>
          </div>
          <div class="rc-marks">
            @if($review->status === \App\Models\Inspection::COMPLETED && $review->decisions())
              <span class="pill {{ $incompliant ? 'poor' : 'good' }}">
                {{ collect($review->decisions())->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])->join(', ') }}
              </span>
            @else
              <span class="pill draft">In draft</span>
            @endif
            @if($incompliant)
              <span class="pill {{ $closed ? 'answered' : 'owed' }}">{{ $closed ? 'Answered' : 'To answer' }}</span>
            @endif
          </div>
        </header>

        <dl class="rc-facts">
          <div><dt>Permit read</dt><dd>{{ $review->permit_number ?: '—' }}</dd></div>
          <div><dt>Application number</dt><dd>{{ $review->application_number ?: '—' }}</dd></div>
          <div><dt>Premises</dt><dd>{{ $review->entity?->fullName() ?: '—' }}</dd></div>
        </dl>

        @if($review->observations)
          <div class="rc-text">
            <b>Observation</b>
            <p>{{ $review->observations }}</p>
          </div>
        @endif

        @if($review->recommendations)
          <div class="rc-text">
            <b>Recommendation</b>
            <p>{{ $review->recommendations }}</p>
          </div>
        @endif

        {{-- This office's own answer, against the review it answers. --}}
        @if($mine->count())
          <div class="rc-answer">
            <b>What this office did</b>
            <ol class="trail">
              @foreach($mine as $action)
                <li class="{{ $action->resolved ? 'closed' : '' }}">
                  <div class="tr-head">
                    <b>{{ $action->label() }}</b>
                    @if($action->resolved)
                      <span class="pill answered">Closes the matter</span>
                    @else
                      <span class="pill draft">Progress</span>
                    @endif
                    <time>{{ $action->acted_on?->format('j M Y') }}</time>
                  </div>
                  <p>{{ $action->detail }}</p>
                  <small>{{ $action->actor?->name ?? '—' }} &middot; {{ $action->actor_role }}</small>
                </li>
              @endforeach
            </ol>
          </div>
        @elseif($incompliant)
          <div class="rc-answer rc-none">
            <b>Nothing recorded by this office</b>
            <p>This review found the submission wanting and no answer from the Center
               stands against it.</p>
          </div>
        @endif

        @if($mayReport && $incompliant)
          <div class="rc-act">
            <a href="{{ route('osc.report', $review) }}"
               class="btn {{ $closed ? 'btn-ghost' : 'btn-primary' }} btn-sm">
              {{ $closed ? 'Add to the record' : 'Report what was done' }}
            </a>
          </div>
        @endif
      </article>
    @endforeach
  @else
    <div class="empty tight">
      <b>No desk review on this parcel</b>
      Nothing submitted for this plot has been read by the Inspection Unit yet.
    </div>
  @endif

  @if($loose->count())
    <h4>Recorded against the parcel</h4>
    <div class="desc">Actions whose review is no longer on the record.</div>
    <ol class="trail">
      @foreach($loose as $action)
        <li class="{{ $action->resolved ? 'closed' : '' }}">
          <div class="tr-head">
            <b>{{ $action->label() }}</b>
            <time>{{ $action->acted_on?->format('j M Y') }}</time>
          </div>
          <p>{{ $action->detail }}</p>
          <small>{{ $action->actor?->name ?? '—' }} &middot; {{ $action->actor_role }}</small>
        </li>
      @endforeach
    </ol>
  @endif
</section>

{{-- ---------------------------------------------------------------
     3. What the Center permitted.
     --------------------------------------------------------------- --}}
<section class="dense">
  <div class="sec-head">
    <h3>Permits given for this parcel</h3>
    @if($mayLoad)
      <a href="{{ route('osc.permit.create', ['upi' => $upi]) }}" class="btn btn-ghost btn-sm">Load one</a>
    @endif
  </div>

  @if($permits->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr><th>Permit</th><th>Kind</th><th>Applicant</th><th>What was permitted</th>
              <th>Issued</th><th>Expires</th><th>Standing</th><th>Copy</th><th>Loaded</th></tr>
        </thead>
        <tbody>
          @foreach($permits as $permit)
            <tr>
              <td>
                <strong>{{ $permit->permit_number }}</strong>
                @if($permit->application_number)
                  <small class="osc-sub">App. {{ $permit->application_number }}</small>
                @endif
              </td>
              <td>{{ $permit->kindLabel() }}</td>
              <td>
                {{ $permit->applicant ?: '—' }}
                @if($permit->telephone)<small class="osc-sub">{{ $permit->telephone }}</small>@endif
              </td>
              <td>
                {{ $permit->project ?: '—' }}
                @if($permit->use_type)<small class="osc-sub">{{ $permit->use_type }}</small>@endif
              </td>
              <td class="nowrap">{{ $permit->issued_on?->format('j M Y') }}</td>
              <td class="nowrap">{{ $permit->expires_on?->format('j M Y') ?: '—' }}</td>
              {{-- The short word in the pill, as on the permit
                   register. STANDINGS carries the longer phrase for the
                   filter's own dropdown, where there is room for it and
                   a reader is choosing rather than scanning. --}}
              <td><span class="pill {{ $permit->standing() }}">{{ ucfirst($permit->standing()) }}</span></td>
              <td>
                @if($permit->hasFile())
                  <a href="{{ route('osc.permit.file', $permit) }}" target="_blank" class="btn btn-ghost btn-sm">Open</a>
                @else
                  <span class="osc-sub">None</span>
                @endif
              </td>
              <td>
                {{ $permit->loader?->name ?? '—' }}
                <small class="osc-sub">{{ $permit->created_at?->timezone(\App\Support\Kigali::ZONE)->format('j M Y') }}</small>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    @foreach($permits->filter->note as $noted)
      <div class="note" style="margin-top:var(--gap)">
        <strong>Note on {{ $noted->permit_number }}</strong>
        {{ $noted->note }}
      </div>
    @endforeach
  @else
    <div class="empty tight">
      <b>No permit in our register for this parcel</b>
      Either none was given, or it has not been loaded yet.
    </div>
  @endif
</section>

{{-- ---------------------------------------------------------------
     4. The plot itself.
     --------------------------------------------------------------- --}}
@if($premises->count() || $inspections->count())
  <section class="dense">
    <div class="sec-head">
      <h3>The plot itself</h3>
      <span class="sec-note">A parcel may carry several buildings in separate occupancy.</span>
    </div>

    @if($premises->count())
      <div class="tbl-wrap">
        <table>
          <thead><tr><th>Premises</th><th>Owner</th><th>Use</th><th>Zoning</th><th>Where</th><th>Parcels</th></tr></thead>
          <tbody>
            @foreach($premises as $p)
              <tr>
                <td><strong>{{ $p->fullName() }}</strong></td>
                <td>
                  {{ $p->owner ?: '—' }}
                  @if($p->telephone)<small class="osc-sub">{{ $p->telephone }}</small>@endif
                </td>
                <td>{{ $p->use_type ?: '—' }}</td>
                <td>{{ $p->zoningLabel() }}</td>
                <td>
                  {{ $p->district ?: '—' }}
                  @if($p->sector)<small class="osc-sub">{{ $p->sector }}{{ $p->cell ? ', ' . $p->cell : '' }}</small>@endif
                </td>
                <td>{{ implode(', ', $p->upiList()) }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif

    @if($inspections->count())
      <h4>Site inspections</h4>
      <div class="tbl-wrap">
        <table>
          {{-- No officer column. Which inspector was on the visit is the
               Unit's own record; what this office is asked at the
               counter is what was found on the plot and when. --}}
          <thead><tr><th>Date</th><th>Activity</th><th>Premises</th><th>Decision</th></tr></thead>
          <tbody>
            @foreach($inspections as $visit)
              <tr>
                <td class="nowrap">{{ $visit->inspection_date?->format('j M Y') }}</td>
                <td>{{ $visit->typeName() }}</td>
                <td>{{ $visit->entity?->fullName() ?: '—' }}</td>
                <td>
                  @if($visit->decisions())
                    {{ collect($visit->decisions())->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['short'])->join(', ') }}
                  @else
                    <span class="osc-sub">{{ Str::headline($visit->status) }}</span>
                  @endif
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </section>
@endif

@endsection

@push('styles')
{{-- One typeface across the whole Center - see the partial. --}}
@include('osc.partials.type')
<style>
  .upi-head{font-variant-numeric:tabular-nums;letter-spacing:-.5px}
  .money{font-variant-numeric:tabular-nums}

  /* The line under a section heading, where the heading needs one
     sentence of context and no more. */
  .sec-note{font-size:var(--fs-cap);color:var(--tertiary);line-height:1.5;
            max-width:52ch;text-align:right}
  @media(max-width:760px){.sec-note{text-align:left}}

  /* The first panel carries the question the page answers, so it is
     the one panel allowed to announce itself. */
  .lead-section{border-top:3px solid var(--red)}
  .lead-section h4,section h4{font-family:var(--f-head);font-size:var(--fs-base);
                              font-weight:700;color:var(--ink);letter-spacing:.3px;
                              text-transform:uppercase;margin:var(--gap) 0 var(--gap-tight)}
  .lead-section h4:first-of-type{margin-top:var(--gap-tight)}

  .clear-note{padding:var(--pad-tight) var(--pad);background:#E9F5EE;
              border-left:3px solid var(--green);font-size:var(--fs-base);
              line-height:1.6;color:var(--body-text)}
  .clear-note b{display:block;font-family:var(--f-head);font-size:var(--fs-base);
                font-weight:700;color:#1F5C23;margin-bottom:3px}

  /* A fine still owed is the figure somebody acts on. */
  td.num-owed{color:var(--red)}

  /* A letter reference. Monospaced figures so a column of them lines
     up, and never wrapped mid-reference. */
  .ref{font-family:var(--f-head);font-weight:700;font-size:var(--fs-base);
       color:var(--blue);font-variant-numeric:tabular-nums;white-space:nowrap}
  a.ref:hover{text-decoration:underline}
  .ref-flat{color:var(--ink)}

  /* ---------- One desk review, with its answer ---------- */
  .rev-card{border:1px solid var(--border);border-left:3px solid var(--border);
            padding:var(--pad-tight) var(--pad);margin-bottom:var(--gap-tight)}
  .rev-card.rc-owed{border-left-color:var(--red);background:#FFFBFA}
  .rev-card.rc-answered{border-left-color:var(--green)}
  .rev-card.rc-clear{border-left-color:var(--blue)}

  .rc-head{display:flex;justify-content:space-between;align-items:flex-start;
           gap:var(--gap);flex-wrap:wrap;margin-bottom:var(--gap-tight)}
  .rc-head b{font-family:var(--f-head);font-size:var(--fs-lg);font-weight:700;color:var(--ink)}
  .rc-head small{display:block;font-size:var(--fs-cap);color:var(--tertiary);
                 margin-top:2px;line-height:1.5}
  .rc-marks{display:flex;gap:6px;flex-wrap:wrap}

  .rc-facts{display:grid;gap:var(--gap-tight);
            grid-template-columns:repeat(auto-fit,minmax(170px,1fr));
            padding:var(--gap-tight) 0;border-top:1px solid var(--border);
            border-bottom:1px solid var(--border);margin-bottom:var(--gap-tight)}
  .rc-facts dt{font-family:var(--f-head);font-size:var(--fs-micro);font-weight:600;
               letter-spacing:.9px;text-transform:uppercase;color:var(--tertiary);margin-bottom:2px}
  .rc-facts dd{font-family:var(--f-head);font-size:var(--fs-base);font-weight:600;color:var(--ink)}

  .rc-text{margin-bottom:var(--gap-tight)}
  .rc-text b{display:block;font-family:var(--f-head);font-size:var(--fs-micro);
             font-weight:700;letter-spacing:.9px;text-transform:uppercase;
             color:var(--blue);margin-bottom:3px}
  .rc-text p{font-size:var(--fs-base);line-height:1.65;white-space:pre-line;
             color:var(--body-text)}

  .rc-answer{margin-top:var(--gap-tight);padding-top:var(--gap-tight);
             border-top:1px dashed var(--border)}
  .rc-answer>b{display:block;font-family:var(--f-head);font-size:var(--fs-micro);
               font-weight:700;letter-spacing:.9px;text-transform:uppercase;
               color:var(--tertiary);margin-bottom:var(--gap-tight)}
  .rc-answer.rc-none>b{color:var(--red)}
  .rc-answer.rc-none p{font-size:var(--fs-base);color:var(--body-text);line-height:1.6}
  .rc-act{margin-top:var(--gap-tight)}

  /* ---------- The trail of what was done ----------
     An ordered list rather than a table: each entry is a paragraph
     somebody wrote, and a paragraph in a table cell is a paragraph
     nobody reads. */
  .trail{list-style:none;display:grid;gap:var(--gap-tight)}
  .trail li{padding:var(--pad-tight);background:var(--canvas);
            border-left:3px solid var(--border)}
  .trail li.closed{border-left-color:var(--green)}
  .tr-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:5px}
  .tr-head b{font-family:var(--f-head);font-size:var(--fs-base);font-weight:700;color:var(--ink)}
  .tr-head time{margin-left:auto;font-family:var(--f-head);font-size:var(--fs-cap);
                color:var(--tertiary);white-space:nowrap}
  .trail p{font-size:var(--fs-base);color:var(--body-text);line-height:1.6;
           white-space:pre-line}
  .trail small{display:block;margin-top:6px;font-family:var(--f-head);
               font-size:var(--fs-micro);letter-spacing:.4px;text-transform:uppercase;
               color:var(--tertiary)}

  .callout small a{color:var(--danger);font-weight:600}

  @media print{
    .rev-card{break-inside:avoid}
    .rc-act{display:none!important}
  }
</style>
@endpush
