@extends('layouts.app')
@section('title', $report->title)

@section('content')

@php
  $sealed  = (bool) $report->sealed_at;
  $open    = $report->signature_stage === 'pending_signatures';
  $signed  = $report->signatures->pluck('signer_id');
  $mine    = $signed->contains(auth()->id());
  $waiting = $outstanding;

  /* The way back off the signing chain, short of the seal - see
     CombinedReport::returnableBy() - and whether it has been taken. */
  $mayReturn = $report->returnableBy(auth()->user());
  $sentBack  = $report->isReturnedForCorrection();
@endphp

<div class="page-head">
  <div>
    <div class="crumb">Reports &middot; Combined</div>
    <h2>{{ $report->title }}</h2>
    <p>{{ $report->subjectLabel() }} &middot; {{ $report->periodLabel() }} &middot;
       {{ $report->inspections->count() }} premises</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('combined.download', $report) }}" target="_blank" rel="noopener"
       class="btn btn-primary">{{ $sealed ? 'Open signed PDF' : 'View report' }}</a>
    {{-- The Word copy is for working on: it carries every photograph, and it
         is never the sealed file, which stays the record. --}}
    <a href="{{ route('combined.word', $report) }}" class="btn btn-ghost">Export Word</a>
    <a href="{{ route('combined.index') }}" class="btn btn-ghost">All combined reports</a>
  </div>
</div>

@if($errors->any())
  <div class="callout">
    <b>Please correct the following</b>
    <p style="font-size:13.5px;font-weight:400">
      @foreach($errors->all() as $e) &bull; {{ $e }}<br> @endforeach
    </p>
  </div>
@endif

