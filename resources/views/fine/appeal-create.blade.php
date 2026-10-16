@extends('layouts.app')
@section('title', 'File an Appeal')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Enforcement &middot; Appeal</div>
    <h2>{{ $fine->entity->name }}</h2>
    <p>Recording that an appeal was presented against this fine, with whatever evidence came with it.
       Nothing here decides anything &mdash; that is the district Director of Inspection's part.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('fine.show', $fine) }}" class="btn btn-ghost">Back to the fine</a>
  </div>
</div>

@if($errors->any())
  <div class="callout"><b>Cannot proceed</b><p style="font-size:14px;font-weight:400">{{ $errors->first() }}</p></div>
@endif

<div class="money {{ \App\Models\Fine::statusTone($fine->status) }}">
  <div>
    <div class="m-label">Amount</div>
    <div class="m-big">{{ number_format((float) $fine->amount) }} <span>RWF</span></div>
  </div>
  <div style="text-align:right">
    <div class="m-label">Status</div>
    <div class="m-status">{{ Str::headline($fine->status) }}</div>
  </div>
</div>

<section>
  <h3>Grounds of appeal</h3>
  <div class="desc">What the owner presented, and when.</div>

  <form method="post" action="{{ route('fine.appeal.store', $fine) }}" enctype="multipart/form-data">
    @csrf
    <div style="display:grid;gap:14px">
      <div>
        <label>Appellant's name</label>
        <input type="text" name="appellant_name"
               value="{{ old('appellant_name', $fine->entity->owner) }}" placeholder="Name">
        <div class="hint" style="margin-top:6px;font-size:12px;color:var(--tertiary)">
          Filled in from the premises' own record. Change it if someone else &mdash; a representative, a lawyer &mdash; is the one appealing.
        </div>
      </div>
      <div>
        <label>Appellant's contact</label>
        <input type="text" name="appellant_contact"
               value="{{ old('appellant_contact', $fine->entity->telephone) }}" placeholder="Phone or email">
      </div>
      <div>
        <label>Date the appeal was filed</label>
        <input type="date" name="filed_on" max="{{ date('Y-m-d') }}" value="{{ old('filed_on', date('Y-m-d')) }}" required>
      </div>
      <div>
        <label>Grounds of the appeal</label>
        <textarea name="grounds" rows="5" required minlength="10" maxlength="4000">{{ old('grounds') }}</textarea>
      </div>
      <div>
        <label>Appeal letter or evidence</label>
        <input type="file" name="evidence" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff">
        <div class="hint" style="margin-top:6px;font-size:12px;color:var(--tertiary)">
          PDF or a scanned image, up to 10 MB. Optional, but a letter with nothing on file is a letter nobody can check later.
        </div>
      </div>
      <div><button type="submit" class="btn btn-success">Record the appeal</button></div>
    </div>
  </form>
</section>

@endsection

@push('styles')
<style>
  .money{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:20px;
         padding:24px 26px;margin-bottom:22px;color:#fff;align-items:center}
  .money.good{background:var(--success)} .money.weak{background:var(--warning)}
  .money.poor{background:var(--danger)}  .money.fair{background:var(--primary)}
  .money.na{background:#9E9E9E}
  .m-label{font-family:var(--f-head);font-size:10px;letter-spacing:1.2px;text-transform:uppercase;
           opacity:.9;font-weight:600}
  .m-big{font-family:var(--f-head);font-size:34px;font-weight:800;line-height:1.1}
  .m-big span{font-size:15px;font-weight:600}
  .m-status{font-family:var(--f-head);font-size:19px;font-weight:700}
  section label{display:block;font-family:var(--f-head);font-size:11px;font-weight:600;
                letter-spacing:.6px;text-transform:uppercase;color:var(--tertiary);margin-bottom:5px}
  section input[type=text],section input[type=date],section textarea{width:100%;padding:9px 12px;
                border:1px solid var(--border);font-family:var(--f-body);font-size:14px}
</style>
@endpush
