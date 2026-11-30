@extends('layouts.app')
@section('title', 'Parcel ' . $upi)

@section('content')

{{--
  One parcel, whole.

  This is the screen the portal exists for. An officer at the counter has
  a parcel number in front of them; everything the platform knows about
  that plot is here, in the order the question is usually asked: what did
  we permit, what did the Unit make of it, what did we do about it, what
  is owed, and what else has been found.

  A UPI is a parcel and not a building. One parcel can carry several
  buildings in separate occupancy, each inspected and fined on its own,
  so this page is headed by the parcel and lists the premises standing on
  it rather than pretending the plot is one address.
--}}

@php
  $figures = [
      ['n' => $permits->count(),      'label' => 'Permits given',      'tone' => ''],
      ['n' => $reviews->count(),      'label' => 'Desk reviews',       'tone' => ''],
      ['n' => $owedReports->count(),  'label' => 'Awaiting our report','tone' => $owedReports->count() ? 'a' : 'g'],
      ['n' => $removals,              'label' => 'Removals ordered',   'tone' => $removals ? 'r' : ''],
      ['n' => $faults->count(),       'label' => 'Faults recorded',    'tone' => $faults->count() ? 'r' : ''],
  ];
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
    <a href="{{ route('osc.index') }}" class="btn btn-ghost">Portal</a>
  </div>
</div>

{{-- The search box and the four screens, the same as every other page
     in the portal: a reader who has just answered one parcel usually
     has another to look up. --}}
@include('osc.partials.find')

<div class="osc-stats">
  @foreach($figures as $f)
    <div class="stat {{ $f['tone'] }}"><b>{{ number_format($f['n']) }}</b><span>{{ $f['label'] }}</span></div>
  @endforeach
  <div class="stat {{ $owed > 0 ? 'r' : 'g' }}">
    <b class="money">{{ $owed > 0 ? number_format($owed) : '0' }}</b><span>FRW outstanding</span>
  </div>
</div>

{{-- What this office still owes on this plot, said at the top rather
     than left for a reader to work out from two panels further down. --}}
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

