@php $open = array_key_exists($activeType ?? '', $group['types']); @endphp
<details class="nav-group" {{ $open ? 'open' : '' }}>
  <summary>{{ $group['label'] }}</summary>
  <div class="nav-body">
    @foreach($group['types'] as $code => $t)
      {{-- A live type opens the dashboard that already knows how to
           read ?type= - the executive one for the oversight roles,
           the inspector one for the roles that reach their own field
           work instead - rather than InspectionTypeController's
           standalone page. See DashboardController::executiveScope(),
           which only recognises a code still in liveTypes(), so a
           type not yet built keeps opening its own "coming soon"
           page here instead of being silently dropped there. --}}
      <a class="nav-link {{ $t['live'] ? '' : 'planned' }} {{ $activeType === $code ? 'active' : '' }}"
         href="{{ $t['live'] ? route('dashboard', ['type' => $code]) : route('type.show', $code) }}">{{ $t['name'] }}</a>
    @endforeach
  </div>
</details>
