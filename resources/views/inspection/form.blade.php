@extends('layouts.app')
@section('title', $visitType === 'followup' ? 'Follow-up Inspection' : 'New Inspection')

@section('content')

@php
  /* A desk review opens with no checklist: the kind of application
     decides which one applies, and it is chosen on this form. */
  $itemCount = $template?->sections->sum(fn($s) => $s->items->count()) ?? 0;

  /* A desk review and an ongoing construction are of a project, not of a
     premises: for a new construction permit nothing has been built yet,
     and there may be nothing on the plot to name. "Premises name" asked
     the officer for something that does not exist. */
  $isProject = in_array($type['code'], ['desk_review', 'construction'], true);
  $existingUpis = $entity?->upis->pluck('upi')->all() ?? [];
  if (empty($existingUpis)) { $existingUpis = ['']; }
@endphp

<div class="page-head">
  <div>
    <div class="crumb">{{ $type['group'] }} &middot; {{ $type['name'] }}</div>
    <h2>{{ $inspection ? 'Edit Inspection' : ($visitType === 'followup' ? 'Follow-up Inspection' : 'New Inspection') }}</h2>
    <p>
      @if($visitType === 'followup' && $previous)
        Carried forward from {{ $previous->inspection_date->format('j F Y') }} ({{ $previous->compliance }}%).
        Record what has changed.
      @else
        <span id="tpl-name">
          @if(count($templates ?? []) > 1)
            {{-- Replaced by the stage toggle once a choice is made, from
                 the data attributes on each checklist below. --}}
            @if($type['code'] === 'desk_review')
              Choose the kind of application to load its checklist
            @elseif(config('hygiene.chapters.' . $type['code'] . '.kinds'))
              Choose the kind of premises to load its checklist
            @else
              Choose the status of the works to load the checklist
            @endif
          @else
            @if($template)
              {{ $template->name }} &middot; version {{ $template->version }} &middot; {{ $itemCount }} items
            @elseif($type['code'] === 'waste_water')
              Wastewater Management Inspection &middot; no checklist &mdash; recorded directly below
            @else
              Choose the kind of application below to load its checklist
            @endif
          @endif
        </span>
      @endif
    </p>
  </div>
  <div class="head-actions">
    @if($template)
      {{-- Exports whichever checklist is currently showing below. For a
           category with only one checklist that is settled now; for one
           with several (construction's stages, a desk review's kinds,
           a hygiene chapter's premises) the link is hidden until the
           officer has chosen one, then kept in step with that choice -
           see the "stage:changed" listener further down the page. --}}
      <a href="{{ route('checklist.export', $template) }}" id="export-checklist-btn" class="btn btn-ghost"
         @if(count($templates ?? []) > 1) style="display:none" @endif>Export checklist (CSV)</a>
    @endif
    <a href="{{ route('type.show', $type['code']) }}" class="btn btn-ghost">Cancel</a>
  </div>
</div>

@if($errors->any())
  <div class="callout">
    <b>Please correct the following</b>
    <p style="font-size:13.5px;font-weight:400">
      @foreach($errors->all() as $e)&bull; {{ $e }}<br>@endforeach
    </p>
  </div>
@endif

<form method="post" action="{{ $action }}" id="inspection-form" enctype="multipart/form-data">
  @csrf
  @if($inspection)@method('PUT')@endif
  <input type="hidden" name="visit_type" value="{{ $visitType }}">
  @if($previous)<input type="hidden" name="previous_inspection_id" value="{{ $previous->id }}">@endif

  {{--
    What is being reviewed comes first, and for a desk review that is the
    kind of application: it decides which of the seven checklists applies,
    so nothing below it means anything until it is answered.

    A hidden "stage" field used to sit here, written from the query string
    on the last page load. The desk review select carries the stage itself
    now, and construction and wastewater each derive it from their own
    field server-side, so this was posting an empty value that three
    categories then had to overwrite.
  --}}
  @include('partials.desk-review-fields')

  {{-- And for a hygiene inspection, the kind of premises: a chapter asks
       a different set of questions of a restaurant than of a prison. --}}
  @include('partials.hygiene-fields')

  {{-- ═══════════ 1. PREMISES ═══════════ --}}
  <div class="step">
    <div class="step-bar"><span class="step-no">1</span> {{ $isProject ? 'Project Information' : 'Premises Information' }}</div>
    <div class="step-body">

      {{-- Arranged in the order the work is actually done.

           The parcel comes first, because it is the one thing the officer
           knows before anything else and because entering it fetches most
           of what follows: the premises name, the owner, the telephone,
           the email, the use, the zoning and the location all arrive from
           whatever is already recorded there. Asking for the premises
           name first - as this form did - had the officer type what the
           parcel was about to tell them, and gave them no chance to see
           that the building was already on the register.

           So: the parcel, then the particulars the parcel fills in, then
           the two things only this visit can say. --}}

      {{-- ───────── Parcel ───────── --}}
      <div class="sub-head is-first">
        Parcel identifiers <span class="req">*</span>
        {{-- Said here because it is not obvious that typing a parcel does
             anything on its own. An officer who does not know it searches
             by itself will press the button every time, or worse, type the
             particulars a lookup was about to fill in. --}}
        <span class="sub-note">
          Searched as soon as it is complete &middot; a premises may span more than one parcel
        </span>
      </div>

      <div id="upi-list">
        @foreach(old('upis', $existingUpis) as $i => $upi)
          <div class="upi-row">
            <input class="fi upi-input" name="upis[]" value="{{ $upi }}"
                   placeholder="1/02/05/03/4745" {{ $i === 0 ? 'required' : '' }}
                   pattern="[1-5]/[0-9]{2}/[0-9]{2}/[0-9]{2}/[0-9]+(-[0-9]+)?">
            <button type="button" class="btn btn-ghost btn-sm upi-remove" title="Remove">&times;</button>
          </div>
        @endforeach
      </div>

      <div class="upi-tools">
        <button type="button" id="upi-add" class="btn btn-ghost btn-sm">+ Add another parcel</button>

        {{-- The parcel is looked up as it is typed, and on this button
             too: a search the officer asked for says something back
             either way, where one that happens on its own can only stay
             quiet. Not offered on an edit, which belongs to a building
             already decided. --}}
        @if(! $inspection)
          <button type="button" id="upi-search" class="btn btn-ghost btn-sm">Search this parcel</button>
        @endif

        <span class="hint" id="upi-hint">Format: province / district / sector / cell / parcel. Kigali parcels begin with 1.</span>
      </div>

      {{-- What stands on the parcel, directly beneath the parcel it
           answers for.

           A UPI identifies a parcel of land, not a building, and one
           parcel often carries several buildings in separate occupancy -
           three houses behind one gate, each with its own owner, each
           inspected and served its own letter. The officer picks the
           building here rather than describing one that is already there.

           Only while recording a visit, never while editing one: an edit
           writes what this form carries onto a building already decided,
           so offering the neighbours would let a mis-click save a
           neighbour's particulars over this building. --}}
      @if(! $inspection)
        <input type="hidden" name="entity_id" id="entity-id"
               value="{{ old('entity_id', $entity->id ?? '') }}">

        <div id="parcel-panel" class="parcel-panel" hidden>
          <div class="parcel-head">
            <b id="parcel-count"></b>
            <span class="sub-note" id="parcel-sub">
              A parcel may carry several buildings. Choose the one inspected, or add a new one.
            </span>
          </div>
          <div id="parcel-list" class="parcel-list"></div>
          <button type="button" id="parcel-new" class="btn btn-ghost btn-sm">
            + None of these &mdash; a new building on this parcel
          </button>
          {{-- Says what was carried across from the parcel and which
               names are already taken on it, so the officer gives the new
               building one of its own. --}}
          <div id="parcel-new-note" class="parcel-new-note" hidden></div>
        </div>
      @endif

      {{-- ───────── The premises itself ───────── --}}
      <div class="sub-head">
        {{ $isProject ? 'Project' : 'Premises' }}
        <span class="sub-note">Filled in from the parcel where it is already recorded</span>
      </div>

      <div class="fgrid">
        <div class="f2">
          <label class="fl" for="name">{{ $isProject ? 'Project Name' : 'Premises name' }} <span class="req">*</span></label>
          <input class="fi" id="name" name="name" required value="{{ old('name', $entity->name ?? '') }}">
        </div>
        <div>
          <label class="fl" for="unit_label">Building or unit</label>
          <input class="fi" id="unit_label" name="unit_label" maxlength="120"
                 placeholder="e.g. Block C, House 4, 2nd floor"
                 value="{{ old('unit_label', $entity->unit_label ?? '') }}">
          <div class="hint">Only where the parcel carries more than one building.</div>
        </div>
      </div>

      <div class="fgrid fgrid-next">
        <div>
          <label class="fl" for="owner">Owner <span class="req">*</span></label>
          <input class="fi" id="owner" name="owner" required value="{{ old('owner', $entity->owner ?? '') }}">
        </div>
        <div>
          <label class="fl" for="telephone">Telephone <span class="req">*</span></label>
          <input class="fi" id="telephone" name="telephone" required placeholder="07XXXXXXXX"
                 value="{{ old('telephone', $entity->telephone ?? '') }}">
        </div>
        <div>
          {{-- Optional. Many premises have no address to give, and nothing
               is ever sent to it: enforcement letters go out on paper and
               the column is displayed and no more. --}}
          <label class="fl" for="email">Email</label>
          <input class="fi" id="email" type="email" name="email"
                 value="{{ old('email', $entity->email ?? '') }}">
          <div class="hint">Where one is known.</div>
        </div>
      </div>

      {{-- ───────── Zoning and use ───────── --}}
      <div class="sub-head">Zoning and use <span class="req">*</span></div>

      <div class="fgrid">
        <div>
          <label class="fl" for="use_type">Use <span class="req">*</span></label>
          <input class="fi" id="use_type" name="use_type" required list="uses"
                 value="{{ old('use_type', $entity->use_type ?? '') }}">
          <datalist id="uses">
            <option>Petrol station</option><option>Commercial building</option>
            <option>Office</option>
            <option>Residential building</option><option>Mixed use</option>
            <option>Industrial</option><option>Warehouse</option>
            <option>School</option><option>Health facility</option>
            <option>Hotel</option><option>Market</option>
          </datalist>
        </div>
      </div>

      {{-- Zoning, as many codes as the premises actually spans.

           A plot is zoned by the Master Plan and a premises can sit
           across a boundary - a commercial frontage on a residential
           street, a yard reaching into a wetland buffer. One dropdown
           made the officer pick whichever seemed to matter most, and
           which mattered was exactly the problem: a petrol station in a
           wetland zoning is a siting violation whatever it scores
           elsewhere, so a wetland code that came second was a finding
           the platform could not see.

           Checkboxes rather than a multiple-select list. Thirty codes
           in a scrolling listbox hides all but a few, and ctrl-clicking
           to keep a selection is the kind of thing that loses an
           officer's work on a phone. --}}
      @php
        $chosenZonings = collect(old('zonings', $entity?->zoningList() ?? []))
            ->filter()->values()->all();
      @endphp

      <div class="zone-head">
        Zoning <span class="req">*</span>
        <span class="sub-note">Choose every zoning this premises spans &mdash; usually one</span>
        <span class="zone-count" id="zone-count"></span>
      </div>

      <div class="zone-grid">
        @foreach(config('zoning') as $group => $codes)
          <div class="zone-group">
            <div class="zone-group-name">{{ $group }}</div>
            @foreach($codes as $code => $label)
              @php $isWetland = in_array($code, \App\Models\Inspection::PETROL_WETLAND_ZONING_CODES, true); @endphp
              <label class="zone-opt {{ in_array($code, $chosenZonings, true) ? 'on' : '' }}
                                    {{ $isWetland ? 'is-wetland' : '' }}">
                <input type="checkbox" name="zonings[]" value="{{ $code }}"
                       @checked(in_array($code, $chosenZonings, true))>
                <b>{{ $code }}</b>
                <span>{{ $label }}</span>
              </label>
            @endforeach
          </div>
        @endforeach
      </div>

      <div class="hint" id="zone-hint">
        The first one chosen is the premises' primary zoning, and the one
        the registers and reports show first.
      </div>

      {{-- ───────── Where it is ───────── --}}
      <div class="sub-head">
        Location <span class="req">*</span>
        <span class="sub-note">District, sector and cell, and the coordinates if they are known</span>
      </div>

      <div class="fgrid">
        <div>
          <label class="fl" for="district">District <span class="req">*</span></label>
          <select class="fi" name="district" id="district" required>
            <option value="">Select district</option>
            @foreach(array_keys(config('kigali')) as $d)
              <option value="{{ $d }}" @selected(old('district', $entity->district ?? auth()->user()->district?->name) === $d)>{{ $d }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label class="fl" for="sector">Sector <span class="req">*</span></label>
          <select class="fi" name="sector" id="sector" required>
            <option value="">Select sector</option>
          </select>
        </div>
        <div>
          <label class="fl" for="cell">Cell <span class="req">*</span></label>
          <select class="fi" name="cell" id="cell" required>
            <option value="">Select cell</option>
          </select>
        </div>
      </div>

      {{-- Coordinates, named as such, and required to complete.

           This block was headed "Location" while the sub-head above it
           read "Location" too, so one section carried the word twice and
           neither said which was which.

           A parcel number locates a plot on paper; these locate the
           building the officer stood in front of. Several buildings on
           one parcel share a UPI and do not share a position, so on a
           shared parcel this is the one fact that says which building
           was seen. Needed to complete, not to save a draft: a device
           that cannot get a fix indoors must not cost an officer the
           form they have been filling in. --}}
      <div class="gps-block">
        <div class="gps-head">
          Coordinates <span class="req">*</span>
          <span class="sub-note">Where this building stands &mdash; needed to complete</span>
        </div>

        <div class="gps-row">
          <div class="gps-field">
            <span>Latitude <span class="req">*</span></span>
            <input type="text" name="latitude" id="latitude" inputmode="decimal"
                   placeholder="-1.9441" value="{{ old('latitude', $entity->latitude ?? '') }}">
          </div>

          <div class="gps-field">
            <span>Longitude <span class="req">*</span></span>
            <input type="text" name="longitude" id="longitude" inputmode="decimal"
                   placeholder="30.0619" value="{{ old('longitude', $entity->longitude ?? '') }}">
          </div>

          <button type="button" class="btn btn-primary" id="gps-capture">Capture</button>
        </div>

        <div class="gps-note" id="gps-note">
          Capture uses this device's position, or type the coordinates if you have them.
        </div>
      </div>

      {{-- ───────── This visit ─────────

           The two things the parcel cannot tell us: when the visit
           happened, and the category the building falls in. Grouped at
           the end so everything above can arrive from the lookup and
           everything here is the officer's own. --}}
      <div class="sub-head">This visit <span class="req">*</span></div>

      <div class="fgrid">
        <div>
          <label class="fl" for="inspection_date">Date of inspection <span class="req">*</span></label>
          <input class="fi" id="inspection_date" type="date" name="inspection_date" required max="{{ date('Y-m-d') }}"
                 value="{{ old('inspection_date', optional($inspection)->inspection_date?->format('Y-m-d') ?? date('Y-m-d')) }}">
        </div>

        {{-- The building category, for every type whose own fields section
             does not already carry it. Construction and a desk review keep
             theirs, beside the permit, where it reads naturally. See
             App\Support\BuildingCategory. --}}
        @include('partials.building-category')
      </div>

    </div>
  </div>
{{-- The building category now sits under "This visit" above, beside the
     date, rather than in a section of its own. --}}
@include('partials.construction-fields')
@include('partials.wastewater-fields')
  @if($template)

  {{-- ═══════════ 2. CHECKLIST ═══════════

       The step box used to be opened and closed in the same breath, so
       the bar reading "2 Assessment Checklist" was an empty card and
       everything it was meant to head - the progress bar, the sections,
       a hundred questions - sat loose on the page beneath it. The
       checklist is inside its step now.

       is-open rather than the ordinary step, because the progress bar
       within it is sticky and a clipping ancestor would pin it in
       place. See .step.is-open in the stylesheet. --}}
  <div class="step is-open">
    <div class="step-bar"><span class="step-no">2</span> Assessment Checklist</div>

  {{-- Shown by the stage toggle while no checklist is in use: a blank
       space where a hundred questions should be is alarming, and an empty
       progress bar reading "0 of 0" explains nothing. --}}
  <div class="note" id="stage-prompt" style="display:none">
    <strong>No checklist showing</strong>
    @if($type['code'] === 'desk_review')
      Choose the kind of application above and its checklist will appear here.
      Changing it later keeps everything else you have entered.
    @elseif($type['code'] === 'waste_water')
      The checklist follows the type of system. A public sewer, a soak pit
      or none has no checklist of its own &mdash; record the findings below.
    @elseif(config('hygiene.chapters.' . $type['code'] . '.kinds'))
      Choose the kind of premises above and its checklist will appear here.
      Changing it later keeps everything else you have entered.
    @else
      Choose the status of the works above and its checklist will appear here.
    @endif
  </div>

  <div class="progress-bar" id="progress-bar">
    <div class="pb-left"><strong id="pb-done">0</strong> of <strong id="pb-total">{{ $itemCount }}</strong> answered</div>
    <div class="pb-track"><div class="pb-fill" id="pb-fill"></div></div>
    <div class="pb-right">
      <span class="tally yes">Compliant <b id="t-yes">0</b></span>
      <span class="tally no">Not compliant <b id="t-no">0</b></span>
      <span class="tally na">N/A <b id="t-na">0</b></span>
      {{-- No score for a desk review: whether the submission complies is
           a decision the reviewer records separately - see
           Inspection::DESK_REVIEW_DECISIONS - not a percentage read off
           the checklist. --}}
      @if($type['code'] !== 'desk_review')
        <span class="score" id="t-score">&mdash;</span>
      @endif
    </div>
  </div>
  {{-- Every checklist the category offers is on the page, and the officer's
       choice shows one of them. Reloading to fetch one discarded whatever
       had already been entered, which for a desk review meant the project,
       the dates, the team, the findings and any photographs chosen. The set
       not in use is disabled as well as hidden, because a hidden input
       still posts. --}}
  @foreach(($templates ?? ['' => $template]) as $stageName => $tpl)
    <div class="stage-set {{ $loop->first && count($templates ?? []) < 2 ? 'on' : '' }}"
         data-stage="{{ $stageName }}"
         data-tpl-name="{{ $tpl->name }}"
         data-tpl-version="{{ $tpl->version }}"
         data-tpl-items="{{ $tpl->sections->sum(fn ($sec) => $sec->items->count()) }}"
         data-export-url="{{ route('checklist.export', $tpl) }}"
         @if(count($templates ?? []) > 1) style="display:none" @endif>

  @foreach($tpl->sections as $section)
    <section class="chk-section">
      <div class="sec-head">
        <div><span class="sec-no">{{ $section->section_number }}</span> {{ $section->title }}</div>
        <span class="sec-count"><span class="sec-done">0</span>/{{ $section->items->count() }}</span>
      </div>

      @foreach($section->items as $item)
        @php
          $prior   = $answers[$item->id]['status'] ?? null;
          $val     = old("answers.{$item->id}.status", $prior);
          $cmt     = old("answers.{$item->id}.comment", $answers[$item->id]['comment'] ?? '');
          $carried = $visitType === 'followup' && $prior !== null && ! $inspection;
        @endphp
        <div class="chk-item {{ $carried ? 'carried' : '' }}" data-weight="{{ $item->max_score }}">
          <div class="ci-label">
            {{ rtrim($item->label, '. ') }}
            {{-- No weight shown on a desk review: compliance is Yes/No/N/A
                 per item, decided by the reviewer afterwards, not a score
                 built from these weights. --}}
            @if($item->max_score > 0 && $type['code'] !== 'desk_review')<span class="wt">{{ rtrim(rtrim(number_format((float) $item->max_score, 2), '0'), '.') }}</span>@endif
            @if($carried)<span class="carried-tag">previous</span>@endif
          </div>
          <div class="ci-status">
            @foreach(['yes' => 'Yes', 'no' => 'No', 'na' => 'N/A'] as $k => $lbl)
              <label class="sbtn s-{{ $k }} {{ $val === $k ? 'on' : '' }}">
                <input type="radio" name="answers[{{ $item->id }}][status]" value="{{ $k }}" {{ $val === $k ? 'checked' : '' }}>{{ $lbl }}
              </label>
            @endforeach
            @if($item->is_prohibition)
              <span class="prohibited">Prohibited — answer No to comply</span>
            @endif
          </div>
          <div class="ci-comment">
            <input class="fi sm" name="answers[{{ $item->id }}][comment]" placeholder="Comment (optional)" value="{{ $cmt }}">
          </div>
        </div>
      @endforeach
    </section>
      @endforeach
    </div>
  @endforeach

  </div>{{-- closes the checklist step --}}

  @include('partials.faults-panel')

  @endif
  {{-- ═══════════ 3. PHOTOGRAPHS ═══════════ --}}
  <div class="step">
    <div class="step-bar"><span class="step-no">3</span> Photographs <span class="opt">Optional &middot; up to 3</span></div>
    <div class="step-body">
      @if($inspection && $inspection->photos->count())
        <div class="photo-existing">
          @foreach($inspection->photos as $p)
            <div class="ph-thumb">
              <img src="{{ $p->url() }}" alt="">
              {{-- The caption is what the report prints under the picture,
                   so it stays editable for as long as the draft is. --}}
              <input class="ph-cap" type="text" maxlength="160"
                     name="existing_captions[{{ $p->id }}]"
                     value="{{ old('existing_captions.'.$p->id, $p->caption) }}"
                     placeholder="What this shows">
              <label class="ph-del"><input type="checkbox" name="remove_photos[]" value="{{ $p->id }}"> Remove</label>
            </div>
          @endforeach
        </div>
      @endif
      <div class="photo-drop" id="photo-drop">
        <div class="pd-actions">
          <label class="btn btn-primary">
            Take Photo
            <input type="file" name="photos[]" accept="image/*" capture="environment" multiple hidden class="photo-input">
          </label>
          <label class="btn btn-ghost">
            Choose Files
            <input type="file" name="photos[]" accept="image/*" multiple hidden class="photo-input">
          </label>
        </div>
        <div class="pd-note">Photograph straight from the camera is fine — it is reduced
          automatically before it is sent. A maximum of three per inspection.</div>
        <div class="photo-preview" id="photo-preview"></div>
      </div>
    </div>
  </div>
    {{-- ═══════════ 4. FINDINGS ═══════════ --}}
  <div class="step">
    {{-- Numbered 4, which is where it reads. Findings was numbered 5 and
         the team 4, while the team sits below this - so the form counted
         1, 2, 3, 5, 4 down the page. --}}
    <div class="step-bar"><span class="step-no">4</span> Findings</div>
    <div class="step-body">
      @php
        /* A desk review is answered by its report and by nothing else: no
           letter follows it, so what the applicant must do has to be
           written here or it is written nowhere. Required to complete the
           review - a draft is still a draft. The rule is
           InspectionController::validated()'s; this is the form saying so
           before the officer finds out by being refused. */
        $isReview = ($type['code'] ?? null) === 'desk_review';
      @endphp

      <div class="hint" style="margin-bottom:14px">
        {{ $isReview
            ? 'These paragraphs appear in the review report, which is the answer the applicant receives.'
            : 'These paragraphs appear in the generated report and enforcement letter.' }}
      </div>
      <div style="display:grid;gap:16px">
        <div>
          <label class="fl">Observations</label>
          <textarea class="fi" name="observations" rows="5"
                    placeholder="{{ $isReview ? 'What the file shows' : 'What was found on site' }}">{{ old('observations', optional($inspection)->observations) }}</textarea>
        </div>
        <div>
          <label class="fl">Recommendations @if($isReview)<span class="req">*</span>@endif</label>
          <textarea class="fi" name="recommendations" rows="5"
                    placeholder="{{ $isReview
                        ? 'What the applicant must do, and by when'
                        : 'Required corrective action and timeframe' }}">{{ old('recommendations', optional($inspection)->recommendations) }}</textarea>
          @if($isReview)
            <div class="hint">
              Required to complete the review. No letter follows a desk review, so this is
              where the applicant is told what the file still has to satisfy.
            </div>
          @endif
        </div>
        <div>
          <label class="fl">Decision <span class="req">*</span></label>
          @php
            $chosenDecisions = old('decision', optional($inspection)->decision ?? []);

            /* What this category may decide. A desk review passes an
               application or does not: the sanctions below it - a fine, a
               closure, a removal order - have nothing to act upon, because
               nothing has been built or opened yet. The list comes from the
               model, which is also what the validator accepts, so the form
               cannot offer a decision the save would refuse. */
            $decisionChoices = \App\Models\Inspection::decisionsFor($type['code'] ?? null);
            $isDeskDecision  = ($type['code'] ?? null) === 'desk_review';
          @endphp
          <div class="decision-set">
            @foreach ($decisionChoices as $code => $d)
              <label class="dchk">
                <input type="checkbox" name="decision[]" value="{{ $code }}" class="dchk-input"
                       data-compliant="{{ $code === \App\Models\Inspection::DECISION_COMPLIANT ? '1' : '0' }}"
                       @if(($type['code'] ?? null) === 'construction')
                         data-substructure="{{ in_array($code, \App\Models\Inspection::SUBSTRUCTURE_DECISIONS, true) ? '1' : '0' }}"
                       @endif
                       @checked(in_array($code, $chosenDecisions, true))>
                {{ $d['label'] }}
              </label>
            @endforeach
          </div>
          <div class="hint">
            @if($isDeskDecision)
              The outcome of the review, having read the application and the checklist above.
              A desk review either finds what was submitted in order or finds it wanting, so
              there are two answers and they are exclusive. No letter is drafted either way:
              the report is the answer the applicant receives, and it is sealed on the
              Director's signature alone.
            @elseif(($type['code'] ?? null) === 'construction')
              What the team decided, having seen the whole visit and the recommendations above -
              not the checklist score. Required to complete the inspection. For
              <b>substructure</b> work, choose between <b>Compliant</b>, <b>Partial Comply</b>,
              <b>Incompliant</b> and <b>Removal</b> &mdash; no letter is ever drafted for a
              substructure visit, whichever is chosen, because the foundation is buried and
              finished before superstructure begins. For <b>superstructure</b>, the full set
              applies: <b>Compliant</b> closes the matter on its own, and anything else is
              answered by a letter, with more than one choosable together &mdash;
              <b>Incompliant</b> and a fine, say.
            @else
              What the team decided, having seen the whole visit and the recommendations above -
              not the checklist score. Required to complete the inspection: it settles whether a
              letter is owed. <b>Compliant</b> closes the matter &mdash; no letter is drafted and
              the report is sealed on its own &mdash; so it stands alone and cannot be combined.
              Anything else is answered by a letter that travels to the Director with the report,
              and more than one may be chosen together: <b>Incompliant</b> and a fine, or
              Incompliant and a removal order, is one decision stated in two parts.
            @endif
          </div>
        </div>

        {{-- ─────── Does this premises have to be written to? ───────

             Asked of the team, and only where the question is open: a
             plain Incompliant finding on a category a letter can answer.
             The premises is short of what is required, and whether the
             owner has to be written to is a judgement about this
             particular premises - the fault may have been put right
             while the officers stood there, or already be covered by a
             letter served the month before.

             A desk review never carries it at all - no letter follows
             one whatever it decided, so there is no question - and a
             substructure visit never shows it, on the same rule that
             hides the sanctions from its decision set.

             Whether it starts open is worked out here, from the decision
             already standing, and the script below takes over as the
             officer changes that decision. Not left to the script alone:
             an officer editing a saved inspection would see the question
             flash in or out on every page load, and one with scripting
             off would be asked for an answer by the validator with no
             way on the page to give it.

             Both ask the model, which is also what the validator asks -
             Inspection::letterIsOptionalForDecision(). Three readers,
             one rule, so none of them can drift. --}}
        @unless(($type['code'] ?? null) === 'desk_review')
          @php
            /* Normalised to true, false or null before it is compared.
               old() hands back the posted string '1' or '0' after a
               refused submit and the model hands back a real boolean, so
               comparing either against both forms in the markup is how
               one of the two ends up quietly unchecked. Null stays null:
               it is the question unanswered, and neither button is
               pressed for it. */
            $letterAnswer = old('letter_required', optional($inspection)->letter_required);
            $letterAnswer = $letterAnswer === null || $letterAnswer === ''
                ? null
                : filter_var($letterAnswer, FILTER_VALIDATE_BOOLEAN);

            /* The stage as this form names it: building_status on a
               construction form, the stage field everywhere else - the
               same translation InspectionController::validated() makes
               before asking the same question. */
            $letterQuestionStage = ($type['code'] ?? null) === 'construction'
                ? old('building_status', optional($inspection)->building_status)
                : old('stage', optional($inspection)->stage);

            $letterQuestionOpen = \App\Models\Inspection::letterIsOptionalForDecision(
                $type['code'] ?? null,
                $letterQuestionStage,
                (array) $chosenDecisions,
            );
          @endphp
          <div id="letter-question"
               data-substructure-hides="{{ ($type['code'] ?? null) === 'construction' ? '1' : '0' }}"
               @unless($letterQuestionOpen) style="display:none" @endunless>
            <label class="fl">Does this premises have to be written to? <span class="req">*</span></label>
            <div class="decision-set">
              <label class="dchk">
                <input type="radio" name="letter_required" value="1" class="lreq-input"
                       @checked($letterAnswer === true)>
                A letter follows
              </label>
              <label class="dchk">
                <input type="radio" name="letter_required" value="0" class="lreq-input"
                       @checked($letterAnswer === false)>
                No letter is needed
              </label>
            </div>
            <div class="hint">
              The team found the requirements unmet and named nothing further, so whether the
              owner has to be written to is yours to decide. It settles where the report goes
              once you have all signed it:
              <b>a letter follows</b> &mdash; the report stays with the inspection team until
              every officer has signed and the letter is drafted and submitted, and the two go
              up to the Director of Inspection together;
              <b>no letter is needed</b> &mdash; the report goes to the Director of Inspection
              on your signatures alone, and no letter is drafted for this inspection at all.
              A letter cannot be waived where the faults recorded above carry a fine under the
              schedule: the fine is confirmed against the letter that served it, so without one
              the money could never be collected.
            </div>
          </div>
        @endunless
      </div>
    </div>
  </div>
{{-- ═══════════ 5. INSPECTION TEAM ═══════════ --}}
  <div class="step" id="team-block">
    <div class="step-bar"><span class="step-no">5</span> Inspection Team
      <span class="opt">Those who conducted the site visit</span></div>
    <div class="step-body">
      <div class="hint" style="margin-bottom:14px">
        Name everyone who conducted the site visit. You are listed first because the
        usual case is that you were there — remove yourself if you are recording
        somebody else's findings, because this list is who inspected the premises,
        not who typed it in.
        Everyone named here has equal rights over the report: any of them may edit it,
        and every one of them must sign it before the Director of Inspection can approve it.
        Officers are chosen from the list rather than typed, because the platform can only
        ask a signature of somebody it can identify.
      </div>

      <div id="team-list">
        @php
          /* Only the roles that attend inspections and sign reports. A Chief
             Inspector, a Mayor, the DEA, a Secretary, a Recovery Officer or
             an administrator does not go to a site, and offering them here
             would put a name on a signature block nobody expects to sign.

             The person filling in the form is included now, rather than
             excluded and silently added back on save. They are on the team
             because they chose to be - which is the only way the record can
             tell an officer who inspected the premises from one who wrote up
             what a colleague found. */
          $eligibleOfficers = \App\Models\User::where('is_active', true)
              ->whereHas('roles', fn ($q) => $q->whereIn('name', config('team.eligible_roles')))
              ->orderBy('name')
              ->get();

          /* A new inspection opens with the officer filling it in already
             chosen, so inspecting alone stays a single click - and they can
             take themselves off if they are writing up what a colleague
             found.

             An existing inspection shows the team as it stands, and nobody is
             pre-selected if it has none: whoever is editing may not be who
             attended, and guessing would put a name on the report that nobody
             stated. */
          $saved = $inspection?->team
              ->map(fn ($m) => ['user_id' => $m->user_id])
              ->values()->all();

          $preselect = ! $inspection && $eligibleOfficers->contains('id', auth()->id())
              ? auth()->id()
              : null;

          $teamRows = old('team', $saved ?: [['user_id' => $preselect]]);

          if ($teamRows === []) {
              $teamRows = [['user_id' => null]];
          }
        @endphp

        @foreach($teamRows as $i => $m)
          <div class="team-row">
            {{-- Chosen, never typed. A team member is somebody who signs the
                 report, and the platform can only ask a signature of somebody
                 it can identify. A typed name was a person it could not
                 address, could not count as still to sign, and could not let
                 sign - which is how reports came to be approved with officers
                 named on them who had never signed. --}}
            <select class="fi team-user" name="team[{{ $i }}][user_id]" required>
              <option value="">Choose an officer</option>
              @foreach($eligibleOfficers as $u)
                <option value="{{ $u->id }}" @selected(($m['user_id'] ?? null) == $u->id)>
                  {{ $u->name }}@if($u->position) &mdash; {{ $u->position }} @endif
                </option>
              @endforeach
            </select>

            <div class="team-account-note">
              Position and institution follow the officer's account
            </div>

            <button type="button" class="btn btn-ghost btn-sm team-remove">&times;</button>
          </div>
        @endforeach
      </div>

      <button type="button" id="team-add" class="btn btn-ghost btn-sm" style="margin-top:10px">+ Add team member</button>
    </div>
  </div>
  <script>
 /* ---------- Team ---------- */
(function () {
  var list = document.getElementById('team-list');
  var first = document.querySelector('.team-user');

  if (! list || ! first) return;

  var officerOptions = first.innerHTML;

  /* Nothing to fill in when a row changes: an officer is chosen from the
     list and their position and institution come from their account on the
     server. There is nothing here for anyone to type differently. */
  document.getElementById('team-add').addEventListener('click', function () {
    var n = list.querySelectorAll('.team-row').length;
    if (n >= 8) return;

    var row = document.createElement('div');
    row.className = 'team-row';
    row.innerHTML =
      '<select class="fi team-user" name="team[' + n + '][user_id]" required>' + officerOptions + '</select>' +
      '<div class="team-account-note">Position and institution follow the officer\u2019s account</div>' +
      '<button type="button" class="btn btn-ghost btn-sm team-remove">&times;</button>';
    list.appendChild(row);
  });

  list.addEventListener('click', function (e) {
    if (e.target.classList.contains('team-remove')) {
      e.target.closest('.team-row').remove();

      /* The team is who was chosen, so there has to be somebody: an empty
         list would be an inspection nobody conducted and nobody can sign. */
      if (! list.querySelectorAll('.team-row').length) {
        document.getElementById('team-add').click();
      }
    }
  });
})();
  </script>
  <div class="save-bar">
    <div class="sb-note">A draft stays editable. Completing makes the inspection available for report and letter generation.</div>
    <div class="sb-actions">
      <button type="submit" name="action" value="draft" class="btn btn-ghost">Save as Draft</button>
      <button type="submit" name="action" value="complete" class="btn btn-success">Complete Inspection</button>
    </div>
  </div>
</form>
<script>
/* With more than one checklist on the page, every tally must count only
   the one in use. Passing the form in keeps this usable from either
   closure. */
const NO_SET = document.createElement('div');

function activeSet(form) {
  const on = form.querySelector('.stage-set.on');
  if (on) return on;

  /* A stage has to be chosen and has not been. Falling back to the whole
     form here would tally every hidden checklist at once - for a desk
     review, all seven, reading "0 of 122". */
  if (form.querySelector('[data-stage-select]') && form.querySelector('.stage-set')) {
    return NO_SET;
  }

  return form;
}

/* The stage decides which checklist applies. The set not in use is
   disabled as well as hidden: a hidden input still posts, and an officer
   who changed their mind mid-form would otherwise submit answers to
   questions they never saw.

   One toggle for every category, driven by whichever field declares
   itself with data-stage-select - the status of the works for
   construction, the kind of application for a desk review, the type of
   system for wastewater. There were three copies of this before, one of
   them stale, and the desk review had none at all: it reloaded the page
   instead and lost everything that had been typed. */
(function () {
  var sets = Array.from(document.querySelectorAll('.stage-set'));
  if (!sets.length) return;

  var sel    = document.querySelector('[data-stage-select]');
  var bar    = document.getElementById('progress-bar');
  var prompt = document.getElementById('stage-prompt');
  var label  = document.getElementById('tpl-name');

  /* A single set keyed by an empty string is the only checklist there is:
     the stage was settled when the inspection was created, and matching it
     against a select value would only ever hide the one real checklist. */
  if (!sel || (sets.length === 1 && sets[0].dataset.stage === '')) {
    sets[0].classList.add('on');
    return;
  }

  function apply() {
    var live = null;

    sets.forEach(function (set) {
      var on = set.dataset.stage === sel.value;
      if (on) { live = set; }
      set.classList.toggle('on', on);
      set.style.display = on ? '' : 'none';
      set.querySelectorAll('input, select, textarea').forEach(function (el) {
        el.disabled = ! on;
      });
    });

    if (bar)    { bar.style.display    = live ? '' : 'none'; }
    if (prompt) { prompt.style.display = live ? 'none' : ''; }

    if (label && live && live.dataset.tplName) {
      label.textContent = live.dataset.tplName
        + ' \u00b7 version ' + live.dataset.tplVersion
        + ' \u00b7 ' + live.dataset.tplItems + ' items';
    }

    /* Substructure work has nothing standing for a fine, a closure or
       an improvement letter to act on - see Inspection::SUBSTRUCTURE_
       DECISIONS - so those choices are hidden and disabled rather than
       merely refused on submit, the same way the checklist not in use
       is disabled above. Only construction's decision checkboxes carry
       data-substructure at all, so this is a no-op for every other
       category. */
    var decisionInputs = document.querySelectorAll('.dchk-input[data-substructure]');
    if (decisionInputs.length) {
      var restrict = sel.value.toLowerCase() === 'substructure';

      decisionInputs.forEach(function (inp) {
        var hide = restrict && inp.dataset.substructure !== '1';
        inp.closest('.dchk').style.display = hide ? 'none' : '';
        inp.disabled = hide;
        if (hide) inp.checked = false;
      });
    }

    document.dispatchEvent(new Event('stage:changed'));
  }

  sel.addEventListener('change', apply);
  apply();
})();

/* Keeps the header's "Export checklist" link pointed at whichever
   checklist is currently showing - the stage toggle above swaps the
   set in view without reloading, so the link has to be told rather
   than simply being right once at render time. */
(function () {
  var btn = document.getElementById('export-checklist-btn');
  if (!btn) return;

  function sync() {
    var live = document.querySelector('.stage-set.on');
    if (live && live.dataset.exportUrl) {
      btn.href = live.dataset.exportUrl;
      btn.style.display = '';
    } else if (document.querySelector('.stage-set')) {
      btn.style.display = 'none';
    }
  }

  document.addEventListener('stage:changed', sync);
  sync();
})();

const KIGALI = @json(config('kigali'));

/* ---------- Cascading location ---------- */
(function () {
  const dEl = document.getElementById('district');
  const sEl = document.getElementById('sector');
  const cEl = document.getElementById('cell');

  const savedSector = @json(old('sector', $entity->sector ?? ''));
  const savedCell   = @json(old('cell', $entity->cell ?? ''));

  function fill(select, values, selected, placeholder) {
    select.innerHTML = '<option value="">' + placeholder + '</option>';
    values.forEach(v => {
      const o = document.createElement('option');
      o.value = v; o.textContent = v;
      if (v === selected) o.selected = true;
      select.appendChild(o);
    });
    select.disabled = values.length === 0;
  }

  function onDistrict(keepSector) {
    const sectors = KIGALI[dEl.value] ? Object.keys(KIGALI[dEl.value]) : [];
    fill(sEl, sectors, keepSector ? savedSector : '', 'Select sector');
    onSector(keepSector);
  }

  function onSector(keepCell) {
    const cells = (KIGALI[dEl.value] && KIGALI[dEl.value][sEl.value]) || [];
    fill(cEl, cells, keepCell ? savedCell : '', 'Select cell');
  }

  dEl.addEventListener('change', () => onDistrict(false));
  sEl.addEventListener('change', () => onSector(false));
  onDistrict(true);
})();

/* ---------- UPI rows ---------- */
(function () {
  const list = document.getElementById('upi-list');
  const hint = document.getElementById('upi-hint');

  function template() {
    const row = document.createElement('div');
    row.className = 'upi-row';
    row.innerHTML =
      '<input class="fi upi-input" name="upis[]" placeholder="1/02/05/03/4745" ' +
      'pattern="[1-5]/[0-9]{2}/[0-9]{2}/[0-9]{2}/[0-9]+(-[0-9]+)?">' +
      '<button type="button" class="btn btn-ghost btn-sm upi-remove">&times;</button>';
    return row;
  }

  document.getElementById('upi-add').addEventListener('click', () => {
    if (list.querySelectorAll('.upi-row').length >= 6) return;
    list.appendChild(template());
  });

  list.addEventListener('click', e => {
    if (e.target.classList.contains('upi-remove')) {
      if (list.querySelectorAll('.upi-row').length > 1) e.target.closest('.upi-row').remove();
    }
  });

  // Insert the slashes as the inspector types digits.
  list.addEventListener('input', e => {
    if (!e.target.classList.contains('upi-input')) return;
    const el = e.target;
    if (el.value.includes('-')) return;

    const digits = el.value.replace(/[^\d]/g, '');
    const groups = [1, 2, 2, 2];
    let out = '', i = 0;

    for (const len of groups) {
      if (i >= digits.length) break;
      out += (out ? '/' : '') + digits.substr(i, len);
      i += len;
    }
    if (i < digits.length) out += '/' + digits.substr(i);
    if (out !== el.value) el.value = out;

    const nonKigali = Array.from(list.querySelectorAll('.upi-input'))
      .some(x => x.value.length > 1 && !x.value.startsWith('1/'));
    hint.textContent = nonKigali
      ? 'This parcel is outside the City of Kigali — check the first digit.'
      : 'Format: province / district / sector / cell / parcel. Kigali parcels begin with 1.';
    hint.classList.toggle('upi-warn', nonKigali);
  });
})();

/* ---------- Zoning ----------

   A premises may span more than one, so the codes are checkboxes. This
   only keeps the chosen ones looking chosen and says how many there
   are; the set itself posts as zonings[] with no help from script, so a
   browser with none still records zoning correctly. */
(function () {
  const grid  = document.querySelector('.zone-grid');
  const count = document.getElementById('zone-count');

  if (!grid) return;

  function refresh() {
    let n = 0;

    grid.querySelectorAll('.zone-opt').forEach(opt => {
      const on = opt.querySelector('input').checked;
      opt.classList.toggle('on', on);
      if (on) n++;
    });

    count.textContent = n === 0 ? 'None chosen'
                      : n === 1 ? '1 zoning'
                      : n + ' zonings';
  }

  grid.addEventListener('change', e => {
    if (e.target.type === 'checkbox') refresh();
  });

  refresh();
})();

/* ---------- Which building on the parcel ----------

   A UPI identifies a parcel, not a building, and one parcel may carry
   several buildings in separate occupancy. So as soon as a whole UPI is
   typed we ask what is already recorded there and show it, rather than
   letting the officer describe a building that already exists - or, as
   the platform did until now, letting the second building on a parcel
   be taken for the first and overwrite it.

   Picking a building fills the particulars and sends its id, so the
   inspection attaches to that record. Saying none of them apply clears
   the id, and what is typed becomes a new building on the parcel. */
(function () {
  const panel   = document.getElementById('parcel-panel');
  const list    = document.getElementById('parcel-list');
  const count   = document.getElementById('parcel-count');
  const sub     = document.getElementById('parcel-sub');
  const idField = document.getElementById('entity-id');
  const newBtn  = document.getElementById('parcel-new');
  const upiList = document.getElementById('upi-list');
  const searchBtn = document.getElementById('upi-search');
  const newNote = document.getElementById('parcel-new-note');

  if (!panel || !upiList) return;

  const WHOLE_UPI = /^[1-5]\/\d{2}\/\d{2}\/\d{2}\/\d+(-\d+)?$/;
  const TYPE_CODE = @json($type['code'] ?? null);
  const field = name => document.querySelector('[name="' + name + '"]');

  let lastAsked = null;

  /* Shows the panel with a line of its own and nothing to pick - for
     "searching", for a parcel that holds nothing, and for a lookup that
     could not be reached. A search the officer asked for has to say
     something back; one that happens on its own may stay quiet. */
  function say(headline, detail, offerNew) {
    list.innerHTML = '';
    count.textContent = headline;
    sub.textContent = detail;
    newBtn.hidden = !offerNew;
    newNote.hidden = true;
    panel.hidden = false;
  }

  /* The particulars a chosen building fills in. The checklist is never
     touched: what was found on this visit is this visit's own. */
  const FILLS = ['name', 'unit_label', 'owner', 'telephone', 'email',
                 'use_type', 'district', 'sector', 'cell'];

  /* What belongs to the parcel rather than to any one building on it, so
     a new building standing there starts with it already entered. The
     owner, the telephone and the zoning of a plot are usually the same
     for every building on it, and typing them again for the second
     building is work the form can save. All of it stays editable: where
     a building on a shared parcel does have its own owner, the officer
     corrects the one field rather than filling in six. */
  const PARCEL_FACTS = ['owner', 'telephone', 'email', 'use_type',
                        'district', 'sector', 'cell'];

  /* What a new building has to answer for itself. The name and the unit
     are how it is told apart from its neighbours - carrying those over
     would make a second record of the same name, which is the defect
     this whole panel exists to prevent. The coordinates go too: a
     neighbour's position is not this building's, and on a shared parcel
     the position is what says which building was seen. */
  const OWN_TO_THIS_BUILDING = ['name', 'unit_label', 'latitude', 'longitude'];

  /* The buildings the last lookup found, kept so "a new building on this
     parcel" can carry the parcel's facts across and name the neighbours
     it must not be confused with. */
  let found = [];

  function set(name, value) {
    const el = field(name);
    if (! el) return;

    el.value = value;
    el.dispatchEvent(new Event('change', { bubbles: true }));
  }

  /* Zoning is a set of checkboxes, not a field, because a premises may
     span more than one. Ticking them fires one change event at the end
     so the grid's own script recounts once rather than per box. */
  function setZonings(codes) {
    const boxes = document.querySelectorAll('.zone-grid input[type=checkbox]');
    if (! boxes.length) return;

    const wanted = (codes || []).map(String);

    boxes.forEach(b => { b.checked = wanted.includes(b.value); });

    if (boxes[0]) boxes[0].dispatchEvent(new Event('change', { bubbles: true }));
  }

  /* Whether the officer has already chosen any zoning, so a carried-over
     set never lands on top of a choice they made. */
  function anyZoningChosen() {
    return Array.from(document.querySelectorAll('.zone-grid input[type=checkbox]'))
      .some(b => b.checked);
  }

  function choose(b) {
    idField.value = b.id;

    FILLS.forEach(k => { if (b[k]) set(k, b[k]); });

    /* Whatever this building is zoned, all of it. */
    if (b.zonings && b.zonings.length) setZonings(b.zonings);

    Array.from(list.querySelectorAll('.parcel-row'))
      .forEach(r => r.classList.toggle('is-chosen', r.dataset.id === String(b.id)));

    newBtn.classList.remove('is-chosen');
    newNote.hidden = true;
  }

  /* A new building on a parcel already known.

     Everything the parcel can tell us is entered, and the two or three
     things only this building can answer are cleared and asked for. The
     neighbours are named so the officer gives this one a name of its
     own: one UPI carries several buildings, and a name repeated is a
     building that cannot be told from the one beside it. */
  function chooseNew() {
    idField.value = '';

    Array.from(list.querySelectorAll('.parcel-row')).forEach(r => r.classList.remove('is-chosen'));
    newBtn.classList.add('is-chosen');

    const from = found[0];

    if (from) {
      PARCEL_FACTS.forEach(k => {
        const el = field(k);
        /* Only into a blank. An officer who has already typed something
           here meant it, and a carried-over value must never sit on top
           of what they entered. */
        if (el && ! el.value.trim() && from[k]) set(k, from[k]);
      });

      /* The zoning of the parcel is the zoning of anything built on it,
         so it carries across - unless the officer has already ticked
         something, which they meant. */
      if (! anyZoningChosen() && from.zonings && from.zonings.length) {
        setZonings(from.zonings);
      }
    }

    OWN_TO_THIS_BUILDING.forEach(k => set(k, ''));

    if (found.length) {
      const taken = found.map(b => b.full_name || b.name).filter(Boolean);

      newNote.innerHTML = '';

      const carried = document.createElement('div');
      carried.textContent = 'The owner, telephone, zoning, use and location of the '
                          + 'parcel have been entered. Change anything that differs '
                          + 'for this building.';
      newNote.appendChild(carried);

      if (taken.length) {
        const names = document.createElement('div');
        names.className = 'parcel-new-taken';
        names.textContent = 'Already named on this parcel: ' + taken.join(', ')
                          + '. Give this building a name of its own.';
        newNote.appendChild(names);
      }

      newNote.hidden = false;
    }

    const name = field('name');
    if (name) name.focus();
  }

  newBtn.addEventListener('click', chooseNew);

  function render(buildings, asked) {
    list.innerHTML = '';
    newBtn.hidden = false;
    newNote.hidden = true;

    /* Kept for "a new building on this parcel", which carries the
       parcel's facts across and names the neighbours. */
    found = buildings;

    if (!buildings.length) {
      /* Nothing on the parcel. Worth saying out loud when the officer
         pressed Search - a silent panel reads as a search that did not
         run - and worth staying quiet about while they are still
         typing. */
      if (asked) {
        say('Nothing is recorded on this parcel yet',
            'Enter the premises details below; they will be recorded against this parcel.',
            false);
      } else {
        panel.hidden = true;
      }
      return;
    }

    count.textContent = buildings.length === 1
      ? 'One building is already recorded on this parcel'
      : buildings.length + ' buildings are already recorded on this parcel';

    sub.textContent = buildings.length === 1
      ? 'Choose it to inspect it, or add another building on this parcel.'
      : 'A parcel may carry several buildings. Choose the one inspected, or add another.';

    buildings.forEach(b => {
      const row = document.createElement('div');
      row.className = 'parcel-row';
      row.dataset.id = b.id;
      if (String(b.id) === idField.value) row.classList.add('is-chosen');

      const facts = [b.owner, b.use_type].filter(Boolean).join(' · ');
      const seen  = b.inspections
        ? b.inspections + (b.inspections === 1 ? ' inspection' : ' inspections')
          + (b.last_seen ? ', last ' + b.last_seen : '')
        : 'not yet inspected';

      row.innerHTML =
        '<div class="parcel-row-main">'
        + '<b></b>'
        + '<span class="parcel-facts"></span>'
        + '<span class="parcel-seen"></span>'
        + '</div>'
        + '<button type="button" class="btn btn-ghost btn-sm parcel-pick">This one</button>';

      row.querySelector('b').textContent = b.full_name || b.name;
      row.querySelector('.parcel-facts').textContent = facts;
      row.querySelector('.parcel-seen').textContent = seen;
      row.querySelector('.parcel-pick').addEventListener('click', () => choose(b));

      /* A record of another kind is still this building - a hotel
         inspected for hygiene and for wastewater is one hotel - so it is
         offered, and said to be of another kind so the officer picking
         it knows that is what they are doing. */
      if (b.same_type === false && b.type_code) {
        const tag = document.createElement('span');
        tag.className = 'parcel-other-type';
        tag.textContent = 'recorded under ' + b.type_code;
        row.querySelector('.parcel-row-main').appendChild(tag);
      }

      list.appendChild(row);
    });

    panel.hidden = false;
  }

  /* 'loud' says what happened whatever the answer - searching, found
     nothing, could not be reached. 'quiet' speaks only when it has
     buildings to offer, and otherwise leaves the form alone.

     The difference matters while the officer is still typing. A parcel
     number's last group runs from one digit to six, so 1/02/13/02/7 is
     already a whole UPI on the way to 1/02/13/02/762 - announcing
     "nothing is recorded on this parcel" at every keystroke would be
     wrong three times before it was right. */
  function ask(volume) {
    const loud  = volume === 'loud';
    const first = upiList.querySelector('.upi-input');
    const upi   = first ? first.value.trim() : '';

    if (!WHOLE_UPI.test(upi)) {
      /* Half a parcel number is worth saying something about only once
         the officer has stopped - never while they are mid-way through
         one. An empty field is not a mistake and says nothing. */
      if (loud && upi !== '') {
        say('That is not a whole parcel number',
            'A UPI reads province / district / sector / cell / parcel — for example 1/02/05/03/4745.',
            false);
      } else {
        panel.hidden = true;
      }
      lastAsked = null;
      return;
    }

    /* A parcel already looked up is not fetched again, whether the
       officer typed past it or pressed the button. The button bypasses
       this only where the panel is not already showing that parcel's
       answer. */
    if (upi === lastAsked && !panel.hidden) return;
    lastAsked = upi;

    if (loud) {
      say('Searching parcel ' + upi + '…', 'Looking for what is already recorded there.', false);
    }

    const query = '?upi=' + encodeURIComponent(upi)
                + (TYPE_CODE ? '&type=' + encodeURIComponent(TYPE_CODE) : '');

    fetch('{{ route('parcel.lookup') }}' + query, {
        headers: { 'Accept': 'application/json' },
      })
      .then(r => r.ok ? r.json() : Promise.reject(new Error('lookup failed')))
      .then(d => render(d.buildings || [], loud))
      /* A lookup that cannot be reached leaves the form usable: it is a
         convenience, and the officer can always type the particulars.
         Said plainly where they were expecting an answer, so a failure
         is not mistaken for an empty parcel. */
      .catch(() => {
        lastAsked = null;          /* so the next attempt really retries */

        if (loud) {
          say('The parcel could not be searched just now',
              'Enter the premises details below — nothing is lost, and the parcel is recorded either way.',
              false);
        } else {
          panel.hidden = true;
        }
      });
  }

  /* ---- When the search runs ----

     Finishing the parcel number searches it, with no button to press.
     "Finished" is the part that needs care: the last group of a UPI is
     one to six digits long, so the pattern matches several times on the
     way to the number the officer means. Waiting out a short pause in
     the typing is what tells a finished number from a half-typed one.

     The pause is the only thing debounced. The button, Enter and
     leaving the field all search at once - the officer has already said
     they are done. */
  const SETTLED_MS = 600;
  let settle = null;

  function searchWhenSettled() {
    clearTimeout(settle);
    settle = setTimeout(() => ask('loud'), SETTLED_MS);
  }

  function searchNow() {
    clearTimeout(settle);
    ask('loud');
  }

  upiList.addEventListener('input', e => {
    if (! e.target.classList.contains('upi-input')) return;

    /* Buildings on screen for a parcel that is being edited no longer
       answer for what is in the field. Cleared as the first keystroke
       lands, rather than left to be picked by mistake. */
    if (! panel.hidden && e.target.value.trim() !== lastAsked) {
      panel.hidden = true;
    }

    searchWhenSettled();
  });

  /* Leaving the field is as plain a statement of "done" as a pause. */
  upiList.addEventListener('blur', e => {
    if (e.target.classList.contains('upi-input')) searchNow();
  }, true);

  if (searchBtn) {
    searchBtn.addEventListener('click', () => {
      /* Pressed deliberately, so it searches even where the panel is
         already showing that parcel - the register may have changed. */
      lastAsked = null;
      searchNow();
    });
  }

  /* Pressing Enter in a parcel field searches it rather than submitting
     a form the officer has barely started. */
  upiList.addEventListener('keydown', e => {
    if (e.key === 'Enter' && e.target.classList.contains('upi-input')) {
      e.preventDefault();
      searchNow();
    }
  });

  /* On load, quietly: a form reopened with a parcel already in it shows
     what stands there, and one opened empty says nothing. */
  ask('quiet');
})();

/* ---------- Photos ---------- */
(function () {
  const MAX = 3;
  const MAX_EDGE = 1600;   /* matches PhotoStore::MAX_EDGE on the server */
  const QUALITY  = 0.82;
  const preview = document.getElementById('photo-preview');
  const note    = document.querySelector('.pd-note');
  let chosen = [];

  /* A phone photograph is eight to twelve megabytes. Shrinking it here
     means it never crosses the network at that size, which on field data
     is the difference between an upload that finishes and one that does
     not. The server compresses too — this only saves the waiting. */
  async function shrink(file) {
    if (!file.type || !file.type.startsWith('image/')) return file;

    /* Orientation matters: a phone records the picture sideways and notes
       how to turn it. createImageBitmap can apply that; where it cannot,
       the original is sent and the server handles both the turning and
       the compressing, rather than risk storing it on its side. */
    if (typeof createImageBitmap !== 'function') return file;

    let bitmap;
    try {
      bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch (e) {
      return file;
    }

    try {
      const longest = Math.max(bitmap.width, bitmap.height);
      if (longest <= MAX_EDGE) { bitmap.close?.(); return file; }

      const scale = MAX_EDGE / longest;
      const w = Math.round(bitmap.width * scale);
      const h = Math.round(bitmap.height * scale);

      const canvas = document.createElement('canvas');
      canvas.width = w;
      canvas.height = h;
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#fff';
      ctx.fillRect(0, 0, w, h);
      ctx.drawImage(bitmap, 0, 0, w, h);
      bitmap.close?.();

      const blob = await new Promise(res => canvas.toBlob(res, 'image/jpeg', QUALITY));
      if (!blob || blob.size >= file.size) return file;

      const name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
      return new File([blob], name, { type: 'image/jpeg', lastModified: Date.now() });
    } catch (e) {
      return file;
    }
  }

  document.querySelectorAll('.photo-input').forEach(input => {
    input.addEventListener('change', async () => {
      const picked = Array.from(input.files).slice(0, Math.max(0, MAX - chosen.length));
      if (!picked.length) return;

      const original = note ? note.textContent : '';
      if (note) note.textContent = 'Preparing ' + picked.length +
        (picked.length === 1 ? ' photograph…' : ' photographs…');

      for (const f of picked) {
        if (chosen.length >= MAX) break;
        chosen.push(await shrink(f));
      }

      if (note) note.textContent = original;
      render();
    });
  });

  /* Captions are kept alongside the files rather than read from the DOM,
     so removing a photograph cannot leave a caption behind on the wrong
     one: the inputs are rebuilt from this list every time. */
  let captions = [];

  function render() {
    preview.innerHTML = '';
    chosen.forEach((f, i) => {
      const d = document.createElement('div');
      d.className = 'ph-thumb';
      const img = document.createElement('img');
      img.src = URL.createObjectURL(f);

      const cap = document.createElement('input');
      cap.type = 'text';
      cap.className = 'ph-cap';
      cap.maxLength = 160;
      /* Submitted in the same order as the files, so caption i belongs to
         photograph i on the server. */
      cap.name = 'photo_captions[]';
      cap.placeholder = 'What this shows';
      cap.value = captions[i] || '';
      cap.oninput = () => { captions[i] = cap.value; };

      const rm = document.createElement('div');
      rm.className = 'ph-del';
      rm.textContent = 'Remove';
      rm.onclick = () => {
        chosen.splice(i, 1);
        captions.splice(i, 1);
        render();
      };

      d.append(img, cap, rm);
      preview.appendChild(d);
    });
    sync();
  }

  function sync() {
    const dt = new DataTransfer();
    chosen.forEach(f => dt.items.add(f));
    const first = document.querySelector('.photo-input');
    first.files = dt.files;
    document.querySelectorAll('.photo-input').forEach((el, i) => { if (i > 0) el.value = ''; });
  }
})();

/* ---------- Progress and scoring ---------- */
(function () {
  const form = document.getElementById('inspection-form');

  /* Read each time rather than captured once: the visible checklist
     changes when the stage does, and a list taken at page load would go
     on counting the set that is no longer in use. */
  const itemsNow = () => Array.from(activeSet(form).querySelectorAll('.chk-item'));

  function refresh() {
    const items = itemsNow();
    let yes = 0, no = 0, na = 0, earned = 0, possible = 0;

    items.forEach(item => {
      const checked = item.querySelector('input[type=radio]:checked');
      const weight = parseFloat(item.dataset.weight) || 0;
      item.querySelectorAll('.sbtn').forEach(b => b.classList.toggle('on', b.querySelector('input').checked));

      /* The row carries the answer as well as the button, so a section
         reads down its edge instead of button by button, and the two
         answers not chosen step back. */
      item.classList.toggle('is-answered', !! checked);
      ['yes', 'no', 'na'].forEach(v =>
        item.classList.toggle('ans-' + v, !! checked && checked.value === v));

      if (!checked) return;
      if (checked.value === 'yes') { yes++; earned += weight; possible += weight; }
      else if (checked.value === 'no') { no++; possible += weight; }
      else { na++; }
    });

    const done = yes + no + na;
    document.getElementById('pb-done').textContent = done;

    /* The total follows the visible checklist. Printed once at render it
       stayed at whichever stage sorted first, so superstructure read
       "44 of 26". */
    const total = document.getElementById('pb-total');
    if (total) total.textContent = items.length;
    document.getElementById('pb-fill').style.width = items.length ? (100 * done / items.length) + '%' : '0';
    document.getElementById('t-yes').textContent = yes;
    document.getElementById('t-no').textContent = no;
    document.getElementById('t-na').textContent = na;
    const score = document.getElementById('t-score');
    if (score) score.textContent = possible > 0 ? Math.round(100 * earned / possible) + '%' : '\u2014';

    activeSet(form).querySelectorAll('.chk-section').forEach(sec => {
      const n = sec.querySelectorAll('.chk-item input[type=radio]:checked').length;
      const el = sec.querySelector('.sec-done');
      if (el) el.textContent = n;
    });
  }

  /* The tallies follow the stage: switching swaps which checklist is in
     use, and the figures must follow at once rather than on the next
     click. */
  document.addEventListener('stage:changed', refresh);

  form.addEventListener('change', e => { if (e.target.type === 'radio') refresh(); });

  let dirty = false;
  form.addEventListener('input', () => { dirty = true; });
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

  refresh();
})();
</script>


{{-- mandatory-checklist --}}


<div class="gap-banner" id="gap-banner">
  <span id="gap-text"></span>
  <button type="button" id="gap-jump">Go to first</button>
</div>

<script>
(function () {
  var form   = document.getElementById('inspection-form');
  var banner = document.getElementById('gap-banner');
  var text   = document.getElementById('gap-text');

  function unanswered() {
    return Array.from(activeSet(form).querySelectorAll('.chk-item'))
      .filter(function (i) { return !i.querySelector('input[type=radio]:checked'); });
  }

  function mark() {
    var gaps = unanswered();

    activeSet(form).querySelectorAll('.chk-item').forEach(function (i) { i.classList.remove('unanswered'); });
    gaps.forEach(function (i) { i.classList.add('unanswered'); });

    activeSet(form).querySelectorAll('.chk-section').forEach(function (sec) {
      var n = Array.from(sec.querySelectorAll('.chk-item'))
        .filter(function (i) { return !i.querySelector('input[type=radio]:checked'); }).length;
      var head = sec.querySelector('.sec-head');
      if (head) head.classList.toggle('has-gap', n > 0);
    });

    return gaps;
  }

  document.getElementById('gap-jump').addEventListener('click', function () {
    var first = form.querySelector('.chk-item.unanswered');
    if (first) {
      first.scrollIntoView({ behavior: 'smooth', block: 'center' });
      banner.style.display = 'none';
    }
  });

  form.addEventListener('change', function (e) {
    if (e.target.type === 'radio' && banner.style.display === 'flex') {
      if (mark().length === 0) banner.style.display = 'none';
    }
  });

  form.addEventListener('submit', function (e) {
    var completing = document.activeElement && document.activeElement.value === 'complete';
    if (!completing) return;

    var gaps = mark();
    if (gaps.length === 0) return;

    e.preventDefault();
    text.textContent = gaps.length + ' checklist ' +
      (gaps.length === 1 ? 'item still needs' : 'items still need') +
      ' an answer. Save as draft if you need to finish later.';
    banner.style.display = 'flex';
    gaps[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
  });
})();
</script>


{{-- GPS and validation --}}


<script>
/* ---------- GPS ---------- */
(function () {
  var lat  = document.getElementById('latitude');
  var lng  = document.getElementById('longitude');
  var note = document.getElementById('gps-note');
  var btn  = document.getElementById('gps-capture');

  /* Kigali sits between roughly -2.10 and -1.85 latitude, 29.95 and
     30.20 longitude. A value far outside that is a typing slip — most
     often the two swapped, or a missing minus sign. */
  function check() {
    var a = parseFloat(lat.value), b = parseFloat(lng.value);
    if (isNaN(a) && isNaN(b)) { note.className = 'gps-note'; note.textContent = 'Capture uses this device\'s position, or type the coordinates if you have them.'; return; }

    if (isNaN(a) || isNaN(b)) {
      note.className = 'gps-note bad';
      note.textContent = 'Both latitude and longitude are needed.';
      return;
    }

    if (a > 0 && b < 0) {
      note.className = 'gps-note bad';
      note.textContent = 'These look swapped. In Kigali latitude is negative, longitude positive.';
      return;
    }

    if (a < -2.4 || a > -1.6 || b < 29.6 || b > 30.5) {
      note.className = 'gps-note bad';
      note.textContent = 'That position is outside Kigali. Check the figures.';
      return;
    }

    note.className = 'gps-note ok';
    note.textContent = 'Position accepted.';
  }

  lat.addEventListener('input', check);
  lng.addEventListener('input', check);
  check();

  btn.addEventListener('click', function () {
    if (!navigator.geolocation) {
      note.className = 'gps-note bad';
      note.textContent = 'This device cannot report its position. Type the coordinates instead.';
      return;
    }

    btn.disabled = true;
    btn.textContent = 'Locating…';
    note.className = 'gps-note';
    note.textContent = 'Reading position…';

    navigator.geolocation.getCurrentPosition(function (p) {
      lat.value = p.coords.latitude.toFixed(6);
      lng.value = p.coords.longitude.toFixed(6);
      btn.disabled = false;
      btn.textContent = 'Capture';
      check();
      note.textContent = 'Captured to within about ' + Math.round(p.coords.accuracy) + ' m.';
    }, function () {
      btn.disabled = false;
      btn.textContent = 'Capture';
      note.className = 'gps-note bad';
      note.textContent = 'Could not read the position. Type the coordinates instead.';
    }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 });
  });
})();
</script>

<script>
  /* Compliant means nothing else applies, so it cannot sit alongside
     another decision - checking it clears the rest, and checking any
     other unchecks it. Mirrors the server-side rule in
     InspectionController::validated(); this is only the convenience of
     not having to submit the form to find out. */
  document.querySelectorAll('.dchk-input').forEach(function (box) {
    box.addEventListener('change', function () {
      var boxes = document.querySelectorAll('.dchk-input');
      if (this.dataset.compliant === '1') {
        if (this.checked) boxes.forEach(function (b) { if (b !== box) b.checked = false; });
      } else if (this.checked) {
        boxes.forEach(function (b) { if (b.dataset.compliant === '1') b.checked = false; });
      }
    });
  });
</script>

<script>
/* Whether the letter question is open, kept in step with the decision
   as it is chosen.

   Open where the team checked Incompliant and nothing else, on a
   category a letter can answer. Mirrors Inspection::letterIsOptional()
   and the validator that holds the form to it - this is only the
   convenience of seeing the question appear rather than being refused
   on submit.

   The answer is cleared whenever the question closes, so a team that
   ticked "no letter is needed" and then added a fine cannot submit a
   waiver underneath it. The server clears it too
   (InspectionController::letterAnswer()); neither relies on the other. */
(function () {
  var block = document.getElementById('letter-question');
  if (!block) return;

  var boxes = document.querySelectorAll('.dchk-input');
  var stage = document.getElementById('building_status')
           || document.querySelector('[name="building_status"]');

  function open() {
    /* Substructure work is never answered by a letter, whichever of its
       four decisions was recorded, so there is nothing to decide - the
       same rule that hides the sanctions from its decision set. */
    if (block.dataset.substructureHides === '1' && stage
        && String(stage.value).toLowerCase() === 'substructure') {
      return false;
    }

    var checked = Array.prototype.filter.call(boxes, function (b) {
      return b.checked && !b.disabled;
    });

    return checked.length === 1 && checked[0].value === 'incompliant';
  }

  function apply() {
    var on = open();
    block.style.display = on ? '' : 'none';

    if (!on) {
      block.querySelectorAll('.lreq-input').forEach(function (r) { r.checked = false; });
    }
  }

  boxes.forEach(function (b) { b.addEventListener('change', apply); });
  if (stage) { stage.addEventListener('change', apply); }

  /* The stage toggle enables and disables the decision checkboxes
     themselves, and does so after its own change handler - so the
     question is re-asked once that has settled rather than reading a
     set that is still being rewritten. */
  document.addEventListener('stage:changed', apply);

  apply();
})();
</script>

@endsection

@push('styles')
<style>
    .team-row{display:grid;grid-template-columns:1.1fr 1.4fr 1fr auto;gap:9px 9px;margin-bottom:9px;align-items:center}
    @media(max-width:760px){.team-row{grid-template-columns:1fr}}
    .team-row:first-child .team-remove{visibility:hidden}

    .decision-set{display:flex;flex-wrap:wrap;gap:8px 18px;padding:12px 14px;
                  border:1px solid var(--border)}
    .dchk{display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;white-space:nowrap}
    .dchk input{margin:0}

    /* The account note is a fifth element in a four-column grid — it
       spans the full row on its own line beneath the fields, rather
       than being squeezed into whichever column it would otherwise
       fall into. */
    .team-account-note{grid-column:1/-1;font-size:11px;color:var(--tertiary);
                        font-style:italic;margin-top:-4px}
    .fi:disabled{background:var(--canvas);color:var(--tertiary)}
    .fi:disabled{background:var(--canvas);color:var(--tertiary)}
    .team-account-note{grid-column:1/-1;font-size:11px;color:var(--tertiary);font-style:italic;margin-top:-4px}
  </style>
<style>
  /* ---- Step sections ---- */
  .step{background:#fff;border:1px solid var(--line);border-radius:10px;margin-bottom:18px;
        box-shadow:var(--sh);overflow:hidden}
  /* A step holding something sticky cannot clip: overflow on an ancestor
     pins a sticky child in place. So the checklist step rounds its own
     bar instead of relying on the card to crop it. */
  .step.is-open{overflow:visible}
  .step.is-open > .step-bar{border-radius:9px 9px 0 0}
  .step.is-open > .chk-section:last-child,
  .step.is-open > .stage-set:last-child .chk-section:last-of-type{
    border-radius:0 0 9px 9px;overflow:hidden}
  .step-bar{background:var(--blue);color:#fff;padding:13px 20px;font-size:14.5px;font-weight:700;
            letter-spacing:-.01em;display:flex;align-items:center;gap:11px}
  .step-no{display:inline-flex;align-items:center;justify-content:center;width:25px;height:25px;
           border-radius:6px;background:var(--gold);color:var(--blue);font-size:13px;font-weight:800}
  .opt{margin-left:auto;font-size:11px;font-weight:600;opacity:.85;letter-spacing:.03em}
  .step-body{padding:20px 22px}

  .sub-head{font-size:11.5px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;
            color:var(--blue);margin:22px 0 12px;padding-bottom:6px;border-bottom:1px solid var(--line);
            display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
  /* The first group in a section needs no gap above it: the step bar is
     already the rule it would be separating itself from. */
  .sub-head.is-first{margin-top:0}
  .sub-note{font-size:11.5px;font-weight:500;text-transform:none;letter-spacing:0;color:var(--muted)}

  /* ---- Fields ---- */
  .fgrid{display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}
  .fgrid .f2{grid-column:span 2}
  /* A second row of fields under the same heading, spaced as the grid
     spaces its own columns rather than by an inline margin. Three
     fgrids carried a hand-written margin-top; they do not now. */
  .fgrid + .fgrid.fgrid-next{margin-top:15px}
  @media(max-width:660px){.fgrid .f2{grid-column:span 1}}
  .fl{display:block;font-family:var(--f-head);font-size:11.5px;font-weight:700;
      letter-spacing:.06em;text-transform:uppercase;
      color:var(--muted);margin-bottom:5px}
  .req{color:var(--red)}
  /* Montserrat, not the inherited body serif.

     body is Merriweather, so font-family:inherit put every UPI, every
     telephone number and every premises name into a serif at 14px. A
     serif is for reading paragraphs; it is the wrong face for typing
     figures into, and 1, l and 7 are the characters it costs most. The
     rest of the application's chrome is already Montserrat. */
  .fi{width:100%;padding:10px 12px;border:1px solid #C9D0D9;border-radius:7px;
      font-size:14px;font-family:var(--f-head);background:#fff;color:var(--ink)}
  .fi:focus{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(15,92,140,.16)}
  .fi:invalid:not(:placeholder-shown){border-color:var(--red)}
  .fi.sm{padding:7px 10px;font-size:12.5px}
  textarea.fi{resize:vertical;line-height:1.6}
  .hint{font-family:var(--f-head);font-size:12px;color:var(--muted);margin-top:5px;line-height:1.5}

  /* ---- UPI rows ---- */
  .upi-row{display:flex;gap:8px;margin-bottom:8px;align-items:center}
  .upi-input{font-variant-numeric:tabular-nums;letter-spacing:.02em}
  .upi-remove{padding:8px 12px;font-size:16px;line-height:1;color:var(--muted)}
  .upi-row:first-child .upi-remove{visibility:hidden}
  .upi-tools{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-top:4px}
  .upi-warn{color:#8A6D00;font-weight:600}

  /* ---- Zoning, as a grid of codes ----
     A premises may span more than one, so these are checkboxes. Thirty
     codes in a scrolling multiple-select hides all but a few of them. */
  .zone-head{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;margin-bottom:10px;
    font-family:var(--f-head);font-size:11.5px;font-weight:700;letter-spacing:.06em;
    text-transform:uppercase;color:var(--muted)}
  .zone-count{margin-left:auto;font-size:11.5px;font-weight:700;letter-spacing:0;
    text-transform:none;color:var(--blue)}
  .zone-grid{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(215px,1fr))}
  .zone-group{border:1px solid var(--line);border-radius:8px;padding:9px 10px;background:#FCFDFE}
  .zone-group-name{font-family:var(--f-head);font-size:11px;font-weight:800;letter-spacing:.07em;
    text-transform:uppercase;color:var(--blue);margin-bottom:6px}
  .zone-opt{display:flex;align-items:baseline;gap:7px;padding:5px 7px;border-radius:6px;
    cursor:pointer;font-size:12.5px;line-height:1.4;color:var(--ink)}
  .zone-opt:hover{background:#EEF3FA}
  .zone-opt input{margin:0;accent-color:var(--blue);flex:0 0 auto;position:relative;top:2px}
  .zone-opt b{font-family:var(--f-head);font-size:12px;font-weight:800;color:var(--blue);
    flex:0 0 auto;min-width:30px}
  .zone-opt span{color:var(--ink)}
  .zone-opt.on{background:#E8F1FB;box-shadow:inset 0 0 0 1px var(--blue)}
  /* A wetland code is the one that carries a consequence of its own: a
     petrol station sited in one closes permanently however it scores. */
  .zone-opt.is-wetland b{color:#8A4B00}
  .zone-opt.is-wetland.on{background:#FFF4E6;box-shadow:inset 0 0 0 1px #8A4B00}

  /* ---- Buildings already on the parcel ----
     Shown where a typed UPI already carries premises, so the officer
     picks the building inspected instead of describing one afresh. */
  .parcel-panel{border:1px solid #D9C98A;background:#FFFBEF;border-radius:9px;
    padding:14px 16px;margin-bottom:18px}
  .parcel-head{display:flex;flex-direction:column;gap:3px;margin-bottom:10px}
  .parcel-head b{font-size:13.5px;color:#6B5600}
  .parcel-list{display:flex;flex-direction:column;gap:7px;margin-bottom:9px}
  .parcel-row{display:flex;align-items:center;justify-content:space-between;gap:12px;
    background:#fff;border:1px solid var(--line);border-radius:7px;padding:9px 12px}
  .parcel-row.is-chosen{border-color:var(--blue);box-shadow:0 0 0 2px rgba(15,92,140,.12)}
  .parcel-row-main{display:flex;flex-direction:column;gap:2px;min-width:0}
  .parcel-row-main b{font-size:13.5px}
  .parcel-facts{font-size:12px;color:var(--ink)}
  .parcel-seen{font-size:11.5px;color:var(--muted)}
  .parcel-pick{white-space:nowrap}
  /* A record of another kind is still this building, and says so. */
  .parcel-other-type{font-size:11.5px;color:#6B5600;background:#FFF4D6;
    border-radius:4px;padding:1px 6px;margin-top:3px;align-self:flex-start}
  #parcel-new.is-chosen{border-color:var(--blue);color:var(--blue);font-weight:600}
  /* What was carried over from the parcel, and the names already taken
     on it. Shown only once "a new building" is chosen. */
  .parcel-new-note{margin-top:9px;font-size:11.5px;line-height:1.6;color:#6B5600}
  .parcel-new-taken{margin-top:4px;font-weight:600}

  /* ---- Progress ---- */
  /* Inside the checklist step now, so it is a band across the top of it
     rather than a floating card: no border of its own, no shadow, no
     rounding, and it still follows the scroll. */
  .progress-bar{position:sticky;top:var(--topbar-h);z-index:60;background:#FBFCFE;
    border-bottom:1px solid var(--line);padding:11px 20px;
    display:flex;align-items:center;gap:16px;flex-wrap:wrap}
  .pb-left{font-size:12.5px;color:var(--muted);white-space:nowrap}
  .pb-track{flex:1;min-width:110px;height:8px;background:#EEF1F5;border-radius:5px;overflow:hidden}
  .pb-fill{height:100%;width:0;background:var(--blue);border-radius:5px;transition:width .3s}
  .pb-right{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
  .tally{font-size:11px;font-weight:600;color:var(--muted)}
  .tally b{font-size:13px;margin-left:3px}
  .tally.yes b{color:var(--green)} .tally.no b{color:var(--red)} .tally.na b{color:var(--muted)}
  .score{font-size:16px;font-weight:800;color:var(--blue);font-variant-numeric:tabular-nums}

  /* ---- Checklist ----

     The sections are bands inside the checklist step, not cards of their
     own. They were cards - white, bordered, shadowed, rounded - which
     was right while they sat loose on the page, and wrong the moment the
     step box was closed around them: a card inside a card, with two
     borders and two shadows between every section and the next. */
  .chk-section{background:#fff;margin:0;border-top:1px solid var(--line)}
  .chk-section:first-of-type{border-top:none}
  .sec-head{display:flex;justify-content:space-between;align-items:center;gap:12px;
    background:#EDF2FC;color:var(--blue);padding:12px 20px;font-size:13.5px;font-weight:700;
    border-bottom:1px solid #DCE5F7}
  .sec-no{display:inline-flex;align-items:center;justify-content:center;width:23px;height:23px;
    border-radius:6px;background:var(--blue);color:#fff;font-size:11.5px;margin-right:9px}
  .sec-count{font-size:11.5px;font-weight:700;color:var(--muted);font-variant-numeric:tabular-nums}
  .chk-item{display:grid;grid-template-columns:1fr auto;gap:8px 16px;padding:12px 20px;
            border-top:1px solid #F1F3F6;align-items:start}
  .chk-item:first-of-type{border-top:none}
  .chk-item.carried{background:#FEFBF2}
  .ci-label{font-size:14px;line-height:1.55;color:var(--ink)}
  .wt{display:inline-block;margin-left:8px;font-size:11px;font-weight:800;color:var(--blue);
      background:#EDF2FC;padding:1px 7px;border-radius:10px;vertical-align:1px}
  .carried-tag{display:inline-block;margin-left:7px;font-size:11px;font-weight:800;
    letter-spacing:.05em;text-transform:uppercase;color:#6B5600;background:#FFF4D6;
    padding:2px 7px;border-radius:10px;vertical-align:1px}
  .ci-status{display:flex;gap:6px;flex-shrink:0}
  .ci-comment{grid-column:1/-1}
  .sbtn{border:1px solid #C9D0D9;background:#fff;color:var(--muted);
        font-family:var(--f-head);font-size:12px;font-weight:700;
        padding:8px 15px;border-radius:6px;cursor:pointer;min-width:52px;text-align:center;
        transition:background .12s,border-color .12s,color .12s;user-select:none;
        position:relative}
  .sbtn input{position:absolute;opacity:0;width:0;height:0}
  .sbtn:hover{background:#F6F8FB;border-color:#B9C1CD}
  /* Keyboard users get the same ring every other control on the form
     has. The radio inside is visually hidden, so the focus had nowhere
     to show and tabbing through a hundred questions was invisible. */
  .sbtn:focus-within{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(15,92,140,.14)}
  .sbtn.s-yes.on{background:#E4F5EA;border-color:var(--green);color:#00612B}
  .sbtn.s-no.on {background:#FDE8E6;border-color:var(--red);color:var(--red)}
  .sbtn.s-na.on {background:#F1F3F6;border-color:#9AA1AC;color:#4A5361}
  /* The chosen one is the one that reads as pressed. Three buttons of
     near-equal weight left the eye to find the tinted one; the unchosen
     two now step back once an answer is given. */
  .chk-item.is-answered .sbtn:not(.on){opacity:.5}
  .chk-item.is-answered .sbtn:not(.on):hover{opacity:1}

  /* And the row says so too, so a section can be scanned down its edge
     rather than read button by button. */
  .chk-item.is-answered{background:#FCFDFE}
  .chk-item.ans-yes{box-shadow:inset 3px 0 0 var(--green)}
  .chk-item.ans-no {box-shadow:inset 3px 0 0 var(--red)}
  .chk-item.ans-na {box-shadow:inset 3px 0 0 #9AA1AC}

  /* ---- Photos ---- */
  .photo-drop{border:2px dashed #D3D8E0;border-radius:10px;padding:22px;text-align:center;background:#FAFBFC}
  .pd-actions{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-bottom:10px}
  .pd-actions .btn{cursor:pointer}
  .pd-note{font-size:11.5px;color:var(--muted)}
  .photo-preview,.photo-existing{display:flex;gap:12px;flex-wrap:wrap;margin-top:16px;justify-content:center}
  .ph-thumb{width:132px;border:1px solid var(--line);border-radius:8px;overflow:hidden;background:#fff}
  .ph-thumb img{width:100%;height:96px;object-fit:cover;display:block}
  .ph-del{display:block;padding:6px;font-size:11px;color:var(--red);cursor:pointer;text-align:center}
  /* The caption the report prints under the photograph. */
  .ph-cap{display:block;width:100%;box-sizing:border-box;border:none;
          border-top:1px solid var(--line);padding:6px;font-size:11.5px;
          font-family:inherit;color:var(--ink);text-align:center;background:#fff}
  .ph-cap:focus{outline:none;background:#F7F9FC}
  .ph-name{padding:6px;font-size:11.5px;color:var(--muted);text-align:center;
           white-space:nowrap;overflow:hidden;text-overflow:ellipsis}


    .prohibited{display:inline-block;margin-left:8px;font-size:11px;font-weight:800;
    letter-spacing:.05em;text-transform:uppercase;color:#B71C1C;background:#FDECEA;
    padding:2px 7px;vertical-align:1px}

  /* ---- Save bar ---- */
  .save-bar{position:sticky;bottom:0;background:#fff;border:1px solid var(--line);
    border-radius:10px;padding:14px 20px;display:flex;justify-content:space-between;
    align-items:center;gap:16px;flex-wrap:wrap;box-shadow:0 -3px 14px rgba(16,24,40,.07)}
  .sb-note{font-size:12px;color:var(--muted);flex:1;min-width:200px}
  .sb-actions{display:flex;gap:9px}

  @media(max-width:700px){
    .chk-item{grid-template-columns:1fr}
    .ci-status{justify-content:flex-start}
    .progress-bar{position:static}
    .step-body{padding:16px 14px}
  }
</style>
<style>
  .chk-item.unanswered{background:#FFF6F5;box-shadow:inset 3px 0 0 var(--red)}
  .chk-item.unanswered .ci-label{font-weight:600}
  .sec-head.has-gap{background:#FDECEA;color:var(--red);border-bottom-color:#F6C9C4}
  .sec-head.has-gap .sec-no{background:var(--red)}
  .gap-banner{position:fixed;left:50%;bottom:96px;transform:translateX(-50%);
    background:var(--red);color:#fff;padding:12px 20px;border-radius:9px;font-size:13.5px;
    font-weight:600;box-shadow:0 6px 20px rgba(0,0,0,.22);z-index:200;max-width:90vw;
    display:none;align-items:center;gap:14px}
  .gap-banner button{background:rgba(255,255,255,.2);border:1px solid rgba(255,255,255,.4);
    color:#fff;border-radius:6px;padding:5px 12px;font:600 12px inherit;font-family:inherit;cursor:pointer}
</style>
<style>
  .chk-item.unanswered{background:#FFF6F5;box-shadow:inset 3px 0 0 var(--red)}
  .chk-item.unanswered .ci-status .sbtn{border-color:#EFA9A1}
  .item-flag{display:block;margin-top:6px;font-size:11.5px;font-weight:600;color:var(--red)}
  .sec-head.has-gap{background:#FDECEA;color:var(--red);border-bottom-color:#F6C9C4}
  .sec-head.has-gap .sec-no{background:var(--red)}


  /* New GPS styles */
  /* Spaced above, not below: it follows the district/sector/cell grid and
     the next thing under it is a sub-head, which brings its own gap. The
     bottom margin left a dead band before that rule. */
  .gps-block{margin-top:15px;background:#FAFBFC;border:1px solid var(--line);
             border-radius:9px;padding:13px 15px}
  .gps-head{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;margin-bottom:10px;
            font-size:11.5px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
            color:var(--muted)}
  .gps-row{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap}
  .gps-field{flex:1;min-width:130px}
  .gps-field input{font-variant-numeric:tabular-nums;letter-spacing:.02em}
  .gps-field span{display:block;font-family:var(--f-head);font-size:11px;font-weight:600;
                  letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:5px}
  .gps-note{font-size:12px;color:var(--body-text);margin-top:7px}
  .gps-note.bad{color:var(--danger)}
  .gps-note.ok{color:var(--success)}
</style>
@endpush