@php
  /* A type may be gated on a permission of its own - the road register is,
     on road.manage - and a link that can only answer 403 is worse than no
     link at all, so it is left out for anyone who does not hold it. A type
     with no permission named is offered to everybody the group is. */
  $types = collect($group['types'])
      ->reject(fn ($t) => isset($t['permission']) && ! auth()->user()->can($t['permission']));

  /* Open on the type in view (?type=, or a /type/{code} page) and also on
     a type standing on a screen of its own, which no ?type= names. */
  $open = array_key_exists($activeType ?? '', $group['types'])
      || $types->contains($onScreen);
@endphp
@if($types->isNotEmpty())
<details class="nav-group" {{ $open ? 'open' : '' }}>
  <summary>{{ $group['label'] }}</summary>
  <div class="nav-body">
    @foreach($types as $code => $t)
      {{-- Three kinds of destination, in order of precedence:

           A type carrying 'screen' opens that screen. The road register is
           recorded rather than scored, so there is no type dashboard for it
           to open and no compliance figure for one to show - it is its own
           page, and stays live => false so it never enters liveTypes().

           A live type opens the dashboard that already knows how to read
           ?type= - the executive one for the oversight roles, the inspector
           one for the roles that reach their own field work instead.

           Anything else opens InspectionTypeController's standalone page.
           See DashboardController::executiveScope(), which only recognises
           a code still in liveTypes(), so a type not yet built keeps
           opening its own "coming soon" page here rather than being
           silently dropped there. --}}
      @php
        $screen = $t['screen'] ?? null;
      @endphp
      <a class="nav-link {{ $screen || $t['live'] ? '' : 'planned' }} {{ ($screen ? $onScreen($t) : $activeType === $code) ? 'active' : '' }}"
         href="{{ $screen ? route($screen) : ($t['live'] ? route('dashboard', ['type' => $code]) : route('type.show', $code)) }}">{{ $t['name'] }}</a>
    @endforeach
  </div>
</details>
@endif
