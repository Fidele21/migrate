@extends('layouts.app')
@section('title', 'Owner response')

@section('content')

{{--
  Reading what the premises owner sent back.

  Each finding is shown as the City recorded it, then the owner's answer,
  then the officer's decision on that answer. Three voices, in that order,
  because the order is the argument: this is what we found, this is what
  they say about it, this is what we make of what they say.

  DECIDING A RESPONSE IS NOT CHANGING A FINDING, and this screen says so
  more than once. Accepting an answer does not make the premises compliant;
  rejecting one does not make it worse. Where the owner's evidence means
  the official finding should change, the link to the inspection is right
  there, and that change is made where it carries a reason and reaches the
  report.

  No evidence is rendered in the page. Files from outside the building are
  served as attachments with nosniff and never inline - see
  OwnerEvidenceController - so there is nothing to put in an <img>. The
  officer opens the file.
--}}

@php
  $tone = $invitation->statusTone();
@endphp

<div class="page-head">
  <div>
    <div class="crumb">
      Enforcement &middot; Owner responses &middot; {{ $inspection?->typeName() }}
    </div>
    <h2>{{ $invitation->entity?->fullName() ?: 'Premises not named' }}</h2>
    <p>
      Invited {{ $invitation->created_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y') }}
      by {{ $invitation->createdBy?->name ?? 'an officer no longer on the platform' }},
      to {{ $invitation->email }}
      @if($invitation->recipient_name)
        ({{ $invitation->recipient_name }}@if($invitation->recipient_role), {{ $invitation->recipient_role }}@endif)
      @endif.
    </p>
  </div>
  <div class="head-actions">
    @if($inspection)
      <a href="{{ route('inspection.show', $inspection->id) }}" class="btn btn-secondary">
        Open the inspection
      </a>
    @endif
    <a href="{{ route('owner.invitations') }}" class="btn btn-ghost">All responses</a>
  </div>
</div>

<div class="stats">
  <div class="stat {{ $invitation->isSubmitted() ? '' : 'y' }}">
    <b style="font-size:16px">{{ $invitation->statusLabel() }}</b>
    <span>Status</span>
  </div>
  <div class="stat"><b>{{ $progress['answered'] }}/{{ $progress['total'] }}</b><span>Findings answered</span></div>
  <div class="stat y"><b>{{ $undecided }}</b><span>Awaiting your decision</span></div>
  <div class="stat t"><b>{{ $invitation->evidence->count() }}</b><span>Files attached</span></div>
</div>

{{-- ---------------------------------------------------------------
     What the officer can still do about the invitation itself
     --------------------------------------------------------------- --}}
@if($invitation->hasOpenExtensionRequest() && $mayManage)
  <div class="flash warn">
    <strong>The owner has asked for more time</strong>
    {{ $invitation->extension_days }} additional days, requested
    {{ $invitation->extension_requested_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y') }}.
    <div style="margin-top:8px;font-style:italic">&ldquo;{{ $invitation->extension_reason }}&rdquo;</div>

    <form method="POST" action="{{ route('owner.invitation.extend', $invitation->id) }}"
          style="margin-top:14px;display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
      @csrf
      <div>
        <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">
          Days to grant
        </label>
        <input type="number" name="days" min="1"
               max="{{ config('owner_portal.extension.max_days', 30) }}"
               value="{{ $invitation->extension_days }}"
               style="width:90px;padding:8px 10px;border:1px solid var(--line);border-radius:6px;font:inherit">
      </div>
      <div style="flex:1 1 240px">
        <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">
          Note to keep with the decision
        </label>
        <input type="text" name="note" maxlength="300"
               style="width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:6px;font:inherit">
      </div>
      <button type="submit" name="outcome" value="granted" class="btn btn-success btn-sm">Grant</button>
      <button type="submit" name="outcome" value="refused" class="btn btn-secondary btn-sm">Refuse</button>
    </form>
    <div class="desc" style="margin:8px 0 0;font-size:12.5px">
      You may grant fewer days than were asked for. That is a grant, not a refusal, and the
      owner is shown the new date.
    </div>
  </div>
@endif

@if($invitation->isRevoked())
  <div class="flash bad">
    <strong>This invitation was withdrawn</strong>
    By {{ $invitation->revokedBy?->name ?? 'an officer' }} on
    {{ $invitation->revoked_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y') }}.
    Reason given: {{ $invitation->revoked_reason }}
  </div>
@endif

{{-- ---------------------------------------------------------------
     The covering statement
     --------------------------------------------------------------- --}}
@if($invitation->isSubmitted())
  <section>
    <h3>The owner&rsquo;s covering statement</h3>
    <div class="desc">
      Submitted
      {{ $invitation->submitted_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y, H:i') }}
      (Kigali time)
    </div>

    <div style="background:var(--canvas);border-left:3px solid var(--primary);padding:16px 18px;
                font-size:15px;line-height:1.7">
      {!! $overall?->explanation ? nl2br(e($overall->explanation)) : '<i>No statement.</i>' !!}
    </div>
  </section>
@else
  <div class="flash">
    <strong>Not yet submitted</strong>
    @if($invitation->mayAcceptWork())
      The owner has until {{ $invitation->deadlineLabel() }}. Anything shown below is a draft
      and may still change &mdash; responses cannot be decided until they are submitted.
    @else
      The response period closed on {{ $invitation->deadlineLabel() }} with nothing submitted.
      The findings stand as recorded.
    @endif
  </div>
@endif

{{-- ---------------------------------------------------------------
     Finding by finding
     --------------------------------------------------------------- --}}
<section>
  <h3>Findings and answers</h3>
  <div class="desc">
    The City&rsquo;s record, then what the owner says about it. Deciding an answer here does
    not change the inspection: if a finding itself should change, change it on the
    inspection, where it carries a reason and reaches the report.
  </div>

  @forelse($findings as $finding)
    @php
      $response = $finding['response'];
    @endphp

    <div style="border:1px solid var(--line);border-radius:9px;margin-bottom:16px;overflow:hidden">

      {{-- The City's record --}}
      <div style="background:var(--canvas);padding:14px 18px;border-bottom:1px solid var(--line)">
        <div style="display:flex;gap:10px;justify-content:space-between;align-items:flex-start;
                    flex-wrap:wrap">
          <div style="flex:1 1 320px">
            <div class="desc" style="margin:0;font-size:11.5px;text-transform:uppercase;
                                     letter-spacing:.06em;font-weight:700">
              {{ $finding['kind'] === 'fault' ? 'Fault' : 'Requirement' }}
              @if($finding['reference']) &middot; {{ $finding['reference'] }} @endif
            </div>
            <div style="font-size:15px;font-weight:600;margin-top:3px">{{ $finding['requirement'] }}</div>
            @if($finding['observation'])
              <div class="desc" style="margin:6px 0 0">
                Inspector&rsquo;s note: {{ $finding['observation'] }}
              </div>
            @endif
            @if($finding['amount'])
              <div class="desc" style="margin:4px 0 0">Penalty: {{ $finding['amount'] }}</div>
            @endif
          </div>
          <span class="pill weak">{{ $finding['verdict'] }}</span>
        </div>
      </div>

      {{-- The owner's answer --}}
      <div style="padding:16px 18px">
        @if(! $response || $response->compliance === null)
          <span class="pill na">Not answered by the owner</span>
        @else
          <span class="pill {{ $response->claimTone() }}">{{ $response->claimLabel() }}</span>

          @if($response->expected_by)
            <span class="desc" style="margin-left:8px">
              Expected complete by {{ $response->expected_by->format('j F Y') }}
            </span>
          @endif

          @if($response->explanation)
            <div style="margin-top:10px;font-size:14.5px;line-height:1.7">
              {!! nl2br(e($response->explanation)) !!}
            </div>
          @endif

          @if($response->evidence->isNotEmpty())
            <div style="margin-top:12px">
              <div class="desc" style="margin:0 0 6px;font-size:11.5px;text-transform:uppercase;
                                       letter-spacing:.06em;font-weight:700">
                Evidence attached to this finding
              </div>
              @foreach($response->evidence as $file)
                @include('owner.partials.evidence-link', ['file' => $file])
              @endforeach
            </div>
          @endif
        @endif

        {{-- The officer's decision --}}
        @if($response?->isDecided())
          {{-- The tone comes from the model's own table, so the three
               decisions read the same here as they do in the portal. --}}
          <div class="flash {{ $response->decisionTone() === 'good' ? 'ok' : 'warn' }}"
               style="margin:14px 0 0">
            <strong>{{ $response->decisionLabel() }}</strong>
            {{ $response->decision_note }}
            <div class="desc" style="margin:6px 0 0;font-size:12.5px">
              {{ $response->decidedBy?->name }},
              {{ $response->decided_at->timezone(\App\Support\Kigali::ZONE)->format('j M Y, H:i') }}
            </div>
          </div>
        @elseif($response && $invitation->isSubmitted())
          <form method="POST"
                action="{{ route('owner.response.decide', [$invitation->id, $response->id]) }}"
                style="margin-top:14px;padding-top:14px;border-top:1px dashed var(--line)">
            @csrf
            <label style="display:block;font-size:12px;font-weight:600;margin-bottom:5px">
              Your decision on this answer
            </label>
            <input type="text" name="note" maxlength="2000"
                   placeholder="Why — required when rejecting or asking for clarification"
                   style="width:100%;max-width:560px;padding:9px 11px;border:1px solid var(--line);
                          border-radius:6px;font:inherit;margin-bottom:10px">
            <div style="display:flex;gap:8px;flex-wrap:wrap">
              <button type="submit" name="decision" value="accepted"
                      class="btn btn-success btn-sm">Accept</button>
              <button type="submit" name="decision" value="rejected"
                      class="btn btn-secondary btn-sm">Reject</button>
              <button type="submit" name="decision" value="clarify"
                      class="btn btn-ghost btn-sm">Ask for clarification</button>
            </div>
          </form>
        @endif
      </div>
    </div>
  @empty
    <div class="flash">
      <strong>Nothing itemised</strong>
      This inspection recorded no failed requirements and no faults.
    </div>
  @endforelse
</section>

{{-- ---------------------------------------------------------------
     General attachments
     --------------------------------------------------------------- --}}
@if($general->isNotEmpty())
  <section>
    <h3>General attachments</h3>
    <div class="desc">
      Sent against the response as a whole rather than one finding.
    </div>
    @foreach($general as $file)
      @include('owner.partials.evidence-link', ['file' => $file])
    @endforeach
  </section>
@endif

{{-- ---------------------------------------------------------------
     Withdrawing it
     --------------------------------------------------------------- --}}
@if($mayManage && ! $invitation->isRevoked() && ! $invitation->isSubmitted())
  <section>
    <h3>Withdraw this invitation</h3>
    <div class="desc">
      The link stops working immediately, including for anyone who has the page open.
      A written reason is kept with your name against it.
    </div>

    <form method="POST" action="{{ route('owner.invitation.revoke', $invitation->id) }}"
          onsubmit="return confirm('Withdraw this invitation? The owner will lose access at once.')">
      @csrf
      <input type="text" name="reason" required minlength="10" maxlength="300"
             placeholder="Why this invitation is being withdrawn"
             style="width:100%;max-width:560px;padding:10px 12px;border:1px solid var(--line);
                    border-radius:6px;font:inherit">
      <div style="margin-top:12px">
        <button type="submit" class="btn btn-secondary">Withdraw the invitation</button>
      </div>
    </form>
  </section>
@endif

{{-- ---------------------------------------------------------------
     The audit trail
     --------------------------------------------------------------- --}}
<section>
  <h3>History</h3>
  <div class="desc">
    Every step, insert only, newest first. Failed verification attempts are kept as well as
    successful ones &mdash; a trail that only recorded what worked could not show that
    somebody was guessing.
  </div>

  <div class="tbl-wrap">
    <table>
      <thead>
        <tr><th>When</th><th>What happened</th><th>Who</th><th>From</th></tr>
      </thead>
      <tbody>
        @foreach($invitation->events as $event)
          <tr>
            <td style="white-space:nowrap">
              {{ $event->created_at->timezone(\App\Support\Kigali::ZONE)->format('j M Y, H:i') }}
            </td>
            <td>
              {{ $event->label() }}
              @if($event->detail)
                <div class="desc" style="margin:0;font-size:12px;word-break:break-word">
                  @foreach($event->detail as $field => $value)
                    @continue($value === null || $value === '')
                    <span style="margin-right:10px">
                      {{ str_replace('_', ' ', $field) }}:
                      {{ is_scalar($value) ? \Illuminate\Support\Str::limit((string) $value, 120) : json_encode($value) }}
                    </span>
                  @endforeach
                </div>
              @endif
            </td>
            <td>
              @if($event->actor_type === 'officer')
                {{ $event->actor?->name ?? 'An officer' }}
              @elseif($event->actor_type === 'owner')
                The premises owner
              @else
                The platform
              @endif
            </td>
            <td class="desc" style="margin:0;font-size:12px">{{ $event->ip_address ?: '—' }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>

@endsection
