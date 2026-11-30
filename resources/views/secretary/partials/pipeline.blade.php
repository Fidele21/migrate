{{--
  The registry's five stages as one strip.

  An arrow between each reads as "then", so the order the work actually
  happens in is on the page rather than something the Secretary has to
  already know. Every step is a link to its own queue, which is what
  makes this navigation and not decoration - the dashboard's figures and
  the registry's tabs are the same control, so a number is somewhere to
  go rather than only something to read.

  Expects $stages and $counts. Optionally $current, the stage being read
  (the registry marks one; the dashboard marks none), and $carry, filters
  to keep on each link.

  The CSS is in layouts/app.blade.php, not here - two screens share this,
  and the strip looked different on each while each kept its own copy.
--}}
@php
  $carry   = $carry ?? [];
  $current = $current ?? null;
@endphp
<nav class="flow" aria-label="Registry stages">
  @foreach($stages as $key => $label)
    @php $n = $counts[$key] ?? 0; @endphp
    @if(! $loop->first)<span class="flow-arrow" aria-hidden="true">&rsaquo;</span>@endif
    <a href="{{ route('secretary.desk', $carry + ['stage' => $key]) }}"
       class="flow-step {{ $key === $current ? 'on' : '' }} {{ $key === 'issued' ? 'done' : ($n ? 'due' : '') }}"
       @if($key === $current) aria-current="page" @endif
       id="flow-{{ $key }}">
      <b id="count-{{ $key }}">{{ $n }}</b><span>{{ $label }}</span>
    </a>
  @endforeach
</nav>
