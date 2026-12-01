{{--
  The portal's filter bar: one slim row, sitting under the tab band it
  belongs to.

  It used to be a panel of its own with a stacked label over every
  control, which on a laptop spent sixty pixels saying words the controls
  already say. Each select now carries its own "all" option - All
  districts, All sectors, Any period - so the label is there for a screen
  reader and nowhere else, and the whole bar is one line.

  It is still the layout's own #fpanel, so the shared script in
  layouts/app.blade.php binds it for free: a select applies the moment it
  is chosen, the text box applies on Enter or on leaving it, and district,
  sector and cell fill each other from config('kigali'). There is nothing
  to click but Reset.

  Expects $filters, $active, $districts and $reset. $kinds, $periods,
  $standings and $issueKinds are each optional, and a screen passes one
  only where it can actually act on it.

  $extra carries any hidden field a screen needs to keep across a
  narrowing - the review list's own ?standing= tab, for one: changing
  the district should not also move the reader to a different tab.
--}}

<form method="get" class="fbar fbar-slim" id="fpanel"
      data-sector="{{ $filters['sector'] ?? '' }}"
      data-cell="{{ $filters['cell'] ?? '' }}">
  @foreach(($extra ?? []) as $name => $value)
    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
  @endforeach

  {{-- The ids matter: the layout's cascading script looks for exactly
       'district', 'sector' and 'cell' inside #fpanel. --}}
  <label class="sr-only" for="district">District</label>
  <select name="district" id="district">
    <option value="">All districts</option>
    @foreach($districts as $d)
      <option value="{{ $d }}" @selected(($filters['district'] ?? null) === $d)>{{ $d }}</option>
    @endforeach
  </select>

  {{-- Filled from the chosen district by the shared script, and
       disabled until one is chosen. --}}
  <label class="sr-only" for="sector">Sector</label>
  <select name="sector" id="sector">
    <option value="">All sectors</option>
  </select>

  <label class="sr-only" for="cell">Cell</label>
  <select name="cell" id="cell">
    <option value="">All cells</option>
  </select>

  @isset($periods)
    {{-- Named 'osc-period' rather than 'period': the layout's filter
         script treats an element with the id 'period' as the hidden
         field behind its date popover, which this bar does not use, and
         skips binding it. Under its own id it gets the ordinary
         apply-on-change like every other select here. --}}
    <label class="sr-only" for="osc-period">Period</label>
    <select name="period" id="osc-period">
      <option value="">Any period</option>
      @foreach($periods as $group => $options)
        <optgroup label="{{ $group }}">
          @foreach($options as $key => $label)
            <option value="{{ $key }}" @selected(($filters['period'] ?? null) === $key)>{{ $label }}</option>
          @endforeach
        </optgroup>
      @endforeach
    </select>
  @endisset

  {{-- The kind of application narrows the permit register and the
       review list. It means nothing on the issue register, which is
       about parcels and not applications, so that screen does not pass
       it - a control that silently does nothing is worse than no
       control. --}}
  @isset($kinds)
    <label class="sr-only" for="kind">Kind of application</label>
    <select name="kind" id="kind">
      <option value="">Every kind</option>
      @foreach($kinds as $code => $label)
        <option value="{{ $code }}" @selected(($filters['kind'] ?? null) === $code)>{{ $label }}</option>
      @endforeach
    </select>
  @endisset

  @isset($standings)
    <label class="sr-only" for="validity">Standing</label>
    <select name="validity" id="validity">
      <option value="">Any standing</option>
      @foreach($standings as $code => $label)
        <option value="{{ $code }}" @selected(($filters['validity'] ?? null) === $code)>{{ $label }}</option>
      @endforeach
    </select>
  @endisset

  @isset($issueKinds)
    <label class="sr-only" for="issue">Kind of issue</label>
    <select name="issue" id="issue">
      <option value="">Any of the three</option>
      @foreach($issueKinds as $code => $label)
        <option value="{{ $code }}" @selected(($filters['issue'] ?? null) === $code)>{{ $label }}</option>
      @endforeach
    </select>
  @endisset

  <label class="sr-only" for="q">Search</label>
  <input type="search" name="q" id="q" value="{{ $filters['q'] ?? '' }}"
         placeholder="UPI, permit, applicant or premises">

  <a href="{{ $reset }}" class="fb-reset {{ $active ? 'live' : '' }}">
    Reset @if($active)<i>{{ $active }}</i>@endif
  </a>
</form>
