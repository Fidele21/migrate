{{--
  The category the building falls in.

  Thirty-nine of the fifty-two sanctions in the fault schedule are priced
  by it, so an inspection that does not state it can record a fault
  carrying no amount and nothing says why. Only construction and a desk
  review asked for it on the form until now; the faults panel asked on
  behalf of the others, but only where a fault schedule had been seeded,
  so most types offered no way to give it at all.

  A field, not a section. It sits under "This visit" beside the date of
  inspection, which is where it belongs: those are the two things the
  parcel lookup cannot tell us. It had a step bar of its own for one
  select, which read as a whole stage of the form for a single answer.

  Rendered only for types whose own fields section does not already carry
  one - construction and a desk review keep theirs, beside the permit -
  so there is exactly one select with this id on the page. The faults
  panel's script reads the first it finds, and the tests assert there is
  only ever one.

  Required to complete and optional to save a draft, except on a hygiene
  inspection, which judges how a premises is kept rather than what was
  built. App\Support\BuildingCategory decides both.
--}}
@php
  use App\Support\BuildingCategory;

  $bcCode     = $type['code'] ?? null;
  $bcRequired = BuildingCategory::requiredFor($bcCode);
  $bcChosen   = old('building_category', $inspection->building_category ?? '');
@endphp

@if(BuildingCategory::sharedFieldShownFor($bcCode))
  <div>
    <label class="fl" for="building_category">
      Building category @if($bcRequired)<span class="req">*</span>@endif
    </label>
    <select class="fi" name="building_category" id="building_category">
      <option value="">{{ $bcRequired ? 'Select a category' : 'Not established' }}</option>
      @foreach(BuildingCategory::all() as $c)
        <option value="{{ $c }}" @selected($bcChosen === $c)>{{ $c }}</option>
      @endforeach
    </select>
    <div class="hint">
      @if($bcRequired)
        Most sanctions are priced by category. Needed to complete; a draft saves without it.
      @else
        A hygiene chapter judges how the premises is kept, not what was built.
      @endif
    </div>
  </div>
@endif
