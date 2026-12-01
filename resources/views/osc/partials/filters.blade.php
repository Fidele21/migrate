{{--
  The portal's filter bar: one slim row, sitting under the tab band it
  belongs to.

  Every select carries its own "all" option - All districts, Any zoning -
  so the label that used to sit stacked above each control is there for a
  screen reader and nowhere else, and the whole bar is one line.

  There is no search box here. The band above already carries one, and
  two inputs on two consecutive rows asking for roughly the same thing is
  how a reader ends up typing a parcel number into the wrong one.

  The dates come last and are two plain inputs, from and to. A
  named-period dropdown read well on a dashboard and answered badly at a
  counter: the office is asked for a window somebody else chose far more
  often than for "this month". Either end may be left empty.

  It is still the layout's own #fpanel, so the shared script in
  layouts/app.blade.php binds it for free: a select or a date applies the
  moment it is changed, and district, sector and cell fill each other
  from config('kigali'). There is nothing to click but Reset.

  Expects $filters, $active, $districts and $reset. $kinds, $categories,
  $zonings, $standings and $issueKinds are each optional, and a screen
  passes one only where it can actually act on it.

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

  @isset($categories)
    <label class="sr-only" for="category">Building category</label>
    <select name="category" id="category">
      <option value="">Any category</option>
      @foreach($categories as $c)
        <option value="{{ $c }}" @selected(($filters['category'] ?? null) === $c)>{{ $c }}</option>
      @endforeach
    </select>
  @endisset

  @isset($zonings)
    <label class="sr-only" for="zoning">Zoning</label>
    <select name="zoning" id="zoning">
      <option value="">Any zoning</option>
      @foreach($zonings as $group => $codes)
        <optgroup label="{{ $group }}">
          @foreach($codes as $code => $name)
            <option value="{{ $code }}" @selected(($filters['zoning'] ?? null) === $code)>{{ $code }} &mdash; {{ $name }}</option>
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

  {{-- Last, and visibly a pair. The ids are 'from' and 'to', which the
       layout's script binds as plain dates because neither sits inside
       a .date-pop. --}}
  @isset($dates)
    <span class="fb-dates">
      <label class="sr-only" for="from">From</label>
      <input type="date" name="from" id="from" value="{{ $filters['from'] ?? '' }}"
             max="{{ date('Y-m-d') }}" title="From">
      <i>&ndash;</i>
      <label class="sr-only" for="to">To</label>
      <input type="date" name="to" id="to" value="{{ $filters['to'] ?? '' }}"
             max="{{ date('Y-m-d') }}" title="To">
    </span>
  @endisset

  <a href="{{ $reset }}" class="fb-reset {{ $active ? 'live' : '' }}">
    Reset @if($active)<i>{{ $active }}</i>@endif
  </a>
</form>
