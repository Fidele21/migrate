@extends('layouts.app')
@section('title', 'Invite the premises owner')

@section('content')

{{--
  Inviting a premises owner to answer an inspection.

  The form is short on purpose - an address, who they are, and how long -
  because the decisions that matter are the two the officer has to actually
  think about: whether this address is the right one, and whether the
  period is fair for what is being asked. Everything else is settled by
  config or by the inspection.

  It shows how many requirements the owner will be asked to work through,
  above the period field, so that an officer about to give three days for
  a seventy-item checklist can see that is what they are doing before they
  do it. The owner answers the whole checklist, not only what failed - a
  compliance mark has no denominator otherwise.
--}}

<div class="page-head">
  <div>
    <div class="crumb">
      Inspections &middot; {{ $inspection->typeName() }} &middot; Owner response
    </div>
    <h2>Invite the premises owner to respond</h2>
    <p>
      The owner receives a single-purpose link to this inspection and this premises alone.
      They do not get an account, and they cannot change anything you or your team recorded.
    </p>
  </div>
  <div class="head-actions">
    <a href="{{ route('inspection.show', $inspection->id) }}" class="btn btn-secondary">
      Back to the inspection
    </a>
  </div>
</div>

<div class="stats">
  <div class="stat"><b>{{ $workload['requirements'] }}</b><span>Requirements to answer</span></div>
  <div class="stat y"><b>{{ $workload['failures'] }}</b><span>Not met at the visit</span></div>
  <div class="stat t"><b>{{ $workload['faults'] }}</b><span>Faults recorded</span></div>
  <div class="stat"><b>{{ $existing->count() }}</b><span>Invitations so far</span></div>
</div>

