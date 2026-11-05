{{-- A column of findings, under headings that say what happened to
     them.

     Both of the follow-up lists' sentence columns are drawn from here:
     "Change made" - what the revisit moved - and "Rest to comply" -
     what is still failing. They are two questions with two answers and
     one shape, so one partial draws them.

     Each group is introduced by a line that states what happened -
     "Put right - 3 now pass", "Still to comply - 4 criteria" - and the
     findings follow underneath, numbered. An arrow alone did not do
     that: it left the reader to work out that up meant the item now
     passes, and a reader who has to work something out will get it
     wrong eventually.

     Every one of them is shown. They were capped at three with the
     rest behind a tooltip, and a tooltip is not somewhere an officer
     can read a list of outstanding work off - half the point of the
     column is knowing how much is left.

     The lines themselves are built in DashboardController - see
     changeLines() and outstandingLines(), and App\Support\Finding for
     how a checklist question becomes a finding - so this cell and the
     exported PDF and Word document cannot come to describe the same
     building differently.

     Expects: $lines. --}}
@php
  /* Green where something is right, red where it is not - the same
     two the movement pill beside them uses. */
  $skin = ['good' => 'fixed', 'bad' => 'lapsed', 'warn' => 'chg-warn'];
@endphp

@foreach($lines as $line)
  @if($line['kind'] === 'caption')
    <span class="chg-cap {{ $skin[$line['tone']] ?? 'lapsed' }}">{{ $line['text'] }}</span>
  @elseif($line['kind'] === 'note')
    <span class="chg-none {{ $line['tone'] === 'warn' ? 'chg-warn' : '' }}{{ $line['tone'] === 'good' ? ' chg-clear' : '' }}"
          title="{{ $line['text'] }}">{{ $line['text'] }}</span>
  @else
    {{-- Wrapped rather than clipped: a numbered list of work to do is
         read, not glanced at, and a finding cut off at the column
         edge is a finding nobody can act on. --}}
    <span class="chg {{ $skin[$line['tone']] ?? 'lapsed' }}">{{ $line['text'] }}</span>
  @endif
@endforeach
