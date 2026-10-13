@extends('layouts.app')
@section('title', 'Edit assignment')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Inspection &middot; Assignments</div>
    <h2>Edit assignment</h2>
  </div>
</div>

@if($errors->any())
  <div class="alert-bad">
    @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach
  </div>
@endif

<form method="post" action="{{ route('assignment.update', $assignment) }}" class="asg-form">
  @csrf
  @method('put')

  <div class="step">
    <div class="step-bar"><span class="step-no">1</span> The work</div>
    <div class="step-body">
      <div class="fgrid">

        <div>
          <label class="fl">Inspection category</label>
          <input class="fi" type="text" value="{{ $type['name'] }}" disabled>
          <div class="hint">Fixed once given &mdash; what is already recorded is counted against it.</div>
        </div>

        <div>
          <label class="fl">{{ $assignment->parent_id ? 'How many' : 'Target' }}
            @if(! $assignment->parent_id)<span style="text-transform:none;font-weight:400;letter-spacing:0">(optional)</span>@endif
          </label>
          <input class="fi" type="number" name="quantity" min="1" max="500" @if($assignment->parent_id) required @endif
                 value="{{ old('quantity', $assignment->quantity) }}">
          @if(! $assignment->parent_id)
            <div class="hint">How many visits this covers over the period, evaluated at the end by how many are sealed.</div>
          @endif
        </div>

        <div>
          <label class="fl">Starts on</label>
          <input class="fi" type="date" name="starts_on" id="starts_on" required
                 value="{{ old('starts_on', $assignment->starts_on->format('Y-m-d')) }}"
                 @if($assignment->parent) min="{{ $assignment->parent->starts_on->format('Y-m-d') }}" max="{{ $assignment->parent->due_on->format('Y-m-d') }}" @endif>
        </div>

        <div id="due-on-field" style="{{ $assignment->starts_on->equalTo($assignment->due_on) ? 'display:none' : '' }}">
          <label class="fl">Due on</label>
          <input class="fi" type="date" name="due_on" id="due_on"
                 @if(! $assignment->starts_on->equalTo($assignment->due_on)) required @endif
                 value="{{ old('due_on', $assignment->due_on->format('Y-m-d')) }}"
                 @if($assignment->parent) min="{{ $assignment->parent->starts_on->format('Y-m-d') }}" max="{{ $assignment->parent->due_on->format('Y-m-d') }}" @endif>
          @if($assignment->parent)<div class="hint">Must sit inside {{ $assignment->parent->starts_on->format('j M') }} &ndash; {{ $assignment->parent->due_on->format('j M Y') }}.</div>@endif
        </div>

        <div>
          <label class="fl">&nbsp;</label>
          <label class="who-pick" style="padding:9px 14px">
            <input type="checkbox" name="single_day" id="single_day" value="1"
                   @checked(old('single_day', $assignment->starts_on->equalTo($assignment->due_on)))>
            <span><b>One day only</b><em>Due date is the same as the start date</em></span>
          </label>
        </div>

      </div>

      <div class="fgrid" style="margin-top:16px">
        <div>
          @if($cityWide)
            <label class="fl">District <span style="text-transform:none;font-weight:400;letter-spacing:0">(several allowed)</span></label>
            <select class="fi" name="districts[]" id="districts" multiple size="4">
              @foreach($districts as $d)
                <option value="{{ $d->id }}" data-name="{{ $d->name }}"
                        @selected(in_array($d->id, old('districts', $assignment->districts->pluck('id')->all())))>{{ $d->name }}</option>
              @endforeach
            </select>
            <div class="hint">
              Assigns straight to that district's Director of Inspection &mdash;
              no need to pick them below as well.
            </div>
          @else
            <label class="fl">District</label>
            <input class="fi" type="text" value="{{ $ownDistrict?->name ?? '—' }}" disabled>
            @if($ownDistrict)
              <input type="hidden" name="districts[]" value="{{ $ownDistrict->id }}">
            @endif
          @endif
        </div>

        <div>
          <label class="fl">Sector <span style="text-transform:none;font-weight:400;letter-spacing:0">(optional, several allowed)</span></label>
          <select class="fi" name="sectors[]" id="sectors" multiple size="5">
            <option value="" disabled>{{ $cityWide ? 'Choose a district first' : 'Choose a sector' }}</option>
          </select>
          <div class="hint">Points the work at a part of the district rather than all of it.</div>
        </div>
      </div>

      <div style="margin-top:16px">
        <label class="fl">What to do</label>
        <textarea class="fi" name="instructions" rows="4"
                  placeholder="Anything the officers should know — an area to focus on, a particular concern, what to look for">{{ old('instructions', $assignment->instructions) }}</textarea>
      </div>
    </div>
  </div>

  @if(! $cityWide || $candidates->isNotEmpty())
  <div class="step">
    <div class="step-bar"><span class="step-no">2</span>
      {{ $cityWide ? 'Or choose a Senior Inspector directly' : 'Who does it' }}
      <span class="opt">{{ $cityWide ? 'Only needed if not reaching them through a district above' : 'Choose one, or several' }}</span>
    </div>
    <div class="step-body">
      <div class="who-grid">
        @foreach($candidates as $c)
          <label class="who-pick">
            <input type="checkbox" name="members[]" value="{{ $c->id }}"
                   @checked(in_array($c->id, old('members', $assignment->members->pluck('id')->all())))>
            <span>
              <b>{{ $c->name }}</b>
              <em>{{ $c->roles->pluck('name')->implode(', ') }}</em>
            </span>
          </label>
        @endforeach
      </div>
    </div>
  </div>
  @endif

  <div class="save-bar">
    <div class="sb-note">An officer may hold only one assignment of a category over a given period.</div>
    <div class="sb-actions">
      <a href="{{ route('assignment.show', $assignment) }}" class="btn btn-ghost">Cancel</a>
      <button type="submit" class="btn btn-success">Save changes</button>
    </div>
  </div>
