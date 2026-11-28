{{--
  What a desk review records.

  A review is of an application, not of a place. The officer reads what
  was submitted and judges whether it is complete and sound; for a new
  construction permit, nothing has been built yet.

  The kind of application is the first thing asked, because it decides
  which of the seven checklists the review is scored against. It used to
  reload the page to fetch that checklist, which threw away everything the
  officer had already typed — the project, the dates, the team, the
  findings, and any photographs chosen. Every checklist is now on the page
  and the choice shows one of them, the same way construction switches
  between substructure and superstructure. So the kind can be changed at
  any point and nothing is lost.
--}}

@if(($type['code'] ?? null) === 'desk_review')
@php
  $deskTypes = config('construction.desk_review_kinds', []);

  $chosen = $stage ?? $inspection->stage ?? null;

  /* Only the kinds whose checklist is actually on the page can be chosen.
     On an edit there is no list of them - the kind was settled at creation
     and the select is disabled - so every kind is named, in order to
     display the one that was chosen. */
  $loadable = filled($templates ?? null)
      ? array_keys($templates)
      : array_keys($deskTypes);

  $unavailable = array_diff(array_keys($deskTypes), $loadable);
@endphp

<section class="dr-block">
  <h3>The application</h3>
  <div class="desc">
    What is being reviewed, and what came with it. A review is of an
    application &mdash; for a new construction permit, nothing has been
    built yet.
  </div>

  <div class="dr-type">
    <label for="desk_type">Kind of application <span class="req">*</span></label>

    {{--
      The select carries the stage itself. A hidden field used to carry it
      instead, written from the query string on the last reload — with the
      reload gone it would have posted whatever the page opened with while
      the officer had chosen something else.

      Disabled once recorded, and a disabled select posts nothing: update()
      never re-reads the stage for a desk review, because the answers
      belong to the checklist already attached and cannot be moved to
      another.
    --}}
    <select name="stage" id="desk_type" data-stage-select
            {{ $inspection?->exists ? 'disabled' : 'required' }}>
      <option value="">Choose &mdash; this decides the checklist</option>
      @foreach($deskTypes as $k => $label)
        @if(in_array($k, $loadable, true))
          <option value="{{ $k }}" @selected(old('stage', $chosen) === $k)>{{ $label }}</option>
        @endif
      @endforeach
    </select>

    @if($unavailable && ! $inspection?->exists)
      <div class="note" style="border-left-color:var(--warning);background:#FFF8E1;margin-top:12px">
        <strong style="color:#8D6E63">Not available</strong>
        No checklist has been published for
        {{ collect($unavailable)->map(fn ($k) => $deskTypes[$k])->join(', ', ' or ') }},
        so those cannot be reviewed here yet. Ask the Inspection Unit to
        publish the checklist.
      </div>
    @endif

    <div class="dr-note">
      @if($inspection?->exists)
        Fixed once the review is recorded &mdash; the answers belong to
        this checklist and cannot be moved to another.
      @else
        This decides which checklist applies. You can change it later
        without losing what you have entered.
      @endif
    </div>
  </div>

  {{-- Shown once a kind is chosen. Not disabled with it: these belong to
       the review whatever kind it is, and are nullable either way. --}}
  <div class="dr-grid" id="dr-details" @unless($chosen) style="display:none" @endunless>
      <div class="dr-field">
        <label for="application_number">Application number</label>
        <input type="text" name="application_number" id="application_number" maxlength="60"
               value="{{ old('application_number', $inspection->application_number ?? '') }}"
               placeholder="As submitted">
      </div>

      <div class="dr-field">
        <label for="reviewed_on">Date of this review</label>
        <input type="date" name="reviewed_on" id="reviewed_on" max="{{ date('Y-m-d') }}"
               value="{{ old('reviewed_on', optional($inspection->reviewed_on ?? null)->format('Y-m-d') ?: date('Y-m-d')) }}">
      </div>

      <div class="dr-field">
        <label for="permit_number">Permit number</label>
        <input type="text" name="permit_number" id="permit_number" maxlength="60"
               value="{{ old('permit_number', $inspection->permit_number ?? '') }}"
               placeholder="Where one has issued">
      </div>

      <div class="dr-field">
        <label for="permit_issued_on">Date permit issued</label>
        <input type="date" name="permit_issued_on" id="permit_issued_on" max="{{ date('Y-m-d') }}"
               value="{{ old('permit_issued_on', optional($inspection->permit_issued_on ?? null)->format('Y-m-d')) }}">
        <div class="dr-note" id="issue-note"></div>
      </div>

      {{-- Required to complete, as on every type but a hygiene one. The
           rule lives in App\Support\BuildingCategory, read here and by
           the validation alike so the star and the refusal agree. --}}
      <div class="dr-field">
        <label for="building_category">
          Building category
          @if(\App\Support\BuildingCategory::requiredFor($type['code'] ?? null))
            <span class="req">*</span>
          @endif
        </label>
        <select name="building_category" id="building_category">
          <option value="">Select a category</option>
          @foreach(\App\Support\BuildingCategory::all() as $c)
            <option value="{{ $c }}" @selected(old('building_category', $inspection->building_category ?? '') === $c)>{{ $c }}</option>
          @endforeach
        </select>
      </div>

      <div class="dr-field">
        <label for="has_physical_plan">Physical plan exists</label>
        <select name="has_physical_plan" id="has_physical_plan">
          <option value="">Not established</option>
          <option value="1" @selected(old('has_physical_plan', $inspection->has_physical_plan ?? null) === true || old('has_physical_plan') === '1')>Yes</option>
          <option value="0" @selected(($inspection->has_physical_plan ?? null) === false || old('has_physical_plan') === '0')>No</option>
        </select>
      </div>
  </div>
