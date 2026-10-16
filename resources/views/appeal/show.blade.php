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
    <div class="crumb">Enforcement &middot; Appeal &middot; {{ Str::headline($appeal->status) }}</div>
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
<style>
  td.k{color:var(--tertiary);width:30%;font-family:var(--f-head);font-size:11.5px;
       text-transform:uppercase;letter-spacing:.5px;vertical-align:top}
</style>
@endpush
