{{--
  Which kind of premises a hygiene inspection is of.

  A chapter of the City of Kigali hygiene instructions gives a separate
  list of questions for each kind of premises it covers: Chapter III asks
  forty-two things of a restaurant and eight of a bus station. So the kind
  is the first thing asked, because it decides which checklist the visit
  is scored against.

  Every one of the chapter's checklists is already on the page and this
  select shows one of them, the same way construction switches between
  substructure and superstructure. The kind can be changed at any point
  and nothing entered is lost.

  A chapter covering one kind of premises — Chapter II, waste treatment —
  has nothing to choose and this renders nothing.
--}}

@php
  $hygKinds = config('hygiene.chapters.' . ($type['code'] ?? '') . '.kinds', []);
@endphp

@if($hygKinds)
@php
  $hygChapter = config('hygiene.chapters.' . $type['code'] . '.chapter');
  $hygChosen  = $stage ?? $inspection->stage ?? null;

  /* Only the kinds whose checklist is actually on the page can be chosen.
     On an edit there is no list of them — the kind was settled at
     creation and the select is disabled — so every kind is named, in
     order to display the one that was chosen. */
  $hygLoadable = filled($templates ?? null)
      ? array_keys($templates)
      : array_keys($hygKinds);

  $hygMissing = array_diff(array_keys($hygKinds), $hygLoadable);
@endphp

<section class="hyg-block">
  <h3>The premises</h3>
  <div class="desc">
    {{ $hygChapter }}. The chapter asks a different set of questions of
    each kind of premises it covers, so this decides the checklist.
  </div>

  <div class="hyg-type">
    <label for="hyg_kind">Kind of premises <span class="req">*</span></label>

    {{--
      The select carries the stage itself, the same as a desk review's
      kind of application. Disabled once recorded, and a disabled select
      posts nothing: update() never re-reads the stage, because the
      answers belong to the checklist already attached and cannot be
      moved to another.
    --}}
    <select name="stage" id="hyg_kind" data-stage-select
            {{ $inspection?->exists ? 'disabled' : 'required' }}>
      <option value="">Choose &mdash; this decides the checklist</option>
      @foreach($hygKinds as $k => $label)
        @if(in_array($k, $hygLoadable, true))
          <option value="{{ $k }}" @selected(old('stage', $hygChosen) === $k)>{{ $label }}</option>
        @endif
      @endforeach
    </select>

    @if($hygMissing && ! $inspection?->exists)
      <div class="note" style="border-left-color:var(--warning);background:#FFF8E1;margin-top:12px">
        <strong style="color:#8D6E63">Not available</strong>
        No checklist has been published for
        {{ collect($hygMissing)->map(fn ($k) => $hygKinds[$k])->join(', ', ' or ') }},
        so those cannot be inspected here yet. Ask the Inspection Unit to
        publish the checklist.
      </div>
    @endif

    <div class="hyg-note">
      @if($inspection?->exists)
        Fixed once the inspection is recorded &mdash; the answers belong
        to this checklist and cannot be moved to another.
      @else
        You can change it later without losing what you have entered.
      @endif
    </div>
  </div>
</section>

@push('styles')
<style>
  .hyg-block{background:var(--white);padding:24px 26px;margin-bottom:22px;
             box-shadow:var(--shadow-sm);border-left:4px solid var(--primary)}
  .hyg-type{max-width:460px}
  .hyg-type label{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:600;
                  letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:6px}
  .hyg-note{font-size:11.5px;color:var(--tertiary);margin-top:5px;line-height:1.5;min-height:16px}
</style>
@endpush

@endif
