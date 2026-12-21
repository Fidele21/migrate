@extends('layouts.app')
@section('title', 'Owner response')

@section('content')

{{--
  Reading what the premises owner sent back.

  The shape of the screen is the argument it makes. For each requirement:
  what the inspector answered on the visit, then what the owner answers
  now, then the officer's decision on that answer. Three columns of
  meaning, in that order - this is what we found, this is what they say
  about it, this is what we make of what they say.

  THE TWO MARKS SIT AT THE TOP, SIDE BY SIDE. The City's from the visit,
  and the owner's own self-assessment. The gap between them is the single
  most useful figure on the page: a premises that scored 62% and now marks
  itself 97% has made a claim an inspector can go and test, and the size
  of that claim is what decides whether the visit is urgent.

  DECIDING A RESPONSE IS NOT CHANGING A FINDING, and this screen says so
  more than once. Accepting an answer does not make the premises
  compliant; rejecting one does not make it worse; and the owner's mark
  never becomes the inspection's. Where the evidence means the official
  finding should change, the link to the inspection is right there, and
  that change is made where it carries a reason and reaches the report.

  AND NOTHING HERE IS A VISIT. The owner's answers are their account of
  themselves. A follow-up visit is still a visit, recorded by an inspector
  on the inspection form, and this screen is what an officer reads before
  going on one.
--}}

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
      @can('inspection.followup')
        {{-- The visit this screen exists to prepare. The owner's answers
             are a claim; a follow-up is the City going to look. Offered
             here so an officer who has just read "all put right" can act
             on it without hunting for the Inspect menu. --}}
        <a href="{{ route('inspection.followup', ['code' => $inspection->type_code, 'entity' => $inspection->entity_id]) }}"
           class="btn btn-primary">Record a follow-up visit</a>
      @endcan
    @endif
    <a href="{{ route('owner.invitations') }}" class="btn btn-ghost">All responses</a>
  </div>
</div>

<div class="stats">
  <div class="stat {{ $invitation->isSubmitted() ? '' : 'y' }}">
    <b style="font-size:16px">{{ $invitation->statusLabel() }}</b>
    <span>Status</span>
  </div>
  <div class="stat"><b>{{ $progress['answered'] }}/{{ $progress['total'] }}</b><span>Answered</span></div>
  <div class="stat y"><b>{{ $undecided }}</b><span>Awaiting your decision</span></div>
</div>

{{-- ---------------------------------------------------------------
     The two marks
     --------------------------------------------------------------- --}}
@if($assessment)
  @php $official = $assessment['official']; @endphp
  <section>
    <h3>Compliance marks</h3>
    <div class="desc">
      The City&rsquo;s figure from the visit, and what the owner&rsquo;s own answers come
      to. The second is a self-assessment and is never the official mark &mdash; it is a
      claim, calculated the same way so the two can be compared.
    </div>

    <div style="display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(230px,1fr))">
      <div style="border:1px solid var(--line);border-radius:9px;padding:16px 18px;
                  background:var(--canvas)">
        <div class="desc" style="margin:0;font-size:11.5px;text-transform:uppercase;
                                 letter-spacing:.06em;font-weight:700">
          Official, at the inspection
        </div>
        @if($official)
          <div style="font-size:28px;font-weight:800;margin-top:5px">
            {{ rtrim(rtrim(number_format($official['percentage'], 2), '0'), '.') }}%
          </div>
          <span class="pill {{ $official['band']['tone'] === 'good' ? 'good'
                              : ($official['band']['tone'] === 'fair' ? 'fair' : 'weak') }}">
            {{ $official['band']['label'] }}
          </span>
        @else
          <div class="desc" style="margin-top:8px">No mark recorded.</div>
        @endif
      </div>

      <div style="border:2px solid {{ $assessment['band']['colour'] }};border-radius:9px;
                  padding:16px 18px">
        <div class="desc" style="margin:0;font-size:11.5px;text-transform:uppercase;
                                 letter-spacing:.06em;font-weight:700">
          The owner&rsquo;s self-assessment
        </div>
        <div style="font-size:28px;font-weight:800;margin-top:5px;
                    color:{{ $assessment['band']['colour'] }}">
          {{ rtrim(rtrim(number_format($assessment['percentage'], 2), '0'), '.') }}%
        </div>
        <span class="pill {{ $assessment['band']['tone'] === 'good' ? 'good'
                            : ($assessment['band']['tone'] === 'fair' ? 'fair' : 'weak') }}">
          {{ $assessment['band']['label'] }}
        </span>
        <div class="desc" style="margin:7px 0 0;font-size:12.5px">
          on {{ $assessment['answered'] }} of {{ $assessment['total'] }}
          {{ \Illuminate\Support\Str::plural('requirement', $assessment['total']) }}
        </div>
      </div>

      @if($official)
        @php $gap = round($assessment['percentage'] - $official['percentage'], 2); @endphp
        <div style="border:1px solid var(--line);border-radius:9px;padding:16px 18px">
          <div class="desc" style="margin:0;font-size:11.5px;text-transform:uppercase;
                                   letter-spacing:.06em;font-weight:700">
            The claim being made
          </div>
          <div style="font-size:28px;font-weight:800;margin-top:5px">
            {{ $gap > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format($gap, 2), '0'), '.') }}
            <span style="font-size:16px;font-weight:600">points</span>
          </div>
          <div class="desc" style="margin:5px 0 0;font-size:12.5px">
            @if($gap > 20)
              A large improvement is being claimed. Worth verifying on a visit.
            @elseif($gap > 0)
              The owner says the premises has improved since the visit.
            @elseif($gap < 0)
              The owner marks the premises lower than the inspection did.
            @else
              The owner agrees with the inspection&rsquo;s own mark.
            @endif
          </div>
        </div>
      @endif
    </div>
  </section>
