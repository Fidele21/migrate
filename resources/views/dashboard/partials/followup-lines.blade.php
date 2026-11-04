{{-- A column of criteria, under headings that say what happened to
     them.

     Both of the follow-up lists' sentence columns are drawn from here:
     "Change made" - what the revisit moved - and "Rest to comply" -
     what is still failing. They are two questions with two answers and
     one shape, so one partial draws them.

     Each group is introduced by a line that states what happened -
     "Put right - 3 now pass", "Still to comply - 4 criteria" - and the
     criteria follow underneath. An arrow alone did not do that: it
     left the reader to work out that up meant the item now passes, and
     a reader who has to work something out will get it wrong
     eventually.

     Three criteria to a group at most. A building with eleven of them
     is a cell nobody can read; the rest are counted here and named in
     the tooltip, and the exported file carries all of them.

     The lines themselves are built in DashboardController - see
     changeLines() and outstandingLines() - so this cell and the
     exported PDF and Word document cannot come to describe the same
     building differently.

     Expects: $lines. --}}
@php
  $shown   = 3;
  $drawn   = [];
  $rest    = [];
  $inGroup = 0;

  foreach ($lines as $line) {
      if ($line['kind'] !== 'item') {
          /* A caption opens a new group, so the count starts again. */
          $inGroup = 0;
          $drawn[] = $line;
          continue;
      }

      if (++$inGroup > $shown) {
          $rest[] = $line['text'];
          continue;
      }

      $drawn[] = $line;
  }

  /* Green where something is right, red where it is not - the same
     two the movement pill beside them uses. */
  $skin = ['good' => 'fixed', 'bad' => 'lapsed', 'warn' => 'chg-warn'];
@endphp

@foreach($drawn as $line)
  @if($line['kind'] === 'caption')
    <span class="chg-cap {{ $skin[$line['tone']] ?? 'lapsed' }}">{{ $line['text'] }}</span>
  @elseif($line['kind'] === 'note')
    <span class="chg-none {{ $line['tone'] === 'warn' ? 'chg-warn' : '' }}{{ $line['tone'] === 'good' ? ' chg-clear' : '' }}"
          title="{{ $line['text'] }}">{{ $line['text'] }}</span>
  @else
    <span class="chg {{ $skin[$line['tone']] ?? 'lapsed' }}"
          title="{{ $line['text'] }}">{{ $line['text'] }}</span>
  @endif
@endforeach

@if($rest)
  <span class="chg-more" title="{{ implode(' · ', $rest) }}">
    and {{ count($rest) }} more
  </span>
@endif
