@extends('layouts.app')
@section('title', 'Appeals')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Enforcement</div>
    <h2>Appeals</h2>
    <p>Every appeal filed against a fine, in your reach &mdash; who answered it, and whether it has been.</p>
  </div>
</div>

<form method="get" class="fbar" id="fpanel">
  <div class="fb-fields">
    <div class="fb-group">
      <label for="status">Status</label>
      <select name="status" id="status">
        <option value="">All</option>
        <option value="open" @selected($status === 'open')>Open</option>
        <option value="responded" @selected($status === 'responded')>Responded</option>
        <option value="withdrawn" @selected($status === 'withdrawn')>Withdrawn</option>
      </select>
    </div>
    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('appeal.index') }}" class="fb-reset {{ $status ? 'live' : '' }}">Reset</a>
    </div>
  </div>
</form>

@if($appeals->isEmpty())
  <div class="empty">
    <b>No appeals found</b>
    <span>
      @if($status)
        Nothing matches this filter. <a href="{{ route('appeal.index') }}">Reset it</a> to see everything again.
      @else
        No appeal has been recorded yet.
      @endif
    </span>
  </div>
@else
<div class="tbl-wrap">
  <table>
    <thead>
      <tr><th>Filed</th><th>Premises</th><th>Appellant</th><th>Fine</th><th>Status</th><th>Finding</th><th>Recorded by</th><th></th></tr>
    </thead>
    <tbody>
      @foreach($appeals as $a)
        <tr>
          <td style="white-space:nowrap">{{ $a->filed_on->format('j M Y') }}</td>
          <td><strong>{{ $a->fine->entity->name ?? '—' }}</strong></td>
          <td>{{ $a->appellant_name ?: '—' }}</td>
          <td class="num">{{ number_format((float) $a->fine->amount) }}</td>
          <td><span class="pill {{ $a->status === 'responded' ? 'good' : 'weak' }}">{{ Str::headline($a->status) }}</span></td>
          {{-- What the Director found, which is not the same question as
               how far through the workflow the appeal has got. --}}
          <td>
            @if($a->outcome)
              <span class="pill {{ $a->outcomeTone() }}">{{ $a->outcomeLabel() }}</span>
            @else
              <span style="color:var(--tertiary)">&mdash;</span>
            @endif
          </td>
          <td style="font-size:12.5px">{{ $a->recorder?->name ?: '—' }}</td>
          <td><a href="{{ route('appeal.show', $a) }}">Open</a></td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div>
<div style="margin-top:18px">{{ $appeals->links() }}</div>
@endif

@endsection

@push('styles')
{{-- The same skin the dashboards wear - typeface, text colours,
     the white panel and the green topbar. See partials/unit-skin. --}}
@include('partials.unit-skin')
@endpush


@push('scripts')
<script>
(function () {
  var form = document.getElementById('fpanel');
  if (!form) return;
  form.querySelectorAll('select').forEach(function (el) {
    el.addEventListener('change', function () { form.submit(); });
  });
})();
</script>
@endpush
