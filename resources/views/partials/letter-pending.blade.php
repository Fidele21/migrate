{{--
  A letter the unit has not written yet.

  Every letter the platform serves comes from one of three places: an
  approved .docx the unit supplied, the unit's own wording transcribed
  clause by clause, or a file an officer imported. This letter has none of
  them - its inspection type has no approved form for this letter type, and
  nobody has transcribed one.

  It used to be written out from the general standard clauses anyway, so
  that an officer was never left with nothing. That was the wrong trade.
  The clauses are a fire-safety enforcement notice in substance, and
  standing them in for a road-corridor closure order or a desk-review fine
  produced a letter on City stationery, over the Chief Inspector's name,
  whose wording nobody at the unit had ever approved or even read.

  So nothing is served. The screen says what is missing and who has to
  supply it, and the export refuses in the same words.

  $body   - the array from LetterBody::for(), for the names in it
  $letter - the letter itself
--}}

<div class="note pending-note">
  <strong>Pending &mdash; no approved wording yet</strong>

  <p>
    The Inspection Unit has not supplied an approved form for a
    <strong>{{ $body['letter_name'] }}</strong> on
    <strong>{{ $body['inspection_type'] }}</strong>, and there is no
    transcribed wording for it either. This letter therefore cannot be
    produced: there is nothing to show here, and the Word export will
    refuse.
  </p>

  <p class="pending-why">
    Nothing is written in its place on purpose. The platform could fall back
    on its standard clauses, but those are an enforcement notice about fire
    safety &mdash; serving them as this letter would put wording on City
    stationery, over the Chief Inspector's name, that nobody at the unit has
    approved.
  </p>

  <p>
    <strong>What unblocks it:</strong> the unit supplies the approved .docx
    for this pairing and an administrator places it in
    <code>storage/app/templates/</code>. Until then, an officer who has to
    send this letter can write it in Word and
    @if($letter->isEditable() && auth()->user()->can('update', $letter))
      import it below &mdash; it travels the same approval chain, and the
      reviewers are told the wording is yours.
    @else
      import it, which travels the same approval chain with the reviewers
      told the wording is the officer's.
    @endif
  </p>

  <p class="pending-link no-print">
    <a href="{{ route('letter.templates') }}">See which letters every inspection type is still waiting for</a>
  </p>
</div>

@push('styles')
<style>
  .pending-note{border-left-color:var(--warning);background:#FFF8E1}
  .pending-note strong:first-child{color:#8D6E63}
  .pending-note p{font-size:14px;font-weight:400;margin:10px 0 0;line-height:1.65}
  .pending-note .pending-why{color:var(--tertiary);font-size:13px}
  .pending-note code{font-size:12.5px}
  .pending-link{margin-top:14px}
</style>
@endpush
