@extends('layouts.app')
@section('title', 'Entities Register')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Registry</div>
    <h2>Entities Register</h2>
    <p>Every premises with a signed, scanned letter on file &mdash; by owner, UPI, name or location.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('secretary.desk') }}" class="btn btn-ghost">Letter Registry</a>
  </div>
</div>

{{-- ══════════ Filter bar ══════════ --}}
<form method="get" class="fbar" id="fpanel">
  <div class="fb-fields">
    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district">
        <option value="">All districts</option>
        @foreach($districts as $d)
          <option value="{{ $d }}" @selected($filters['district'] === $d)>{{ $d }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="sector">Sector</label>
      <input type="text" name="sector" id="sector" value="{{ $filters['sector'] }}" placeholder="e.g. Kinyinya">
    </div>

    <div class="fb-group">
      <label for="cell">Cell</label>
      <input type="text" name="cell" id="cell" value="{{ $filters['cell'] }}" placeholder="e.g. Karembure">
    </div>

    <div class="fb-group">
      <label for="owner">Owner</label>
      <input type="text" name="owner" id="owner" value="{{ $filters['owner'] }}" placeholder="Name">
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
      <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
      <a href="{{ route('secretary.entities') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

@if($entities->isEmpty())
  <div class="empty">
    <b>No entities found</b>
    <span>
      @if($active)
        Nothing matches this filter. <a href="{{ route('secretary.entities') }}">Reset it</a> to see everything again.
      @else
        No premises has a scanned letter on file yet &mdash; see the
        <a href="{{ route('secretary.desk') }}">Letter Registry</a> for what is still in progress.
      @endif
    </span>
  </div>
@else
<div class="tbl-wrap">
  <table>
    <thead>
      <tr>
        <th>Owner</th>
        <th>UPI</th>
        <th>Entity name</th>
        <th>Location</th>
        <th>Reference</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      @foreach($entities as $e)
        @php $fine = $e->fines->first(); @endphp
        <tr>
          <td>{{ $e->owner ?: '—' }}</td>
          <td style="font-size:12.5px">{{ $e->upi ?: '—' }}</td>
          <td><strong>{{ $e->name }}</strong></td>
          <td style="font-size:12.5px">
            {{ collect([$e->district, $e->sector, $e->cell])->filter()->implode(', ') ?: '—' }}
          </td>
          <td style="font-size:12.5px">
            @if($fine)
              @php $link = $fine->letterLink(auth()->user()); @endphp
              @if($link)
                <a href="{{ $link['url'] }}" @if($link['kind'] === 'scan') target="_blank" @endif>
                  {{ $link['reference'] }}
                </a>
              @else
                {{ $fine->case_reference ?: $fine->reference ?: '—' }}
              @endif
            @else
              <span class="mini">&mdash;</span>
            @endif
          </td>
          <td style="text-align:right">
            <a href="{{ route('entity.show', $e) }}" class="btn btn-ghost btn-sm">View</a>
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div>
<div style="margin-top:18px">{{ $entities->links() }}</div>
@endif

@endsection

@push('styles')
<style>
  .fb-group input[type=text], .fb-group input[type=date]{width:100%;padding:8px 11px;
             border:1px solid var(--border);font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}
  .mini{color:var(--tertiary);font-size:11.5px}
</style>
@endpush
