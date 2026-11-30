{{--
  The portal's heading.

  Expects $heading, and takes $lead for the one line under it where a
  screen has something worth saying. The search box and the tabs follow
  from osc.partials.find, which the parcel page includes on its own
  because its heading is a UPI rather than a screen name.
--}}

<div class="page-head ph-tight">
  <div>
    <div class="crumb">One Stop Center</div>
    <h2>{{ $heading }}</h2>
    @isset($lead)<p>{{ $lead }}</p>@endisset
  </div>
  <div class="head-actions">
    @can('osc.permit.load')
      <a href="{{ route('osc.permit.create') }}" class="btn btn-primary">Load a permit</a>
    @endcan
  </div>
</div>

@include('osc.partials.find')
