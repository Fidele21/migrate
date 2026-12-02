@extends('layouts.app')
@section('title', 'OSC Permits')

@section('content')

{{--
  The permit register: what the One Stop Center gave out.

  This is the Center's own record and nothing on this platform derives
  it. A permit stands here whether a desk review ever follows or not,
  which is the whole reason the register was needed - the platform could
  show every review that had been done and could not show the permits
  nobody had looked at.

  The Reviewed column is the one worth reading down. It says whether the
  Inspection Unit has read the file behind each permit, and what they
  made of it.
--}}

@include('osc.partials.chrome', [
    'heading' => 'Permits Given',
    'lead'    => 'The Center\'s own register, and what the Inspection Unit has made of each file.',
])

@include('osc.partials.filters', [
    'reset'      => route('osc.permits'),
    'kinds'      => $kinds,
    'categories' => $categories,
    'zonings'    => $zonings,
    'standings'  => $standings,
    'dates'      => true,
])

<section class="dense">
  <div class="sec-head">
    <h3>{{ number_format($permits->total()) }} {{ Str::plural('permit', $permits->total()) }}</h3>
    @can('osc.permit.load')
      <a href="{{ route('osc.permit.create') }}" class="btn btn-primary btn-sm">Load a permit</a>
    @endcan
  </div>

  @if($permits->count())
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>Permit</th><th>UPI</th><th>Kind</th><th>Applicant</th>
            <th>Category</th><th>Zoning</th>
            <th>Where</th><th>Issued</th><th>Expires</th><th>Standing</th><th>Copy</th>
          </tr>
        </thead>
        <tbody>
          @foreach($permits as $permit)
            <tr>
              <td>
                <strong>{{ $permit->permit_number }}</strong>
                @if($permit->application_number)
                  <small class="osc-sub">App. {{ $permit->application_number }}</small>
                @endif
              </td>
              <td>
                <a class="upi" href="{{ route('osc.upi', ['upi' => $permit->upi]) }}">{{ $permit->upi }}</a>
                @if($permit->entity)
                  <small class="osc-sub">{{ $permit->entity->fullName() }}</small>
                @endif
              </td>
              <td>{{ $permit->kindLabel() }}</td>
              <td>
                {{ $permit->applicant ?: '—' }}
                @if($permit->project)<small class="osc-sub">{{ $permit->project }}</small>@endif
              </td>
              <td class="nowrap">{{ $permit->building_category ?: '—' }}</td>
              <td>
                @if($permit->zoning)
                  <strong>{{ $permit->zoning }}</strong>
                  <small class="osc-sub">{{ $permit->zoningLabel() }}</small>
                @else
                  —
                @endif
              </td>
              <td>
                {{ $permit->district ?: '—' }}
                @if($permit->sector)<small class="osc-sub">{{ $permit->sector }}{{ $permit->cell ? ', ' . $permit->cell : '' }}</small>@endif
              </td>
              <td class="nowrap">{{ $permit->issued_on?->format('j M Y') }}</td>
              <td class="nowrap">{{ $permit->expires_on?->format('j M Y') ?: '—' }}</td>
              <td><span class="pill {{ $permit->standing() }}">{{ ucfirst($permit->standing()) }}</span></td>
              <td>
                @if($permit->hasFile())
                  <a href="{{ route('osc.permit.file', $permit) }}" target="_blank" class="btn btn-ghost btn-sm">Open</a>
                @else
                  <span class="osc-sub">None loaded</span>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    {{-- The platform's own pager: Laravel's bundled views are written
         for Tailwind or Bootstrap, neither of which this platform
         loads. See resources/views/vendor/pagination/cok.blade.php. --}}
    {{ $permits->links('vendor.pagination.cok') }}
  @else
    <div class="empty">
      <b>No permit matches</b>
      @if($active)
        Nothing in the register answers this narrowing. Reset it to see the whole register.
      @else
        The register is empty.
        @can('osc.permit.load')
          Load the first permit and every figure in the portal fills in behind it.
        @endcan
      @endif
    </div>
  @endif
</section>

@endsection

@push('styles')
{{-- One typeface across the whole Center - see the partial. --}}
@include('osc.partials.type')
@endpush
