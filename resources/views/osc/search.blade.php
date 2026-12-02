@extends('layouts.app')
@section('title', 'Find a parcel')

@section('content')

{{--
  The parcels a typed term could mean.

  A whole UPI never reaches this screen - it goes straight to the parcel.
  Neither does a term that answers with exactly one parcel. What is left
  is the case where the platform would have to guess, and guessing is how
  the wrong plot gets acted on: so the candidates are listed and the
  officer chooses.
--}}

@include('osc.partials.chrome', [
    'heading' => 'Find a parcel',
    'lead'    => $term === ''
        ? 'A UPI, an owner, a permit number or a premises name.'
        : 'Parcels matching “' . $term . '”.',
])

<section class="dense">
  @if($term === '')
    <div class="empty">
      <b>Type a parcel number</b>
      Province / district / sector / cell / parcel, as 1/02/05/03/4745 &mdash; or
      an owner, a permit number, or the name of a premises.
    </div>
  @elseif($candidates->count())
    <h3>{{ $candidates->count() }} {{ Str::plural('parcel', $candidates->count()) }}</h3>
    <div class="desc">Choose the one meant. Nothing is assumed from a partial match.</div>

    <ul class="cand">
      @foreach($candidates as $row)
        <li>
          <a href="{{ route('osc.upi', ['upi' => $row['upi']]) }}">
            <span class="upi">{{ $row['upi'] }}</span>
            <b>
              {{ $row['premises'] ? implode(' · ', $row['premises']) : 'No premises recorded' }}
              @if($row['more']) <i>+{{ $row['more'] }} more</i> @endif
            </b>
            <small>
              {{ collect([
                    $row['owner'] ?: null,
                    $row['district'] ?: null,
                    $row['permits'] ? $row['permits'] . ' ' . Str::plural('permit', $row['permits']) . ' given' : null,
                 ])->filter()->join(' · ') ?: 'Nothing else on record' }}
            </small>
          </a>
        </li>
      @endforeach
    </ul>
  @else
    <div class="empty">
      <b>Nothing matches “{{ $term }}”</b>
      No parcel in the permit register and no premises on the platform answers
      that. Check the number, or search for the owner instead.
    </div>
  @endif
</section>

@endsection

@push('styles')
{{-- One typeface across the whole Center - see the partial. --}}
@include('osc.partials.type')
<style>
  .cand{list-style:none;display:grid;gap:2px;
        grid-template-columns:repeat(auto-fit,minmax(290px,1fr))}
  .cand li a{display:block;padding:var(--pad-tight) var(--pad);background:var(--canvas);
             text-decoration:none}
  .cand li a:hover{background:#E8F4FA}
  .cand li a:focus-visible{outline:2px solid var(--primary);outline-offset:-2px}
  .cand .upi{display:block;font-size:var(--fs-md);margin-bottom:3px}
  .cand b{display:block;font-family:var(--f-head);font-size:var(--fs-base);
          font-weight:600;color:var(--ink)}
  .cand b i{font-style:normal;font-weight:400;color:var(--tertiary);
            font-size:var(--fs-cap)}
  .cand small{display:block;margin-top:2px;font-size:var(--fs-cap);
              color:var(--tertiary);line-height:1.5}
</style>
@endpush