{{-- ---------------------------------------------------------------
     What the Center permitted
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
    @if($permits->first()?->note)
      <div class="note" style="margin-top:var(--gap)">
        <strong>Note on {{ $permits->first()->permit_number }}</strong>
        {{ $permits->first()->note }}
      </div>
    @endif
  @else
    <div class="empty tight">
      <b>No permit in our register for this parcel</b>
      Either none was given, or it has not been loaded yet.
    </div>
  @endif
</section>

{{-- ---------------------------------------------------------------
     What the Inspection Unit made of it
     --------------------------------------------------------------- --}}
<section class="dense">
  <h3>Desk reviews &mdash; by the Inspection Unit</h3>
  <div class="desc">
    A judgement on the file, not on the plot. Recorded by an Inspector and
    never editable from this portal.
  </div>

  @if($reviews->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr><th>Reviewed</th><th>Kind</th><th>Premises</th><th>Permit read</th>
              <th>Reviewer</th><th>Decision</th><th>With us</th><th></th></tr>
        </thead>
        <tbody>
          @foreach($reviews as $review)
            <tr>
              <td class="nowrap">
                {{ $review->inspection_date?->format('j M Y') }}
                @if($review->case_reference)
                  <small class="osc-sub">{{ $review->case_reference }}</small>
                @endif
              </td>
              <td>{{ config('construction.desk_review_kinds.' . $review->stage, '—') }}</td>
              <td>{{ $review->entity?->fullName() ?: '—' }}</td>
              <td>{{ $review->permit_number ?: '—' }}</td>
              <td>{{ $review->inspector?->name ?? $review->inspector_name ?: '—' }}</td>
              <td>
                @if($review->status === \App\Models\Inspection::COMPLETED && $review->decisions())
                  <span class="pill {{ $review->hasDecision(\App\Models\Inspection::DECISION_INCOMPLIANT) ? 'poor' : 'good' }}">
                    {{ collect($review->decisions())->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])->join(', ') }}
                  </span>
                @else
                  <span class="pill draft">In draft</span>
                @endif
              </td>
              <td class="num">{{ $review->osc_actions_count ?: '—' }}</td>
              <td class="num">
                @if($mayReport && $review->status === \App\Models\Inspection::COMPLETED
                    && $review->hasDecision(\App\Models\Inspection::DECISION_INCOMPLIANT))
                  <a href="{{ route('osc.report', $review) }}" class="btn btn-primary btn-sm">Report</a>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @else
    <div class="empty tight">
      <b>No desk review on this parcel</b>
      Nothing submitted for this plot has been read by the Inspection Unit yet.
    </div>
  @endif
</section>

{{-- ---------------------------------------------------------------
     What this office did about it
     --------------------------------------------------------------- --}}
<section class="dense">
  <h3>What this office did</h3>
  <div class="desc">
    The Center's own record, newest first. Nothing here replaces anything
    else &mdash; answering a refused file takes several steps and each is
    kept.
  </div>

  @if($actions->count())
    <ol class="trail">
      @foreach($actions as $action)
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
          <small>
            {{ $action->actor?->name ?? '—' }} &middot; {{ $action->actor_role }}
            @if($action->permit) &middot; permit {{ $action->permit->permit_number }} @endif
            @if($action->inspection) &middot; review of
              {{ $action->inspection->inspection_date?->format('j M Y') }} @endif
          </small>
        </li>
      @endforeach
    </ol>
  @else
    <div class="empty tight">
      <b>Nothing recorded yet</b>
      No action by this office has been reported against a review on this parcel.
    </div>
  @endif
</section>

<div class="grid2">

  {{-- ---------------------------------------------------------------
       What is owed
       --------------------------------------------------------------- --}}
  <section class="dense">
    <h3>Fines</h3>
    @if($fines->count())
      <div class="tbl-wrap">
        <table>
          <thead><tr><th>Reference</th><th>Status</th><th class="num">Amount</th><th class="num">Outstanding</th></tr></thead>
          <tbody>
            @foreach($fines as $fine)
              <tr>
                <td>
                  <strong>{{ $fine->reference ?: '—' }}</strong>
                  @if($fine->removal_ordered)
                    <small class="osc-sub">Removal ordered</small>
                  @endif
                </td>
                <td><span class="pill {{ in_array($fine->status, [\App\Models\Fine::PAID, \App\Models\Fine::WAIVED], true) ? 'good' : 'weak' }}">{{ Str::headline($fine->status) }}</span></td>
                <td class="num">{{ number_format((float) $fine->amount) }}</td>
                <td class="num">{{ $fine->outstanding() > 0 ? number_format($fine->outstanding()) : '—' }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @else
      <div class="empty tight"><b>No fine on this parcel</b></div>
    @endif
  </section>

  {{-- ---------------------------------------------------------------
       What else has been found
       --------------------------------------------------------------- --}}
  <section class="dense">
    <h3>Faults recorded</h3>
    @if($faults->count())
      <div class="tbl-wrap">
        <table>
          <thead><tr><th>Fault</th><th>Action</th><th class="num">Schedule</th></tr></thead>
          <tbody>
            @foreach($faults as $fault)
              <tr>
                <td>
                  <strong>{{ $fault->fault?->title ?? '—' }}</strong>
                  @if($fault->note)<small class="osc-sub">{{ $fault->note }}</small>@endif
                </td>
                <td>{{ $fault->action ?: '—' }}</td>
                <td class="num">{{ $fault->amountLabel() }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @else
      <div class="empty tight"><b>No fault recorded</b></div>
    @endif
  </section>

</div>

{{-- ---------------------------------------------------------------
     The rest of the plot's record
     --------------------------------------------------------------- --}}
@if($premises->count() || $inspections->count())
  <section class="dense">
    <h3>The plot itself</h3>
    <div class="desc">
      What stands on the parcel, and the site inspections carried out on it.
      A parcel may carry several buildings in separate occupancy.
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
      <div class="tbl-wrap" style="margin-top:var(--gap)">
        <table>
          <thead><tr><th>Date</th><th>Activity</th><th>Premises</th><th>Officer</th><th>Decision</th></tr></thead>
          <tbody>
            @foreach($inspections as $visit)
              <tr>
                <td class="nowrap">{{ $visit->inspection_date?->format('j M Y') }}</td>
                <td>{{ $visit->typeName() }}</td>
                <td>{{ $visit->entity?->fullName() ?: '—' }}</td>
                <td>{{ $visit->inspector?->name ?? $visit->inspector_name ?: '—' }}</td>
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
<style>
  .upi-head{font-variant-numeric:tabular-nums;letter-spacing:-.5px}
  .money{font-variant-numeric:tabular-nums}

  /* ---------- The trail of what was done ----------
     An ordered list rather than a table: each entry is a paragraph
     somebody wrote, and a paragraph in a table cell is a paragraph
     nobody reads. */
  .trail{list-style:none;display:grid;gap:var(--gap-tight)}
  .trail li{padding:var(--pad-tight) var(--pad);background:var(--canvas);
            border-left:3px solid var(--border)}
  .trail li.closed{border-left-color:var(--green)}
  .tr-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px}
  .tr-head b{font-family:var(--f-head);font-size:var(--fs-base);font-weight:700;color:var(--ink)}
  .tr-head time{margin-left:auto;font-family:var(--f-head);font-size:var(--fs-cap);
                color:var(--tertiary);white-space:nowrap}
  .trail p{font-size:var(--fs-base);color:var(--body-text);line-height:1.6;
           white-space:pre-line}
  .trail small{display:block;margin-top:7px;font-family:var(--f-head);
               font-size:var(--fs-micro);letter-spacing:.4px;text-transform:uppercase;
               color:var(--tertiary)}

  .callout small a{color:var(--danger);font-weight:600}
</style>
@endpush
