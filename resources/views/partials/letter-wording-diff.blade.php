{{--
  What the officer changed, against the wording the unit approved.

  partials/letter-cautions tells a reviewer that a letter carries the
  officer's own wording. This says what that wording does differently -
  which is the thing a reviewer is actually there to judge, and the one
  thing no screen showed them. A deadline cut from thirty days to fifteen
  reads identically to an untouched letter until the two are set against
  each other.

  Never printed. The letter that prints is the letter; this is scaffolding
  for the person approving it, and a struck "30" on served paper would be
  a worse fault than the one this screen exists to catch.

  $letter - the letter itself
--}}

@php
  $blocks = \App\Services\LetterWordingDiff::for($letter);
  $tally  = \App\Services\LetterWordingDiff::tally($letter);

  $summary = collect([
      $tally['changed'] ? $tally['changed'] . ' rewritten' : null,
      $tally['added']   ? $tally['added']   . ' added'     : null,
      $tally['removed'] ? $tally['removed'] . ' dropped'   : null,
  ])->filter()->join(', ');
@endphp

@if($blocks !== null)
<div class="wd no-print">

  <div class="wd-head">
    <div>
      <div class="wd-kicker">The officer&rsquo;s changes</div>
      <strong>
        @if($summary)
          {{ ucfirst($summary) }}
        @else
          Nothing differs from the approved wording
        @endif
      </strong>
      <div class="mini">
        Set against
        {{ \App\Services\LetterTemplates::hasFor($letter)
            ? 'the wording in the approved form'
            : 'the standard clauses for this letter' }}.
        Struck text was dropped; underlined text the officer wrote.
      </div>
    </div>
  </div>

  @if(! $summary)
    {{-- The letter holds its own wording that nonetheless reads as the
         default does - which happens when an administrator revises the
         form or the clauses to match what an officer had already written.
         letter/review does not reach this branch, since it offers the diff
         only where something differs; it is here so the partial is right
         wherever else it is included, rather than showing a wall of
         unchanged paragraphs and leaving the reader to work it out. --}}
    <p class="wd-none">
      This letter holds its own copy of the wording, but every paragraph now
      reads as the approved wording does. Nothing here needs checking against
      the form.
    </p>
  @else
    @foreach($blocks as $block)
      @if($block['state'] === \App\Services\LetterWordingDiff::SAME)
        <p class="wd-p wd-same">{{ $block['letter'] }}</p>

      @elseif($block['state'] === \App\Services\LetterWordingDiff::CHANGED)
        <p class="wd-p wd-edit">
          @foreach($block['words'] as $run)
            @if($run['state'] === \App\Services\LetterWordingDiff::SAME)
              {{ $run['text'] }}
            @elseif($run['state'] === \App\Services\LetterWordingDiff::REMOVED)
              <del>{{ $run['text'] }}</del>
            @else
              <ins>{{ $run['text'] }}</ins>
            @endif
          @endforeach
        </p>

      @elseif($block['state'] === \App\Services\LetterWordingDiff::ADDED)
        <p class="wd-p wd-add">
          <span class="wd-tag">Written by the officer</span>
          {{ $block['letter'] }}
        </p>

      @else
        <p class="wd-p wd-del">
          <span class="wd-tag">Dropped from the approved wording</span>
          <del>{{ $block['approved'] }}</del>
        </p>
      @endif
    @endforeach
  @endif

</div>
@endif

@push('styles')
<style>
  .wd-head{padding-bottom:12px;margin-bottom:18px;border-bottom:1px solid var(--border)}
  .wd-kicker{font-family:var(--f-head);font-size:11px;font-weight:600;
             letter-spacing:.5px;text-transform:uppercase;color:var(--tertiary)}
  .wd-head strong{display:block;margin:2px 0 4px;font-size:15px}
  .wd-none{font-size:13.5px;color:var(--tertiary);line-height:1.7;max-width:62ch}

  .wd-p{font-family:var(--f-body);font-size:14px;line-height:1.85;
        text-align:justify;margin:0 0 14px;padding:2px 0 2px 14px;
        border-left:3px solid transparent}

  /* An unchanged paragraph is context, not the finding: it is kept so the
     reviewer reads the letter in order, and set back so the eye goes to
     what moved. */
  .wd-same{color:var(--tertiary)}

  .wd-edit{border-left-color:var(--warning);color:var(--ink)}
  .wd-add{border-left-color:var(--success);color:var(--ink)}
  .wd-del{border-left-color:var(--danger);color:var(--tertiary)}

  .wd-p del{color:var(--danger);text-decoration:line-through;
            text-decoration-thickness:1.5px}
  .wd-p ins{color:var(--success);text-decoration:underline;
            text-decoration-thickness:1.5px;text-underline-offset:2px}

  .wd-tag{display:block;font-family:var(--f-head);font-size:10.5px;
          font-weight:600;letter-spacing:.5px;text-transform:uppercase;
          color:var(--tertiary);margin-bottom:3px}

  /* A button, because it moves the page rather than going anywhere; styled
     as the link it reads as. */
  .wd-jump{border:0;background:none;padding:0;font:inherit;color:var(--primary);
           font-weight:600;text-decoration:underline;cursor:pointer}
  .wd-jump:hover{color:var(--primary-dark)}
</style>
@endpush