<section class="sign-panel {{ $sealed ? 'sealed' : '' }}">
  <div class="sp-head">
    <div>
      <h3>
        @if($sealed) Report signed and sealed
        @elseif($open) Awaiting signature
        @elseif($sentBack) Returned for correction
        @else Draft
        @endif
      </h3>
      <div class="sp-desc">
        @if($sealed)
          Signed {{ $report->sealed_at->format('j F Y') }}. The content is fixed.
          @if($report->verify_token)
            <div class="cr-verify">
              <strong>Anyone can verify this report</strong>
              <code>{{ route('report.verify', $report->verify_token) }}</code>
              <span>The link is printed inside the document. It shows who signed, and lets the
                holder check the signature against the certificate without access to this
                platform.</span>
            </div>
          @endif
        @elseif($open)
          Every inspector whose work this report covers signs it, and the District Inspection
          Director signs last. The Director cannot sign until the others have.
        @elseif($sentBack)
          Sent back by {{ $report->returnedBy?->name ?? 'a reviewer' }} on
          {{ $report->returned_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y, H:i') }}.
          It can be edited again, and has to be opened for signature afresh. Any signature
          given before it went back has been set aside: it covered the report as it then
          stood, so each inspector is asked for theirs again.
          <div class="cr-verify" style="border-left:3px solid var(--warning)">
            <strong>What has to be corrected</strong>
            <span style="font-size:13px;color:var(--body-text)">{{ $report->returned_reason }}</span>
          </div>
        @else
          Check it reads correctly, then open it for signature. Editing stops at that point.
        @endif
      </div>
    </div>

    <div class="sp-acts">
      @if(! $report->signature_stage
          && ($report->created_by === auth()->id() || $report->wasInspectedBy(auth()->user())))
        <form method="post" action="{{ route('combined.open', $report) }}"
              onsubmit="return confirm('Open this report for signature? It cannot be edited afterwards.')">
          @csrf
          <button type="submit" class="btn btn-primary">Open for signature</button>
        </form>
      @endif

      @if($mayReturn)
        <button type="button" class="btn btn-ghost cr-ret"
                onclick="document.getElementById('ret-combined').style.display='block';this.style.display='none'">
          Return for correction
        </button>
      @endif
    </div>
  </div>

  @if($mayReturn)
    <div id="ret-combined" class="ret-box" style="display:none">
      <form method="post" action="{{ route('combined.return', $report) }}">
        @csrf
        <b>Send this report back to be corrected</b>
        <p>
          It leaves the signing chain and becomes editable again, and must be opened for
          signature afresh. Any signature already given is set aside and asked for again,
          because it covers the report as it stands now. The reason below goes to the
          inspectors whose work it covers and stays on the record.
        </p>
        <div class="ret-row">
          <input class="fi" type="text" name="reason" required minlength="10" maxlength="500"
                 placeholder="What has to be corrected — e.g. the fourth premises is listed twice">
          <button type="submit" class="btn btn-primary">Return for correction</button>
          <button type="button" class="btn btn-ghost"
                  onclick="document.getElementById('ret-combined').style.display='none';document.querySelector('.cr-ret').style.display=''">
            Cancel
          </button>
        </div>
      </form>
    </div>
  @endif
</section>

@if($open && $stage && ! $mine)
  <section>
    <h3>Sign this report</h3>
    <div class="desc">
      @if($stage === 'director')
        You are signing as the District Inspection Director, which approves and seals the report.
      @else
        You are signing for your own work in this report.
      @endif
    </div>

    @if($stage === 'director' && $waiting->isNotEmpty())
      <div class="note" style="border-left-color:var(--danger)">
        <strong>Not yet ready for approval</strong>
        The Director signs last. Still to sign:
        {{ $waiting->pluck('name')->implode(', ') }}.
      </div>
    @else
      <form method="post" action="{{ route('combined.sign', $report) }}">
        @csrf
        <div class="cr-grid">
          <div>
            <label class="fl">Certificate password</label>
            <input class="fi" type="password" name="password" required autocomplete="off">
            <div class="hint">Asked each time you sign. It is never stored.</div>
          </div>
          <div>
            <label class="fl">Remark (optional)</label>
            <input class="fi" name="remark" maxlength="500">
          </div>
          <div>
            <label class="fl">&nbsp;</label>
            <button type="submit" class="btn btn-success">Sign</button>
          </div>
        </div>
      </form>
    @endif
  </section>
@endif

<section>
  <h3>Premises covered</h3>
  <div class="desc">{{ $report->inspections->count() }} in this report.</div>

  <div class="tbl-wrap">
    <table>
      <thead>
        <tr><th style="width:44px">S/N</th><th>Premises</th><th>Location</th>
            <th>Inspected</th><th>Inspector</th></tr>
      </thead>
      <tbody>
        @foreach($report->inspections as $i)
          <tr>
            <td class="num">{{ $loop->iteration }}</td>
            <td>
              <strong>{{ $i->entity?->name ?? 'Unnamed premises' }}</strong>
              @if($i->entity?->upi)
                <div class="cr-sub cr-mono">{{ $i->entity->upi }}</div>
              @endif
            </td>
            <td style="font-size:12.5px">
              {{ collect([$i->entity?->district, $i->entity?->sector])->filter()->implode(', ') ?: '—' }}
            </td>
            <td style="font-size:12.5px">{{ $i->inspection_date?->format('j M Y') }}</td>
            <td style="font-size:12.5px">{{ $i->inspector_name }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>

<section>
  <h3>Prepared by</h3>
  <div class="desc">Every officer who inspected at least one of these premises signs the report.</div>

  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Officer</th><th>Role</th><th>Signed</th></tr></thead>
      <tbody>
        @foreach($inspectors as $officer)
          @php $s = $report->signatures->firstWhere('signer_id', $officer->id); @endphp
          <tr>
            <td><strong>{{ $officer->name }}</strong></td>
            <td style="font-size:12.5px">{{ $officer->position ?: 'Inspector' }}</td>
            <td>
              @if($s)
                <span class="pill good">{{ $s->signed_at?->format('j M Y, H:i') }}</span>
              @else
                <span class="pill na">Not signed</span>
              @endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>

  @if($waiting->isNotEmpty())
    <div class="note" style="border-left-color:var(--secondary);margin-top:14px">
      <strong>Waiting on {{ $waiting->count() }}
        {{ \Illuminate\Support\Str::plural('signature', $waiting->count()) }}</strong>
      {{ $waiting->pluck('name')->implode(', ') }}. The report cannot be approved until they
      have signed — it speaks for their work as well.
    </div>
  @endif
</section>

<footer>City of Kigali &mdash; IDMS (Inspection Data Management System) &middot; {{ $report->title }}</footer>

@endsection

@push('styles')
<style>
  .cr-grid{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));align-items:end}
  .fl{display:block;font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
      color:var(--tertiary);margin-bottom:6px}
  .fi{width:100%;padding:10px 12px;border:1px solid #D3D8E0;border-radius:7px;
      font-size:14px;font-family:inherit;background:#fff;color:var(--ink)}
  .hint{font-size:11.5px;color:var(--tertiary);margin-top:5px}
  .cr-sub{font-size:11px;color:var(--tertiary);margin-top:2px}
  .cr-mono{font-family:Consolas,monospace}
  .cr-verify{margin-top:12px;padding:12px 14px;background:#fff;border:1px solid var(--border);
             border-radius:8px;max-width:640px}
  .cr-verify strong{display:block;font-size:12px;text-transform:uppercase;letter-spacing:.05em;
                    color:var(--muted);margin-bottom:6px}
  .cr-verify code{display:block;font-family:Consolas,monospace;font-size:12px;word-break:break-all;
                  color:var(--primary);margin-bottom:6px}
  .cr-verify span{display:block;font-size:12px;color:var(--tertiary);line-height:1.55}
  .ret-box{margin-top:16px;padding:16px 18px;background:#FFF6E5;border-left:4px solid var(--warning)}
  .ret-box b{font-family:var(--f-head);color:var(--body-text);display:block;margin-bottom:4px}
  .ret-box p{font-size:12.5px;color:var(--muted);margin-bottom:12px;max-width:620px;line-height:1.55}
  .ret-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
  .ret-row input{flex:1;min-width:180px}
</style>
@endpush
