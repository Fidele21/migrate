@extends('layouts.app')
@section('title', 'Load the Fine Register')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Fines</div>
    <h2>Load the Fine Register</h2>
    <p>Upload the register of fines recorded on paper. Every row is checked here before
       anything is owed: nothing reaches the Recovery Officer until it is confirmed.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('fine.index') }}" class="btn btn-ghost">Fines</a>
    <a href="{{ route('fine.import.removals') }}" class="btn btn-ghost">Premises to remove</a>
  </div>
</div>

@if(session('status'))
  <div class="note" style="border-left-color:var(--green);background:#E9F5EE">
    <strong style="color:#00612B">Done</strong>{{ session('status') }}
  </div>
@endif

@if($errors->any())
  <div class="callout">
    <b>That file was not loaded</b>
    <p style="font-size:13.5px;font-weight:400">
      @foreach($errors->all() as $e)&bull; {{ $e }}<br>@endforeach
    </p>
  </div>
@endif

<section>
  <h3>Upload a register</h3>
  <div class="desc">A CSV or an Excel file with the register's own column headings —
    District, Sector, UPI, Name of Owner, Building Category, Faults, Fines, Action Taken,
    Inspection date and Letter Ref. Number. The file is read, not trusted: figures are
    checked against the sanction schedule and repeated letters are set aside.</div>

  <form method="post" action="{{ route('fine.import.store') }}" enctype="multipart/form-data">
    @csrf

    <div style="display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
      <div>
        <label class="fl">Register file <span style="color:var(--red)">*</span></label>
        <input class="fi" type="file" name="file" accept=".csv,.xlsx,.xls" required>
        <div class="hint">Up to 20 MB. Excel or CSV — whichever the sheet exports.</div>
      </div>
      <div>
        <label class="fl">Note</label>
        <input class="fi" type="text" name="note" maxlength="500"
               value="{{ old('note') }}" placeholder="Which register this is, and for what period">
      </div>
    </div>

    <div style="margin-top:18px">
      <button type="submit" class="btn btn-success">Read the file</button>
    </div>
  </form>
</section>

<section>
  <h3>Registers loaded</h3>
  <div class="desc">A batch stays here for good, so an imported fine can always be traced
    back to the file it came from.</div>

  @if($batches->isEmpty())
    <div class="empty" style="padding:30px">
      <b>Nothing loaded yet</b>
      <span>Upload a register above to begin.</span>
    </div>
  @else
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>File</th><th>Loaded by</th><th class="num">Fines</th>
            <th class="num">Proposed</th><th class="num">Confirmed</th>
            <th class="num">Total</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($batches as $batch)
            <tr>
              <td>
                <strong>{{ $batch->filename }}</strong>
                <div style="font-size:11.5px;color:var(--muted)">
                  {{ $batch->created_at->format('j M Y, H:i') }}
                  @if($batch->note) &middot; {{ $batch->note }} @endif
                </div>
              </td>
              <td style="font-size:12.5px">{{ $batch->user?->name ?? '—' }}</td>
              <td class="num">{{ number_format($batch->fines_count) }}</td>
              <td class="num">
                @if($batch->proposed_count)
                  <span class="pill weak">{{ number_format($batch->proposed_count) }}</span>
                @else
                  —
                @endif
              </td>
              <td class="num">
                @if($batch->confirmed_count)
                  <span class="pill good">{{ number_format($batch->confirmed_count) }}</span>
                @else
                  —
                @endif
              </td>
              <td class="num">{{ number_format((float) $batch->total_amount) }}</td>
              <td class="num">
                <a href="{{ route('fine.import.show', $batch) }}" class="btn btn-ghost btn-sm">
                  {{ $batch->proposed_count ? 'Review' : 'Open' }}
                </a>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
</section>

<footer>City of Kigali &mdash; Digital Inspection Platform &middot; Fine register</footer>

@endsection

@push('styles')
<style>
  .fl{display:block;font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
      color:var(--muted);margin-bottom:6px}
  .fi{width:100%;padding:10px 12px;border:1px solid #D3D8E0;border-radius:7px;
      font-size:14px;font-family:inherit;background:#fff;color:var(--ink)}
  .fi:focus{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(0,51,160,.11)}
  .hint{font-size:11.5px;color:var(--muted);margin-top:5px}
</style>
@endpush