@endif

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
     The checklist, requirement by requirement
     --------------------------------------------------------------- --}}
@if($checklist->isNotEmpty())
  <section>
    <h3>The checklist, as the owner answered it</h3>
    <div class="desc">
      Your team&rsquo;s answer from the visit, then the owner&rsquo;s own. Deciding an answer
      here does not change the inspection: if a finding itself should change, change it on
      the inspection, where it carries a reason and reaches the report.
    </div>

    @foreach($checklist as $section)
      <h4 style="margin:20px 0 10px;font-size:13px;text-transform:uppercase;
                 letter-spacing:.06em;color:var(--body-text)">
        @if($section['number']){{ $section['number'] }}. @endif{{ $section['title'] }}
      </h4>

      <div class="tbl-wrap">
        <table>
          <thead>
            <tr>
              <th style="width:38%">Requirement</th>
              <th>At the inspection</th>
              <th>The owner says</th>
              <th>Your decision</th>
            </tr>
          </thead>
          <tbody>
            @foreach($section['items'] as $item)
              @php
                $response = $answers->get($item['subject_type'] . ':' . $item['subject_id']);
              @endphp
              <tr>
                <td>
                  @if($item['reference'])
                    <span class="desc" style="margin:0">{{ $item['reference'] }}</span>
                  @endif
                  {{ $item['requirement'] }}
                  @if($item['prohibition'])
                    <div class="desc" style="margin:0;font-size:12px">Prohibited &mdash; No complies</div>
                  @endif
                </td>

                <td>
                  <span class="pill {{ $item['was_failure'] ? 'weak' : 'good' }}">
                    {{ $item['official_verdict'] ?: '—' }}
                  </span>
                  @if($item['official_note'])
                    <div class="desc" style="margin:4px 0 0;font-size:12.5px">
                      {{ $item['official_note'] }}
                    </div>
                  @endif
                </td>

                <td>
                  @if($response && $response->status !== null)
                    <span class="pill {{ $response->verdictTone() === 'good' ? 'good'
                                        : ($response->verdictTone() === 'weak' ? 'weak' : 'na') }}">
                      {{ $response->verdict() }}
                    </span>
                    @if($response->explanation)
                      <div class="desc" style="margin:4px 0 0;font-size:12.5px">
                        {{ $response->explanation }}
                      </div>
                    @endif
                  @else
                    <span class="pill na">Not answered</span>
                  @endif
                </td>

                <td>
                  @include('owner.partials.decision', [
                    'invitation' => $invitation,
                    'response'   => $response,
                  ])
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endforeach
  </section>
@endif

{{-- ---------------------------------------------------------------
     Faults
     --------------------------------------------------------------- --}}
@if($faults->isNotEmpty())
  <section>
    <h3>Faults recorded, and what the owner says</h3>
    <div class="desc">
      Contraventions from the visit. These carry no mark and are not part of the
      self-assessment above.
    </div>

    @foreach($faults as $fault)
      @php
        $response = $answers->get($fault['subject_type'] . ':' . $fault['subject_id']);
      @endphp

      <div style="border:1px solid var(--line);border-radius:9px;margin-bottom:16px;overflow:hidden">
        <div style="background:var(--canvas);padding:14px 18px;border-bottom:1px solid var(--line)">
          <div class="desc" style="margin:0;font-size:11.5px;text-transform:uppercase;
                                   letter-spacing:.06em;font-weight:700">
            Fault @if($fault['reference']) &middot; {{ $fault['reference'] }} @endif
          </div>
          <div style="font-size:15px;font-weight:600;margin-top:3px">{{ $fault['requirement'] }}</div>
          @if($fault['observation'])
            <div class="desc" style="margin:6px 0 0">{{ $fault['observation'] }}</div>
          @endif
          @if($fault['amount'])
            <div class="desc" style="margin:4px 0 0">Penalty: {{ $fault['amount'] }}</div>
          @endif
        </div>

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
          @endif

          <div style="margin-top:12px">
            @include('owner.partials.decision', [
              'invitation' => $invitation,
              'response'   => $response,
            ])
          </div>
        </div>
      </div>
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
