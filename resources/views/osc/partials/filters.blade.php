{{--
  The portal's filter bar: district, kind of application, and a search
  across what the portal itself holds.

  It is the layout's own #fpanel, so the shared script in
  layouts/app.blade.php binds it for free - a district or a kind applies
  the moment it is chosen, and the text box applies on Enter or on
  leaving it. There is nothing to click but Reset.

  Expects $filters, $active, $districts, $kinds and $reset (the route to
  clear back to). $extra carries any hidden field a screen needs to keep
  across a narrowing - the review list's own standing, for one: changing
  the district should not also move the reader to a different tab.
--}}

<form method="get" class="fbar" id="fpanel">
  @foreach(($extra ?? []) as $name => $value)
    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
  @endforeach

  <div class="fb-fields">
    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district">
        <option value="">All districts</option>
        @foreach($districts as $d)
          <option value="{{ $d }}" @selected(($filters['district'] ?? null) === $d)>{{ $d }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group" style="flex:0 1 220px">
      <label for="kind">Kind of application</label>
      <select name="kind" id="kind">
        <option value="">Every kind</option>
        @foreach($kinds as $code => $label)
          <option value="{{ $code }}" @selected(($filters['kind'] ?? null) === $code)>{{ $label }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group" style="flex:1 1 240px">
      <label for="q">Search</label>
      <input type="text" name="q" id="q" value="{{ $filters['q'] ?? '' }}"
             placeholder="UPI, permit, applicant or premises">
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ $reset }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>
