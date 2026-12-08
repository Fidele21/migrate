@extends('layouts.app')
@section('title', $parent ? 'Pass on a share' : 'Assign work')

@php
  $parentType = $parent
      ? \App\Http\Controllers\InspectionTypeController::resolve($parent->type_code)
      : null;
@endphp

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Inspection &middot; Assignments</div>
    <h2>{{ $parent ? 'Pass on a share' : 'Assign work' }}</h2>
  </div>
</div>

@if($errors->any())
  <div class="alert-bad">
    @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach
  </div>
@endif

@if($parent)
  <div class="from-block">
    <div>
      @if($onBehalfOf)
        <b>{{ $parentType['name'] }}</b> &mdash; {{ $onBehalfOf->name }}&rsquo;s share is
        {{ $parent->shareEach() }}, of which <b>{{ $remaining }}</b>
        {{ $remaining === 1 ? 'is' : 'are' }} not yet sealed and yours to place while you
        cover for them.
      @else
        <b>{{ $parentType['name'] }}</b> &mdash; your share is {{ $parent->shareEach() }},
        of which <b>{{ $remaining }}</b> {{ $remaining === 1 ? 'is' : 'are' }} not yet sealed and
        still yours to see done.
      @endif
    </div>
    <div class="mini">
      Given by {{ $parent->assigner->name ?? '—' }} &middot;
      {{ $parent->starts_on->format('j M') }} &ndash; {{ $parent->due_on->format('j M Y') }}
      @if($delegated > 0)
        &middot; {{ $delegated }} passed on so far
      @endif
    </div>
  </div>
@endif

{{--
  A city-wide officer always has the district field to reach a Director
  through, whether or not $candidates holds anyone - it deliberately
  excludes Director of Inspection now, so it being empty is the normal
  case for a Senior Inspector and says nothing about whether they can
  assign at all. Only a Director with nobody in their own district is
  genuinely stuck.
--}}
@if($candidates->isEmpty() && ! $cityWide)
  <div class="alert-bad">
    There is nobody for you to assign work to. A Director assigns to the
    inspectors of their own district; a Senior Inspector to Directors; a
    Chief Inspector to Senior Inspectors and Directors.
  </div>
@else

<form method="post" action="{{ route('assignment.store') }}" class="asg-form">
  @csrf
  @if($parent)<input type="hidden" name="parent_id" value="{{ $parent->id }}">@endif

  <div class="step">
    <div class="step-bar"><span class="step-no">1</span> The work</div>
    <div class="step-body">
      <div class="fgrid">

        @if($parent)
          <div>
            <label class="fl">Inspection category</label>
            <input class="fi" type="text" value="{{ $parentType['name'] }}" disabled>
            <div class="hint">Fixed by the assignment this comes from.</div>
          </div>
        @else
          <div>
            <label class="fl">Inspection category</label>
            <select class="fi" name="type_code" required>
              <option value="">Choose the category</option>
              @foreach($types as $groupLabel => $group)
                <optgroup label="{{ $groupLabel }}">
                  @foreach($group as $code => $name)
                    <option value="{{ $code }}" @selected(old('type_code') === $code)>{{ $name }}</option>
                  @endforeach
                </optgroup>
              @endforeach
            </select>
          </div>
        @endif

        @if($parent)
          <div>
            <label class="fl">How many to pass on</label>
            <input class="fi" type="number" name="quantity" min="1"
                   max="{{ $remaining }}" required
                   value="{{ old('quantity', $remaining) }}">
            <div class="hint">At most {{ $remaining }} &mdash; what is still outstanding of
              {{ $onBehalfOf ? 'the share' : 'your share' }}.
              You may keep passing work on until the target is met or the period ends.</div>
          </div>
        @else
          <div>
            <label class="fl">Target <span style="text-transform:none;font-weight:400;letter-spacing:0">(optional)</span></label>
            <input class="fi" type="number" name="quantity" min="1"
                   value="{{ old('quantity', 1) }}">
            <div class="hint">How many visits this covers over the period &mdash; left at 1 for a single visit.</div>
          </div>
        @endif

        <div>
          <label class="fl">Starts on</label>
          <input class="fi" type="date" name="starts_on" id="starts_on" required
                 value="{{ old('starts_on', $parent ? $parent->starts_on->format('Y-m-d') : date('Y-m-d')) }}"
                 @if($parent) min="{{ $parent->starts_on->format('Y-m-d') }}" max="{{ $parent->due_on->format('Y-m-d') }}" @endif>
        </div>

        <div id="due-on-field">
          <label class="fl">Due on</label>
          <input class="fi" type="date" name="due_on" id="due_on" required
                 value="{{ old('due_on', $parent ? $parent->due_on->format('Y-m-d') : '') }}"
                 @if($parent) min="{{ $parent->starts_on->format('Y-m-d') }}" max="{{ $parent->due_on->format('Y-m-d') }}" @endif>
          @if($parent)<div class="hint">Must sit inside {{ $parent->starts_on->format('j M') }} &ndash; {{ $parent->due_on->format('j M Y') }}.</div>@endif
        </div>

        <div>
          <label class="fl">&nbsp;</label>
          <label class="who-pick" style="padding:9px 14px">
            <input type="checkbox" name="single_day" id="single_day" value="1"
                   @checked(old('single_day'))>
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
                        @selected(in_array($d->id, old('districts', [])))>{{ $d->name }}</option>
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
          <div class="sector-grid" id="sectors">
            <div class="hint">{{ $cityWide ? 'Choose a district first' : 'Choose a sector' }}</div>
          </div>
          <div class="hint">Points the work at a part of the district rather than all of it.</div>
        </div>
      </div>

      <div style="margin-top:16px">
        <label class="fl">What to do</label>
        <textarea class="fi" name="instructions" rows="4"
                  placeholder="Anything the officers should know — an area to focus on, a particular concern, what to look for">{{ old('instructions', $parent?->instructions) }}</textarea>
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
      <div class="hint" style="margin-bottom:14px">
        @if($cityWide)
          A Senior Inspector is not tied to one district, so there is no
          place to name for them &mdash; choose directly instead.
        @else
          Inspectors chosen together work the target between them, and each is
          credited with what they achieve together.
        @endif
      </div>

      <div class="who-grid" id="who-grid">
        @foreach($candidates as $c)
          <label class="who-pick" data-officer="{{ $c->id }}">
            <input type="checkbox" name="members[]" value="{{ $c->id }}"
                   @checked(in_array($c->id, old('members', [])))>
            <span>
              <b>{{ $c->name }}</b>
              <em>{{ $c->roles->pluck('name')->implode(', ') }}</em>
              <em class="who-why"></em>
            </span>
          </label>
        @endforeach
      </div>

      {{-- Why somebody is not on the list, and a way to see them. --}}
      <div class="hint" id="who-busy"></div>
    </div>
  </div>
  @endif

  <div class="save-bar">
    <div class="sb-note">An officer may hold only one assignment of a category over a given period.</div>
    <div class="sb-actions">
      <a href="{{ $parent ? route('assignment.show', $parent) : route('assignment.index') }}" class="btn btn-ghost">Cancel</a>
      <button type="submit" class="btn btn-success">{{ $parent ? 'Pass on' : 'Assign' }}</button>
    </div>
  </div>