</section>

@push('styles')
<style>
  .dr-block{background:var(--white);padding:24px 26px;margin-bottom:22px;
            box-shadow:var(--shadow-sm);border-left:4px solid var(--primary)}
  .dr-type{max-width:460px;margin-bottom:20px}
  .dr-type label{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:600;
                 letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:6px}
  .dr-grid{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));
           padding-top:18px;border-top:1px solid var(--border)}
  .dr-field label{display:block;font-family:var(--f-head);font-size:10.5px;font-weight:600;
                  letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:6px}
  .dr-note{font-size:11.5px;color:var(--tertiary);margin-top:5px;line-height:1.5;min-height:16px}
  .dr-note.bad{color:var(--danger);font-weight:600}
  .dr-note.warn{color:#8A6D00}
</style>
@endpush

@push('scripts')
<script>
/* The particulars appear once there is a kind of application for them to
   belong to. Switching the checklist is handled by the shared stage
   toggle in the form, which this select drives by way of
   data-stage-select — there is no reload, so nothing typed is lost. */
(function () {
  var sel     = document.getElementById('desk_type');
  var details = document.getElementById('dr-details');
  if (!sel || !details) return;

  function apply() {
    details.style.display = sel.value ? '' : 'none';
  }

  sel.addEventListener('change', apply);
  apply();
})();

/* A review examines a permit that has already been granted, so the permit
   must precede it. A permit dated after the review is one of the two
   dates being wrong — most often the review date typed as today when the
   file was read weeks ago. */
(function () {
  var issued = document.getElementById('permit_issued_on');
  var review = document.getElementById('reviewed_on');
  var note   = document.getElementById('issue-note');
  if (!issued || !note) return;

  function check() {
    note.className = 'dr-note';
    note.textContent = '';

    if (!issued.value) return;

    var d = new Date(issued.value + 'T00:00:00');
    var today = new Date(); today.setHours(0,0,0,0);

    if (d > today) {
      note.className = 'dr-note bad';
      note.textContent = 'That date is in the future.';
      return;
    }

    if (review && review.value && issued.value > review.value) {
      note.className = 'dr-note bad';
      note.textContent = 'The permit issued after this review. A review examines a '
                       + 'permit already granted, so one of the two dates is wrong.';
    }
  }

  issued.addEventListener('change', check);
  if (review) review.addEventListener('change', check);
  check();
})();
</script>
@endpush

@endif
