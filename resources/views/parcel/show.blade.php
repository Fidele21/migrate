@extends('layouts.app')
@section('title', 'Parcel ' . $upi)

@section('content')

{{-- One parcel, and every building standing on it.

     A UPI identifies a parcel of land, not a building. One parcel often
     carries several buildings in separate occupancy - three houses
     behind one gate, each with its own owner - and each is inspected on
     its own and served its own correspondence. Nothing showed that
     before this page: a parcel was assumed to be one premises, so an
     officer had no way to see what else stood on it. --}}

<div class="page-head">
  <div>
    <div class="crumb">Parcel</div>
    <h2 style="font-variant-numeric:tabular-nums">{{ $upi }}</h2>
    <p>
      {{ $buildings->count() }} {{ Str::plural('building', $buildings->count()) }} recorded
      @if($buildings->count() > 1)
        &middot; each is inspected on its own and served its own correspondence
      @endif
    </p>
  </div>
  <div class="head-actions">
    <a href="{{ url()->previous() }}" class="btn btn-ghost">Back</a>
  </div>
</div>

<section>
  <h3>Buildings on this parcel</h3>
  <div class="desc">A building with no unit named is the only one recorded at that name.</div>

  <table>
    <thead>
      <tr>
        <th>Building</th>
        <th>Owner</th>
        <th>Use</th>
        <th>Category</th>
        <th style="text-align:right">Inspections</th>
        <th>Last visit</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      @foreach($buildings as $b)
        @php $last = $b->inspections->first(); @endphp
        <tr>
          <td>
            <strong>{{ $b->name }}</strong>
            @if($b->unit_label)
              <br><span class="mini">{{ $b->unit_label }}</span>
            @endif
            {{-- A premises may span more than one parcel, so say where
                 this building stands on others besides this one. --}}
            @php $others = array_values(array_diff($b->upiList(), [$upi])); @endphp
            @if($others)
              <br><span class="mini">also on {{ implode(', ', $others) }}</span>
            @endif
          </td>
          <td>{{ $b->owner ?: '—' }}</td>
          <td>{{ $b->use_type ?: '—' }}</td>
          <td>{{ $b->type_code }}</td>
          <td style="text-align:right">{{ $b->inspections->count() }}</td>
          <td>{{ $last?->inspection_date?->format('j M Y') ?: 'Not yet inspected' }}</td>
          <td style="text-align:right">
            <a href="{{ route('entity.show', $b) }}" class="btn btn-ghost btn-sm">Open</a>
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
</section>

@if($buildings->count() > 1)
  <div class="parcel-hint">
    <b>Why several buildings share this UPI</b>
    <p>
      A UPI identifies the parcel, not what is built on it. Where a parcel
      carries buildings in separate occupancy, each is a premises in its own
      right: it is inspected separately, scored separately, and where a
      notice is due it is addressed to that building's own owner. Use the
      <em>Building or unit</em> field on the inspection form to say which one
      was visited.
    </p>
  </div>
@endif

@endsection

@push('styles')
<style>
  .mini{font-size:11.5px;color:var(--muted)}
  .parcel-hint{border:1px solid var(--line);background:#F7F9FC;border-radius:9px;
    padding:13px 16px;margin-top:16px}
  .parcel-hint b{font-size:13px}
  .parcel-hint p{font-size:12.5px;color:var(--muted);margin:5px 0 0;line-height:1.6}
</style>
@endpush