</form>

@endif

@endsection

@push('scripts')
<script>
(function () {
  /* ---- One day only: the due date follows the start date and the
     field steps aside, rather than asking for the same date twice. ---- */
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

  /* ---- Sector choices follow whichever district(s) are picked ---- */
  var sectorsEl = document.getElementById('sectors');
  if (!sectorsEl || !window.KIGALI) return;

  /* A share passed on keeps the parent's own sectors by default - still
     changeable, just not blank the way a fresh assignment starts. */
  var savedSectors = @json(old('sectors', $parent?->sectors ?? []));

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
      var placeholder = document.createElement('div');
      placeholder.className = 'hint';
      placeholder.textContent = names.length ? 'No sectors found' : 'Choose a district first';
      sectorsEl.appendChild(placeholder);
      return;
    }

    sectors.forEach(function (s) {
      var label = document.createElement('label');
      label.className = 'chip';
      var input = document.createElement('input');
      input.type = 'checkbox'; input.name = 'sectors[]'; input.value = s;
      if (savedSectors.indexOf(s) !== -1) {
        input.checked = true;
        label.classList.add('selected');
      }
      input.addEventListener('change', function () {
        label.classList.toggle('selected', input.checked);
      });
      var span = document.createElement('span');
      span.textContent = s;
      label.appendChild(input);
      label.appendChild(span);
      sectorsEl.appendChild(label);
    });
  }

  var districtSelect = document.getElementById('districts');
  if (districtSelect) {
    districtSelect.addEventListener('change', fillSectors);
  }

  fillSectors();
})();
</script>

@include('assignment.partials.free-officers', ['fixedType' => $parent?->type_code])
@endpush

@push('styles')
<style>
  .fgrid{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}
  .fl{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:600;
      letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:6px}
  .hint{font-size:11.5px;color:var(--tertiary);margin-top:5px;line-height:1.5}
  .fi:disabled{background:var(--canvas);color:var(--tertiary)}

  .from-block{background:#f0f7ff;border-left:4px solid var(--primary);padding:14px 18px;
              border-radius:6px;margin-bottom:20px;font-size:13.5px;line-height:1.6}
  .from-block .mini{color:var(--tertiary);font-size:11.5px;margin-top:4px}

  .who-grid{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))}
  .who-pick{display:flex;align-items:flex-start;gap:10px;padding:12px 14px;
            border:1px solid var(--border);border-radius:8px;cursor:pointer;
            transition:border-color .15s,background .15s}
  .who-pick:hover{border-color:var(--primary);background:#f7fbff}
  .who-pick input{margin-top:3px}
  .who-pick b{display:block;font-size:13.5px}
  .who-pick em{display:block;font-style:normal;font-size:11.5px;color:var(--tertiary);margin-top:2px}

  /* Officers already working on the dates chosen: out of the list, and
     back in it greyed out when the assigner asks who they are. */
  .who-pick.busy{display:none}
  .who-grid.show-busy .who-pick.busy{display:flex;opacity:.6;cursor:not-allowed;
                                     border-style:dashed;background:var(--canvas)}
  .who-grid.show-busy .who-pick.busy:hover{border-color:var(--border);background:var(--canvas)}
  .who-pick .who-why{color:var(--danger)}
  #who-busy{margin-top:12px}
  #who-busy a{color:var(--primary);text-decoration:underline;cursor:pointer}

  .sector-grid{display:flex;flex-wrap:wrap;gap:8px;min-height:38px;align-content:flex-start}
  .chip{display:inline-flex;align-items:center;padding:7px 14px;border:1px solid var(--border);
        border-radius:999px;cursor:pointer;font-size:12.5px;color:var(--tertiary);
        transition:border-color .15s,background .15s,color .15s;user-select:none}
  .chip:hover{border-color:var(--primary)}
  .chip input{display:none}
  .chip.selected{background:var(--primary);border-color:var(--primary);color:#fff}

  .alert-bad{background:#fde8e8;color:#b71c1c;padding:14px 18px;border-radius:8px;
             margin-bottom:20px;font-size:13.5px;line-height:1.6}
</style>
@endpush