@extends('layouts.app')
@section('title', 'Premises owner responses')

@section('content')

{{--
  Every owner invitation this officer may see.

  Narrowed by the same scope the inspection lists use, in the controller,
  so a Director of Inspection sees their own district and an inspector
  sees the visits they conducted.

  The status shown is OwnerInvitation::currentStatus(), which asks the
  clock rather than reading the stored column - so an invitation whose
  deadline passed last night reads as expired here whether or not the
  scheduler has run since. A list that depends on a cron job to tell the
  truth is a list that will be acted upon wrongly on the morning the cron
  job is broken.
--}}

<div class="page-head">
  <div>
    <div class="crumb">Enforcement &middot; Premises owner portal</div>
    <h2>Owner responses</h2>
    <p>
      Premises owners invited to answer an inspection, and what has come back. An owner's
      response never changes an inspection &mdash; it is read, decided on, and any change to
      the official finding is made on the inspection itself.
    </p>
  </div>
</div>

<div class="stats">
  <div class="stat y"><b>{{ $awaiting }}</b><span>Waiting on your review</span></div>
  <div class="stat"><b>{{ $invitations->total() }}</b><span>Invitations in scope</span></div>
</div>

<section>
  <h3>Invitations</h3>
  <div class="desc">
    <a href="{{ route('owner.invitations') }}"
       class="btn btn-sm {{ $show === 'all' ? 'btn-primary' : 'btn-ghost' }}">All</a>
    <a href="{{ route('owner.invitations', ['show' => 'open']) }}"
       class="btn btn-sm {{ $show === 'open' ? 'btn-primary' : 'btn-ghost' }}">Still open</a>
    <a href="{{ route('owner.invitations', ['show' => 'to-review']) }}"
       class="btn btn-sm {{ $show === 'to-review' ? 'btn-primary' : 'btn-ghost' }}">To review</a>
  </div>

  @if($invitations->isEmpty())
    <div class="flash">
      <strong>Nothing here</strong>
      @if($show === 'to-review')
        No submitted response is waiting on a decision.
      @elseif($show === 'open')
        No invitation is currently open for a response.
      @else
        No premises owner has been invited to respond to an inspection in your scope yet.
        An invitation is issued from the inspection itself.
      @endif
    </div>
  @else
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>Premises</th>
            <th>Invited</th>
            <th>Due</th>
            <th>Status</th>
            <th>Answers</th>
            <th>Files</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($invitations as $invitation)
            <tr>
              <td>
                <b>{{ $invitation->entity?->fullName() ?: 'Premises not named' }}</b>
                <div class="desc" style="margin:0;font-size:12.5px">
                  {{ $invitation->inspection?->typeName() }} &middot;
                  inspected {{ $invitation->inspection?->inspection_date?->format('j M Y') ?: '—' }}
                </div>
              </td>
              <td>
                {{ $invitation->email }}
                <div class="desc" style="margin:0;font-size:12.5px">
                  {{ $invitation->created_at->timezone(\App\Support\Kigali::ZONE)->format('j M Y') }}
                  by {{ $invitation->createdBy?->name ?? '—' }}
                </div>
              </td>
              <td>
                {{ $invitation->deadlineLabel() }}
                @if($invitation->hasOpenExtensionRequest())
                  <div class="desc" style="margin:0;font-size:12.5px;color:var(--warning)">
                    More time requested
                  </div>
                @endif
              </td>
              <td>
                <span class="pill {{ $invitation->statusTone() }}">{{ $invitation->statusLabel() }}</span>
              </td>
              <td>{{ $invitation->responses_count }}</td>
              <td>{{ $invitation->evidence_count }}</td>
              <td>
                <a href="{{ route('owner.review', $invitation->id) }}" class="btn btn-ghost btn-sm">
                  {{ $invitation->isSubmitted() ? 'Review' : 'Open' }}
                </a>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    {{ $invitations->links() }}
  @endif
</section>

@endsection
