@extends('layouts.app')
@section('title', 'Combined reports')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Reports</div>
    <h2>Combined reports</h2>
    <p>One report covering several premises over a period. Drawn up by an officer who
       inspected at least one of them, and approved by the District Inspection Director once
       every inspector whose work it covers has signed.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('combined.create') }}" class="btn btn-primary">New combined report</a>
  </div>
</div>

<section>
  @if($reports->isEmpty())
    <div class="empty" style="padding:36px">
      <b>No combined reports yet</b>
      <span>Draw one up to report on a period's work in a single document.</span>
    </div>
  @else
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>Report</th><th>Period</th><th class="num">Premises</th>
            <th>Signatures</th><th>Status</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($reports as $r)
            <tr>
              <td>
                <strong>{{ $r->title }}</strong>
                <div class="cr-sub">
                  {{ $r->subjectLabel() }} &middot; drawn up by {{ $r->creator?->name ?? '—' }}
                </div>
              </td>
              <td style="font-size:12.5px">{{ $r->periodLabel() }}</td>
              <td class="num">{{ $r->inspections_count }}</td>
              <td style="font-size:12.5px">{{ $r->signatures->count() }}</td>
              <td>
                @if($r->sealed_at)
                  <span class="pill good">Sealed</span>
                @elseif($r->signature_stage === 'pending_signatures')
                  <span class="pill weak">Awaiting signature</span>
                @elseif($r->isReturnedForCorrection())
                  <span class="pill weak">Returned</span>
                @else
                  <span class="pill na">Draft</span>
                @endif
              </td>
              <td class="num">
                <a href="{{ route('combined.show', $r) }}" class="btn btn-ghost btn-sm">Open</a>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    <div style="margin-top:18px">{{ $reports->links() }}</div>
  @endif
</section>

<footer>City of Kigali &mdash; IDMS (Inspection Data Management System) &middot; Combined reports</footer>

@endsection

@push('styles')
<style>
  .cr-sub{font-size:11.5px;color:var(--tertiary);margin-top:2px}
</style>
@endpush
