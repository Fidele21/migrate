@extends('layouts.app')
@section('title', 'UPIs with Issues')

@section('content')

{{--
  The parcels carrying something.

  Two things count as an issue here and nothing else.

  A fine that has been confirmed and is not yet settled. That is a debt
  the city is owed, it was served on the owner by letter, and the letter
  is what the owner brings to this counter - so the reference number in
  the register is a link to the signed copy of it. The inspection report
  behind it is not offered and is not this office's business: the report
  is the Unit's account of a visit, the letter is what was required of
  the owner, and the question at the counter is always the second one.

  And a fault standing on the record with no letter served yet. That is
  the stage before a debt. There is nothing to chase and nothing to
  quote, and an owner asking about their plot is told a matter is in hand
  rather than being read a finding the Unit has not put to them in
  writing.

  "A removal ordered" used to be a third. A removal is ordered on a fine,
  so a parcel carrying one answers the first of the two already; it is
  drawn on the row it belongs to rather than being a way in of its own.

  A fine still only proposed is on no part of this list. Nobody has
  confirmed it, so the city is not yet owed it, and a register that
  chased proposals would have the Center telephoning owners about money
  the Unit had not decided on.

  No officer is named anywhere on this screen. Which inspector found the
  fault and which reviewer read the file are the Unit's own record; what
  the Center is asked for is the parcel, the letter and the money.
--}}

@php
  $carry = array_filter($filters);
@endphp

@include('osc.partials.chrome', [
    'heading' => 'UPIs with Issues',
    'lead'    => 'A confirmed fine not yet settled, or a fault on the record with no letter served yet.',
])

@include('osc.partials.filters', [
    'reset'      => route('osc.issues'),
    'zonings'    => $zonings,
    'issueKinds' => $issueKinds,
])

<div class="osc-stats">
  <div class="stat r">
    <b>{{ number_format($issues->total()) }}</b><span>Parcels carrying something</span>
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
    <div class="desc" style="margin:0">Heaviest first: what is owed, then what is still in hand.</div>
  </div>

  @if($issues->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th class="rowno">#</th>
            <th>UPI</th><th>Owner</th><th>Where</th>
            <th>Letter</th><th class="num">Outstanding</th>
            <th class="num">Faults</th><th>Stage</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($issues as $row)
            @php $upi = $row->upiList()[0] ?? null; @endphp
            <tr>
              <td class="rowno">{{ $issues->firstItem() + $loop->index }}</td>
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
                <strong>{{ $row->owner ?: '—' }}</strong>
                <small class="osc-sub">{{ $row->fullName() }}</small>
              </td>
              <td>
                {{ $row->district ?: '—' }}
                @if($row->sector)<small class="osc-sub">{{ $row->sector }}{{ $row->cell ? ', ' . $row->cell : '' }}</small>@endif
              </td>

              {{-- The reference the owner has in their hand, and the
                   signed copy behind it. Served through the portal's own
                   route, which the Unit's document policy would refuse
                   this office - see OscController::letterScan(). Never
                   the report: see the note at the head of this file. --}}
              <td>
                @forelse($row->servedLetters as $letter)
                  @if($letter->hasScan())
                    <a class="ref" href="{{ route('osc.letter.scan', $letter) }}" target="_blank"
                       title="Open the signed copy">{{ $letter->reference_number }}</a>
                  @else
                    <span class="ref ref-flat">{{ $letter->reference_number }}</span>
                    <small class="osc-sub">No signed copy on file</small>
                  @endif
                @empty
                  @if($row->isOngoing)
                    <span class="osc-sub">Not served yet</span>
                  @else
                    <span class="osc-sub">No referenced letter on record</span>
                  @endif
                @endforelse
              </td>

              {{-- What is actually still owed, not what was imposed: a
                   fine part paid is chased for the balance. --}}
              <td class="num">{{ $row->owedBalance > 0 ? 'FRW ' . number_format($row->owedBalance) : '—' }}</td>
              <td class="num">{{ $row->faultCount ? number_format($row->faultCount) : '—' }}</td>

              <td>
                @if($row->isOngoing)
                  <span class="pill weak">Ongoing</span>
                  <small class="osc-sub">No letter served yet</small>
                @else
                  <span class="pill poor">{{ number_format($row->owed_count) }}
                    {{ Str::plural('fine', $row->owed_count) }} owed</span>
                  @if($row->removal_count)
                    <small class="osc-sub">Removal ordered</small>
                  @endif
                @endif
              </td>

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
        No parcel in this narrowing carries a confirmed fine or a fault awaiting a letter.
      @else
        No parcel on the platform carries a confirmed fine or a fault awaiting a letter.
      @endif
    </div>
  @endif
</section>

@endsection

@push('styles')
{{-- One typeface across the whole Center - see the partial. --}}
@include('osc.partials.type')
<style>
  /* The row number is a position in the list, not a figure in it - the
     same treatment the desk review register gives it. */
  th.rowno,td.rowno{width:1%;text-align:right;white-space:nowrap}
  td.rowno{font-family:var(--f-head);font-size:var(--fs-cap);
           color:var(--tertiary);font-variant-numeric:tabular-nums}

  /* A letter reference, drawn as the parcel page draws it so the same
     number looks like the same thing on both screens: tabular figures
     so a column of them lines up, and never wrapped mid-reference. */
  .ref{display:block;font-family:var(--f-head);font-weight:700;font-size:var(--fs-base);
       color:var(--blue);font-variant-numeric:tabular-nums;white-space:nowrap}
  a.ref:hover{text-decoration:underline}
  .ref-flat{color:var(--ink)}
</style>
@endpush
