@extends('layouts.app')
@section('title', 'Leave')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Inspection</div>
    <h2>Leave</h2>
    <p>Cover arrangements for periods of absence.</p>
  </div>
  @if($office)
    <div class="head-actions">
      <a href="{{ route('delegation.create') }}" class="btn btn-success">Request cover</a>
    </div>
  @endif
</div>

@if($errors->any())
  <div class="alert-bad">
    @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach
  </div>
@endif

{{-- What this account holds on somebody else's behalf. Shown first: an
     officer needs to know which authority they are using before they use
     it, not after. --}}
@if($acting)
  <div class="from-block">
    <div>
      <b>Acting {{ $acting->office }}</b>
      &mdash; {{ $acting->district->name ?? 'City of Kigali' }}
    </div>
    <div class="mini">
      For {{ $acting->delegator?->name ?? '—' }} &middot;
      until {{ $acting->ends_on->format('j M Y') }}
    </div>
  </div>
@endif

<h3 class="sec-head">Requests to you</h3>

@if($received->isEmpty())
  <div class="empty">
    <b>No requests</b>
    <span>Nobody has asked you to cover for them.</span>
  </div>
@else
<div class="tbl-wrap">
  <table>
    <thead>
      <tr><th>Office</th><th>Officer</th><th>Period</th><th>Reason</th><th>Status</th><th></th></tr>
    </thead>
    <tbody>
      @foreach($received as $d)
        <tr>
          <td>
            <strong>{{ $d->office }}</strong>
            <div class="mini">{{ $d->district->name ?? 'City of Kigali' }}</div>
          </td>
          <td>{{ $d->delegator?->name ?? '—' }}</td>
          <td style="white-space:nowrap">
            {{ $d->starts_on->format('j M Y') }}
            <div class="mini">to {{ $d->ends_on->format('j M Y') }}</div>
          </td>
          <td>{{ $d->reason ?: '—' }}</td>
          <td><span class="pill {{ $d->isActive() ? 'good' : 'weak' }}">{{ $d->state() }}</span></td>
          <td style="white-space:nowrap">
            @if($d->status === \App\Models\RoleDelegation::REQUESTED)
              <form method="post" action="{{ route('delegation.respond', $d) }}" style="display:inline">
                @csrf
                <input type="hidden" name="answer" value="accept">
                <button type="submit" class="btn btn-success">Accept</button>
              </form>
              <button type="button" class="btn btn-ghost"
                      onclick="document.getElementById('decline-{{ $d->id }}').hidden = false">
                Decline
              </button>
              <form method="post" action="{{ route('delegation.respond', $d) }}"
                    id="decline-{{ $d->id }}" hidden style="margin-top:8px">
                @csrf
                <input type="hidden" name="answer" value="decline">
                <input class="fi" type="text" name="decline_reason" maxlength="1000"
                       placeholder="Reason (optional)">
                <button type="submit" class="btn btn-ghost" style="margin-top:6px">Confirm</button>
              </form>
            @elseif($d->isActive())
              <form method="post" action="{{ route('delegation.revoke', $d) }}"
                    onsubmit="return confirm('End this cover now?')">
                @csrf @method('delete')
                <button type="submit" class="btn btn-ghost">Hand back</button>
              </form>
            @else
              &mdash;
            @endif
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div>
@endif

@if($office)
  <h3 class="sec-head">Your leave</h3>

  @if($given->isEmpty())
    <div class="empty">
      <b>No leave recorded</b>
      <span>Request cover so work reaching your stage does not wait.</span>
    </div>
  @else
  <div class="tbl-wrap">
    <table>
      <thead>
        <tr><th>Covered by</th><th>Period</th><th>Reason</th><th>Status</th><th></th></tr>
      </thead>
      <tbody>
        @foreach($given as $d)
          <tr>
            <td>
              <strong>{{ $d->delegate?->name ?? '—' }}</strong>
              <div class="mini">as {{ $d->office }}</div>
            </td>
            <td style="white-space:nowrap">
              {{ $d->starts_on->format('j M Y') }}
              <div class="mini">to {{ $d->ends_on->format('j M Y') }}</div>
            </td>
            <td>
              {{ $d->reason ?: '—' }}
              @if($d->decline_reason)
                <div class="mini">Declined: {{ $d->decline_reason }}</div>
              @endif
            </td>
            <td><span class="pill {{ $d->isActive() ? 'good' : 'weak' }}">{{ $d->state() }}</span></td>
            <td style="white-space:nowrap">
              @if($d->status === \App\Models\RoleDelegation::REQUESTED)
                <form method="post" action="{{ route('delegation.revoke', $d) }}"
                      onsubmit="return confirm('Withdraw this request?')">
                  @csrf @method('delete')
                  <button type="submit" class="btn btn-ghost">Withdraw</button>
                </form>
              @elseif($d->isActive() || $d->isScheduled())
                <form method="post" action="{{ route('delegation.revoke', $d) }}"
                      onsubmit="return confirm('End this cover? {{ $d->delegate?->name }} stops acting immediately.')">
                  @csrf @method('delete')
                  <button type="submit" class="btn btn-ghost">End</button>
                </form>
              @else
                &mdash;
              @endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
  @endif
@endif

@endsection
