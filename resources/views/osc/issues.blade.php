@extends('layouts.app')
@section('title', 'UPIs with Issues')

@section('content')

{{--
  The parcels carrying something.

  Three things count as an issue here and nothing else: a fine that has
  been confirmed and is not yet settled, a removal that has been ordered,
  and a fault standing on the record. A severe decision on a report is
  deliberately not a fourth - every one of them results in one of the
  three, so counting it as well would list the same parcel twice for one
  event.

  A fine that is still only proposed is not on this list either. It has
  not been confirmed by anybody, so the city is not yet owed it, and a
  register that chased proposals would have the Center telephoning owners
  about money the Unit had not decided on.
--}}

@php
  $carry = array_filter($filters);
@endphp

@include('osc.partials.chrome', [
    'heading' => 'UPIs with Issues',
    'lead'    => 'A confirmed fine not yet settled, a removal ordered, or a fault on the record.',
])

@include('osc.partials.filters', [
    'reset'      => route('osc.issues'),
    'zonings'    => $zonings,
    'issueKinds' => $issueKinds,
])

<div class="osc-stats">
  <div class="stat r">
    <b>{{ number_format($figures['issues']) }}</b><span>Parcels carrying something</span>
  </div>
  <a class="stat" href="{{ route('osc.permits', $carry) }}">
    <b>{{ number_format($figures['permits']) }}</b><span>Permits in the register</span>
  </a>
  <a class="stat {{ $figures['owed'] ? 'a' : 'g' }}" href="{{ route('osc.reviews', $carry + ['standing' => 'owed']) }}">
    <b>{{ number_format($figures['owed']) }}</b><span>Awaiting our report</span>
  </a>
</div>

<section class="dense">
  <div class="sec-head">
    <h3>{{ number_format($issues->total()) }} {{ Str::plural('parcel', $issues->total()) }}</h3>
    <div class="desc" style="margin:0">Heaviest first: what is owed, then what has been ordered removed.</div>
  </div>

  @if($issues->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>UPI</th><th>Premises</th><th>Where</th>
            <th class="num">Fines owed</th><th class="num">Outstanding</th>
            <th class="num">Removals</th><th class="num">Faults</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($issues as $row)
            @php $upi = $row->upiList()[0] ?? null; @endphp
            <tr>
              <td>
                @if($upi)
                  <a class="upi" href="{{ route('osc.upi', ['upi' => $upi]) }}">{{ $upi }}</a>
                  @if(count($row->upiList()) > 1)
                    <small class="osc-sub">+{{ count($row->upiList()) - 1 }} more
                      {{ Str::plural('parcel', count($row->upiList()) - 1) }}</small>
                  @endif
                @else
                  <span class="osc-sub">Not recorded</span>
                @endif
              </td>
              <td>
                <strong>{{ $row->fullName() }}</strong>
                <small class="osc-sub">{{ $row->owner }}</small>
              </td>
              <td>
                {{ $row->district ?: '—' }}
                @if($row->sector)<small class="osc-sub">{{ $row->sector }}{{ $row->cell ? ', ' . $row->cell : '' }}</small>@endif
              </td>
              <td class="num">{{ $row->owed_count ? number_format($row->owed_count) : '—' }}</td>
              {{-- What is actually still owed, not what was imposed: a
                   fine part paid is chased for the balance. --}}
              <td class="num">{{ $row->owedBalance > 0 ? 'FRW ' . number_format($row->owedBalance) : '—' }}</td>
              <td class="num">
                @if($row->removal_count)
                  <span class="pill poor">{{ number_format($row->removal_count) }}</span>
                @else
                  —
                @endif
              </td>
              <td class="num">{{ $row->faultCount ? number_format($row->faultCount) : '—' }}</td>
              <td class="num">
                @if($upi)
                  <a href="{{ route('osc.upi', ['upi' => $upi]) }}" class="btn btn-ghost btn-sm">Open</a>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    {{ $issues->links('vendor.pagination.cok') }}
  @else
    <div class="empty">
      <b>Nothing outstanding</b>
      @if($active)
        No parcel in this narrowing carries a confirmed fine, a removal order or a
        recorded fault.
      @else
        No parcel on the platform carries a confirmed fine, a removal order or a
        recorded fault.
      @endif
    </div>
  @endif
</section>

@endsection
