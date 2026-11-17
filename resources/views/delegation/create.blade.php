@extends('layouts.app')
@section('title', 'Request cover')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Inspection &middot; Leave</div>
    <h2>Request cover</h2>
    <p>{{ $office }} &mdash; for the days you are away.</p>
  </div>
</div>

@if($errors->any())
  <div class="alert-bad">
    @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach
  </div>
@endif

{{-- An empty pool is a dead end rather than a filter to loosen, so the
     form is not drawn at all. --}}
@if($candidates->isEmpty())
  <div class="alert-bad">
    Nobody is available to cover {{ $office }}.
    @if($office === 'Director of Inspection')
      This office is covered by an inspector of its own district, and none is active.
    @else
      This office is covered by the
      {{ implode(' or ', \App\Models\RoleDelegation::STAND_INS[$office]) }},
      and that post is vacant or inactive.
    @endif
  </div>
@else

<form method="post" action="{{ route('delegation.store') }}">
  @csrf

  <div class="step">
    <div class="step-bar"><span class="step-no">1</span> Cover</div>
    <div class="step-body">
      <div class="fgrid">
        <div>
          <label class="fl">Officer</label>
          <select class="fi" name="delegate_id" required>
            <option value="">Select</option>
            @foreach($candidates as $c)
              <option value="{{ $c->id }}" @selected((int) old('delegate_id') === $c->id)>
                {{ $c->name }}@if($c->position) &mdash; {{ $c->position }}@endif
              </option>
            @endforeach
          </select>
          <div class="hint">
            @if($office === 'Director of Inspection')
              Inspectors of your district.
            @else
              Officers at City of Kigali level with inspection authority.
            @endif
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="step">
    <div class="step-bar"><span class="step-no">2</span> Period</div>
    <div class="step-body">
      <div class="fgrid">
        <div>
          <label class="fl">First day</label>
          <input class="fi" type="date" name="starts_on" required
                 min="{{ $today }}" value="{{ old('starts_on', $today) }}">
        </div>
        <div>
          <label class="fl">Last day</label>
          <input class="fi" type="date" name="ends_on" required
                 min="{{ $today }}" value="{{ old('ends_on') }}">
          <div class="hint">The office returns to you the following day.</div>
        </div>
        <div style="grid-column:1/-1">
          <label class="fl">Reason</label>
          <input class="fi" type="text" name="reason" required minlength="5" maxlength="1000"
                 value="{{ old('reason') }}" placeholder="Annual leave, official mission, sick leave">
        </div>
      </div>
    </div>
  </div>

  <div class="save-bar">
    <div class="sb-note">
      Takes effect only once the officer accepts. You keep your own authority throughout.
    </div>
    <div class="sb-actions">
      <a href="{{ route('delegation.index') }}" class="btn btn-ghost">Cancel</a>
      <button type="submit" class="btn btn-success">Send request</button>
    </div>
  </div>
</form>

@endif

@endsection
