{{--
  Correcting a registry entry that is already standing.

  Shown against the letter itself rather than on a screen of its own,
  because a correction is only ever made while looking at the entry that
  is wrong. Folded shut by default: the ordinary case is a letter that
  needs no correcting, and an always-visible pair of forms for
  overwriting a reference that has already gone out is an invitation.

  It carries two things. The trail, which anybody who can read the
  registry sees - what the entry said before, who changed it, when, and
  why, and a link to the signed copy a replacement displaced. And the
  forms, which only an account holding letter.amend sees at all, and
  which the controller gates again regardless.

  Expects $l, the letter.
--}}
@php
  $bag      = 'letter' . $l->id;
  $failed   = $errors->hasBag($bag) ? $errors->getBag($bag) : null;
  $trail    = $l->amendments;
  $mayAmend = auth()->user()->can('letter.amend');
  $refYear  = ($l->referenced_at ?? $l->issued_at ?? $l->created_at)->format('y');
@endphp

@if($mayAmend || $trail->count())
  <details class="amend" @if($failed) open @endif>
    <summary>
      <span class="am-tag">Corrections</span>
      @if($trail->count())
        <span class="am-count">{{ $trail->count() }}
          {{ Str::plural('correction', $trail->count()) }} on record</span>
      @else
        <span class="am-none">None on this entry</span>
      @endif
    </summary>

    <div class="am-body">

      @if($failed)
        <p class="am-err">{{ $failed->first() }}</p>
      @endif

      @if($trail->count())
        <ol class="am-trail">
          @foreach($trail as $a)
            <li>
              <div class="am-head">
                <b>{{ $a->label() }}</b>
                <span class="am-when">
                  {{ $a->created_at->timezone(\App\Support\Kigali::ZONE)->format('j M Y, H:i') }}
                  &middot; {{ $a->actor?->name ?: 'a colleague no longer on the platform' }}
                  ({{ $a->actor_role }})
                </span>
              </div>
              <div class="am-delta">
                <span class="am-was">{{ $a->old_value ?: '—' }}</span>
                <span class="am-arrow">&rarr;</span>
                <span class="am-now">{{ $a->new_value ?: '—' }}</span>
              </div>
              <blockquote>{{ $a->reason }}</blockquote>
              @if($a->hasSupersededFile())
                <a href="{{ route('secretary.amendment.scan', $a) }}" target="_blank"
                   class="am-file">The copy this replaced &rsaquo;</a>
              @endif
            </li>
          @endforeach
        </ol>
      @endif

      @if($mayAmend)
        <div class="am-forms">

          @if(filled($l->reference_number))
            <form method="post" action="{{ route('secretary.reference.amend', $l) }}" class="am-form">
              @csrf
              @method('PUT')
              <h4>Correct the reference</h4>
              <p class="am-std">
                On record: <strong>{{ $l->reference_number }}</strong>.
                The year stays as it was taken from the book; only the number changes.
                Any fine that took its reference from this letter follows the correction.
              </p>
              <div class="am-ref">
                <input type="number" name="serial" required min="1" max="999999"
                       placeholder="{{ $l->serial ?: '8211' }}"
                       aria-label="Corrected registry number">
                <span class="am-fixed">/{{ config('letters.reference.registry_code') }}/{{ $refYear }}</span>
              </div>
              <label for="amr-{{ $l->id }}">Reason</label>
              <textarea id="amr-{{ $l->id }}" name="reason" rows="2" required
                        minlength="10" maxlength="500"
                        placeholder="Why the number on record is wrong, and where the corrected one comes from"></textarea>
              <button type="submit" class="btn btn-primary btn-sm">Record the correction</button>
            </form>
          @endif

          @if(filled($l->scan_path))
            <form method="post" action="{{ route('secretary.scan.replace', $l) }}"
                  enctype="multipart/form-data" class="am-form">
              @csrf
              @method('PUT')
              <h4>Replace the signed copy</h4>
              <p class="am-std">
                The copy on file now is kept, not deleted, and stays reachable from the
                trail above &mdash; it is what was served on the owner.
                PDF or photograph, up to 15&nbsp;MB.
              </p>
              <input type="file" name="scan" accept=".pdf,image/*" required>
              <label for="ams-{{ $l->id }}">Reason</label>
              <textarea id="ams-{{ $l->id }}" name="reason" rows="2" required
                        minlength="10" maxlength="500"
                        placeholder="What is wrong with the copy on file - wrong page, unreadable, missing the stamp"></textarea>
              <button type="submit" class="btn btn-primary btn-sm">Replace and record</button>
            </form>
          @endif

        </div>
      @endif

    </div>
  </details>
@endif
