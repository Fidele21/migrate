@extends('layouts.app')
@section('title', 'Appeal')

@section('content')

@php
  $fine       = $appeal->fine;
  $inspection = $fine->inspection;
  $e          = $fine->entity;
@endphp

<div class="page-head">
  <div>
    <div class="crumb">
      Enforcement &middot; Appeal &middot; {{ Str::headline($appeal->status) }}
      @if($appeal->outcome)
        &middot; {{ $appeal->outcomeLabel() }}
      @endif
    </div>
    <h2>{{ $fine->entity->name }}</h2>
    <p>
      @if($e->upi)UPI {{ $e->upi }} &middot; @endif
      {{ collect([$e->district, $e->sector, $e->cell])->filter()->implode(', ') }}
      <br>
      Filed {{ $appeal->filed_on->format('j F Y') }}
      @if($appeal->recorder) by {{ $appeal->recorder->name }} @endif
      against a fine of {{ number_format((float) $fine->amount) }} RWF.
    </p>
  </div>
  <div class="head-actions">
    @if($inspection)
      <a href="{{ route('inspection.preview', $inspection) }}" class="btn btn-ghost" target="_blank">
        Inspection report
      </a>
    @endif
    <a href="{{ route('fine.show', $fine) }}" class="btn btn-ghost">The fine</a>
  </div>
</div>

<div class="grid2">
  <section>
    <h3>Grounds of appeal</h3>
    <div class="desc">As presented by the owner</div>
    <table>
      <tbody>
        <tr><td class="k">Appellant</td><td>{{ $appeal->appellant_name ?: ($fine->entity->owner ?: '—') }}</td></tr>
        @if($appeal->appellant_contact)
          <tr><td class="k">Contact</td><td>{{ $appeal->appellant_contact }}</td></tr>
        @endif
        <tr><td class="k">Grounds</td><td style="white-space:pre-wrap">{{ $appeal->grounds }}</td></tr>
        <tr>
          <td class="k">Evidence</td>
          <td>
            @if($appeal->hasEvidence())
              <a href="{{ route('appeal.evidence', $appeal) }}" target="_blank">{{ $appeal->evidence_name ?: 'Open' }}</a>
            @else
              &mdash;
            @endif
          </td>
        </tr>
      </tbody>
    </table>
  </section>

  <section>
    <h3>Response</h3>
    @if($appeal->responseDocument)
      <div class="desc">Drafted {{ $appeal->responseDocument->created_at->format('j M Y') }}</div>

      @if($appeal->outcome)
        <table style="margin-bottom:14px">
          <tbody>
            <tr>
              <td class="k">Finding</td>
              <td>
                <span class="pill {{ $appeal->outcomeTone() }}">{{ $appeal->outcomeLabel() }}</span>
              </td>
            </tr>
            @if($appeal->proposesChange())
              <tr>
                <td class="k">{{ $appeal->status === \App\Models\FineAppeal::RESPONDED ? 'Applied' : 'Proposed' }}</td>
                <td>
                  @if($appeal->proposed_amount !== null)
                    @if($appeal->waivesTheFine())
                      Fine waived in full
                    @else
                      {{ number_format((float) $appeal->proposed_amount) }} RWF
                    @endif
                    {{-- The figure the letter was served at, which the fine
                         itself no longer shows once the outcome is applied. --}}
                    <span class="small" style="color:var(--tertiary)">
                      &middot; was {{ number_format((float) ($fine->original_amount ?? $fine->amount)) }} RWF
                    </span>
                    <br>
                  @endif
                  @if(! empty($appeal->proposed_decision))
                    Decision
                    &rarr;
                    {{ collect($appeal->proposed_decision)
                        ->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'] ?? $d)
                        ->implode(', ') }}
                    {{-- The sealed report is not reopened for this; it keeps
                         stating what was found on the day. See
                         Inspection::decisionAmendmentNote(). --}}
                    <br>
                    <span class="small" style="color:var(--tertiary)">
                      The sealed report still states the original decision, as the
                      account of the visit itself.
                    </span>
                  @endif
                </td>
              </tr>
            @else
              <tr>
                <td class="k">Effect</td>
                <td>The fine and the decision stand as served.</td>
              </tr>
            @endif
            @if($appeal->proposal_reason)
              <tr><td class="k">Reason</td><td style="white-space:pre-wrap">{{ $appeal->proposal_reason }}</td></tr>
            @endif
          </tbody>
        </table>
      @endif
      <div class="empty" style="padding:30px">
        <b>{{ Str::headline($appeal->responseDocument->status) }}</b>
        <span>
          @if($appeal->status === \App\Models\FineAppeal::RESPONDED)
            Applied {{ $appeal->applied_at?->diffForHumans() }}.
          @else
            Carries the City's own verification and approval chain, same as any other letter.
          @endif
        </span>
      </div>
      <a href="{{ route('letter.show', $appeal->responseDocument) }}" class="btn btn-ghost" style="margin-top:14px">Open the response</a>
    @elseif($canDraft)
      <div class="desc">Nobody has drafted an answer yet.</div>
      <a href="{{ route('appeal.response.create', $appeal) }}" class="btn btn-success" style="margin-top:14px">Draft the response</a>
    @else
      <div class="empty" style="padding:30px">
        <b>Awaiting a response</b>
        <span>The district's own Director of Inspection drafts this, not the inspection team.</span>
      </div>
    @endif
  </section>
</div>

@endsection

@push('styles')
{{-- The same skin the dashboards wear - typeface, text colours,
     the white panel and the green topbar. See partials/unit-skin. --}}
@include('partials.unit-skin')

<style>
  td.k{color:var(--tertiary);width:30%;font-family:var(--f-head);font-size:11.5px;
       text-transform:uppercase;letter-spacing:.5px;vertical-align:top}
</style>
@endpush