</form>

@endsection

@push('scripts')
<script>
(function () {
  var single  = document.getElementById('single_day');
  var dueOn   = document.getElementById('due_on');
  var startOn = document.getElementById('starts_on');
  var dueField = document.getElementById('due-on-field');

  function applySingleDay() {
    if (!single) return;
    var on = single.checked;
    if (dueField) dueField.style.display = on ? 'none' : '';
    dueOn.required = !on;
    if (on) dueOn.value = startOn.value;
  }

  if (single) {
    single.addEventListener('change', applySingleDay);
    startOn.addEventListener('change', function () { if (single.checked) dueOn.value = startOn.value; });
    applySingleDay();
  }

  var sectorsEl = document.getElementById('sectors');
  if (!sectorsEl || !window.KIGALI) return;

  var savedSectors = @json(old('sectors', $assignment->sectors ?? []));

  function districtNames() {
    var select = document.getElementById('districts');
    if (select) {
      return Array.prototype.slice.call(select.selectedOptions)
        .map(function (o) { return o.dataset.name; });
    }
    var fixed = @json($cityWide ? null : $ownDistrict?->name);
    return fixed ? [fixed] : [];
  }

  function fillSectors() {
    var names = districtNames();
    var sectors = [];

    names.forEach(function (d) {
      if (window.KIGALI[d]) sectors = sectors.concat(Object.keys(window.KIGALI[d]));
    });

    sectorsEl.innerHTML = '';

    if (!sectors.length) {
      var placeholder = document.createElement('option');
      placeholder.disabled = true;
      placeholder.textContent = names.length ? 'No sectors found' : 'Choose a district first';
      sectorsEl.appendChild(placeholder);
      return;
    }

    sectors.forEach(function (s) {
      var o = document.createElement('option');
      o.value = s; o.textContent = s;
      if (savedSectors.indexOf(s) !== -1) o.selected = true;
      sectorsEl.appendChild(o);
    });
  }

  var districtSelect = document.getElementById('districts');
  if (districtSelect) {
    districtSelect.addEventListener('change', fillSectors);
  }

  fillSectors();
})();
</script>
@endpush

@push('styles')
<style>
  .fgrid{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}
  .fl{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:600;
      letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:6px}
  .hint{font-size:11.5px;color:var(--tertiary);margin-top:5px;line-height:1.5}
  .fi:disabled{background:var(--canvas);color:var(--tertiary)}

  .who-grid{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))}
  .who-pick{display:flex;align-items:flex-start;gap:10px;padding:12px 14px;
            border:1px solid var(--border);border-radius:8px;cursor:pointer;
            transition:border-color .15s,background .15s}
  .who-pick:hover{border-color:var(--primary);background:#f7fbff}
  .who-pick input{margin-top:3px}
  .who-pick b{display:block;font-size:13.5px}
  .who-pick em{display:block;font-style:normal;font-size:11.5px;color:var(--tertiary);margin-top:2px}

  .alert-bad{background:#fde8e8;color:#b71c1c;padding:14px 18px;border-radius:8px;
             margin-bottom:20px;font-size:13.5px;line-height:1.6}
</style>
@endpush