<section>
  <h3>{{ $entity?->fullName() ?: 'Premises not named' }}</h3>
  <div class="desc">
    @if($entity?->upi)Parcel {{ $entity->upi }} &middot; @endif
    {{ collect([$entity?->cell, $entity?->sector, $entity?->district])
        ->filter()->implode(', ') ?: 'Location not recorded' }}
    &middot; inspected {{ $inspection->inspection_date?->format('j F Y') }}
  </div>

  @if($workload['requirements'] === 0 && $workload['faults'] === 0)
    <div class="flash warn">
      <strong>Nothing to answer</strong>
      This inspection has no checklist attached and no faults recorded. An owner invited to
      respond would be shown an empty form and asked only for a statement. That may be what
      you intend &mdash; but check you are on the right inspection first.
    </div>
  @endif

  <form method="POST" action="{{ route('owner.invite.store', $inspection->id) }}">
    @csrf

    <div style="display:grid;gap:18px;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));
                max-width:860px">

      <div>
        <label for="email" style="display:block;font-weight:600;font-size:13px;margin-bottom:6px">
          The owner&rsquo;s email address
        </label>
        <input type="email" name="email" id="email" required maxlength="180"
               value="{{ old('email', $entity?->email) }}"
               style="width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:6px;
                      font:inherit">
        <div class="desc" style="margin:6px 0 0;font-size:12.5px">
          @if($entity?->email)
            Taken from the premises record. Change it if the owner answers from another
            address &mdash; the code goes here and nowhere else.
          @else
            This premises has no address on record. Whatever you type here is where the
            invitation and the verification code will go.
          @endif
        </div>
        @error('email')<div class="desc" style="color:var(--danger);margin-top:5px">{{ $message }}</div>@enderror
      </div>

      <div>
        <label for="recipient_name" style="display:block;font-weight:600;font-size:13px;margin-bottom:6px">
          Who are they?
        </label>
        <input type="text" name="recipient_name" id="recipient_name" maxlength="160"
               value="{{ old('recipient_name', $entity?->owner) }}"
               placeholder="Their name"
               style="width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:6px;
                      font:inherit">
        <select name="recipient_role" style="width:100%;padding:10px 12px;margin-top:8px;
                border:1px solid var(--line);border-radius:6px;font:inherit">
          <option value="">Not stated</option>
          @foreach(['Owner', 'Property manager', 'Authorised representative'] as $role)
            <option value="{{ $role }}" @selected(old('recipient_role') === $role)>{{ $role }}</option>
          @endforeach
        </select>
        <div class="desc" style="margin:6px 0 0;font-size:12.5px">
          A property manager or a representative acting for the owner is ordinary. Recording
          which tells whoever reviews the response who actually answered.
        </div>
      </div>

      <div>
        <label for="days" style="display:block;font-weight:600;font-size:13px;margin-bottom:6px">
          How long do they have?
        </label>
        <div style="display:flex;gap:8px;align-items:center">
          <input type="number" name="days" id="days" required
                 min="{{ config('owner_portal.response_days.minimum') }}"
                 max="{{ config('owner_portal.response_days.maximum') }}"
                 value="{{ old('days', $defaultDays) }}"
                 style="width:110px;padding:10px 12px;border:1px solid var(--line);
                        border-radius:6px;font:inherit">
          <span class="desc" style="margin:0">days from today</span>
        </div>
        <div class="desc" style="margin:6px 0 0;font-size:12.5px">
          Between {{ config('owner_portal.response_days.minimum') }} and
          {{ config('owner_portal.response_days.maximum') }} days.
          @if($workload['requirements'] > 20)
            <b>The owner will work through {{ $workload['requirements'] }} requirements</b>
            &mdash; consider whether the period is enough for a business to check each one.
          @endif
          The link stays readable for {{ config('owner_portal.grace_days') }} days after
          the deadline, but stops accepting anything on the day itself.
        </div>
        @error('days')<div class="desc" style="color:var(--danger);margin-top:5px">{{ $message }}</div>@enderror
      </div>
    </div>

    <div class="flash warn" style="margin-top:22px;max-width:860px">
      <strong>What the owner will be able to do</strong>
      Work down this inspection's own checklist, answering Yes, No or N/A against each
      requirement exactly as you would on a follow-up visit, with your answers from the
      visit shown beside theirs. Answer any fault recorded. Write a covering statement.
      Submit once.
      @if($scored)
        They will see a compliance mark calculated from their own answers, labelled
        throughout as their self-assessment and shown beside the City's mark from the
        inspection.
      @else
        This category is not scored, so no mark is shown &mdash; they answer the checklist
        and nothing is calculated from it.
      @endif
      <br><br>
      They upload nothing: evidence of the state of a premises stays yours to record. They
      cannot alter a requirement, a score, an observation, a decision or an amount. And
      <b>submitting does not record a visit</b> &mdash; it is their account of themselves,
      which you then verify.
    </div>

    <div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap">
      <button type="submit" class="btn btn-primary">Send the invitation</button>
      <a href="{{ route('inspection.show', $inspection->id) }}" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>

@if($existing->isNotEmpty())
  <section>
    <h3>Invitations already issued on this inspection</h3>
    <div class="desc">Only one can be open at a time.</div>

    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>Sent to</th><th>Issued</th><th>Due</th><th>Status</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($existing as $past)
            <tr>
              <td>
                {{ $past->email }}
                @if($past->recipient_name)
                  <div class="desc" style="margin:0;font-size:12.5px">{{ $past->recipient_name }}</div>
                @endif
              </td>
              <td>
                {{ $past->created_at->timezone(\App\Support\Kigali::ZONE)->format('j M Y') }}
                <div class="desc" style="margin:0;font-size:12.5px">
                  by {{ $past->createdBy?->name ?? 'an officer no longer on the platform' }}
                </div>
              </td>
              <td>{{ $past->deadlineLabel() }}</td>
              <td><span class="pill {{ $past->statusTone() }}">{{ $past->statusLabel() }}</span></td>
              <td>
                <a href="{{ route('owner.review', $past->id) }}" class="btn btn-ghost btn-sm">Open</a>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </section>
@endif

@endsection
