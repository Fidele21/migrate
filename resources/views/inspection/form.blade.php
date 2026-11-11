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

      <div class="fgrid">
        <div class="f2">
          <label class="fl">{{ $isProject ? 'Project Name' : 'Premises name' }} <span class="req">*</span></label>
          <input class="fi" name="name" required value="{{ old('name', $entity->name ?? '') }}">
        </div>
        <div>
          <label class="fl">Date of inspection <span class="req">*</span></label>
          <input class="fi" type="date" name="inspection_date" required max="{{ date('Y-m-d') }}"
                 value="{{ old('inspection_date', optional($inspection)->inspection_date?->format('Y-m-d') ?? date('Y-m-d')) }}">
        </div>
        <div>
          <label class="fl">Owner <span class="req">*</span></label>
          <input class="fi" name="owner" required value="{{ old('owner', $entity->owner ?? '') }}">
        </div>
        <div>
          <label class="fl">Telephone <span class="req">*</span></label>
          <input class="fi" name="telephone" required placeholder="07XXXXXXXX"
                 value="{{ old('telephone', $entity->telephone ?? '') }}">
        </div>
        <div>
          <label class="fl">Email</label>
          <input class="fi" type="email" name="email"
                 value="{{ old('email', $entity->email ?? '') }}">
          {{-- Optional, and the hint no longer claims otherwise: nothing is
               sent to this address. Enforcement letters go out on paper,
               and the column is displayed and no more. --}}
          <div class="hint">Where one is known.</div>
        </div>
      </div>

      {{-- ---- Parcels ---- --}}
      <div class="sub-head">
        Parcel identifiers <span class="req">*</span>
        <span class="sub-note">A premises may span more than one parcel</span>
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
        <span class="hint" id="upi-hint">Format: province / district / sector / cell / parcel. Kigali parcels begin with 1.</span>
      </div>

      {{-- ---- Zoning and use ---- --}}
      <div class="fgrid" style="margin-top:18px">
        <div>
          <label class="fl">Zoning <span class="req">*</span></label>
          <select class="fi" name="zoning" required>
            <option value="">Select a zone</option>
            @foreach(config('zoning') as $group => $codes)
              <optgroup label="{{ $group }}">
                @foreach($codes as $code => $label)
                  <option value="{{ $code }}" @selected(old('zoning', $entity->zoning ?? '') === $code)>
                    {{ $code }} &mdash; {{ $label }}
                  </option>
                @endforeach
              </optgroup>
            @endforeach
          </select>
        </div>
        <div>
          <label class="fl">Use <span class="req">*</span></label>
          <input class="fi" name="use_type" required list="uses"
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

      {{-- ---- Location (district/sector/cell) ---- --}}
      <div class="sub-head">Location <span class="req">*</span></div>

      <div class="fgrid">
        <div>
          <label class="fl">District <span class="req">*</span></label>
          <select class="fi" name="district" id="district" required>
            <option value="">Select district</option>
            @foreach(array_keys(config('kigali')) as $d)
              <option value="{{ $d }}" @selected(old('district', $entity->district ?? auth()->user()->district?->name) === $d)>{{ $d }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label class="fl">Sector <span class="req">*</span></label>
          <select class="fi" name="sector" id="sector" required>
            <option value="">Select sector</option>
          </select>
        </div>
        <div>
          <label class="fl">Cell <span class="req">*</span></label>
          <select class="fi" name="cell" id="cell" required>
            <option value="">Select cell</option>
          </select>
        </div>
      </div>

      {{-- ---- GPS coordinates (replaced block) ---- --}}
      <div class="gps-block">
        <label>Location</label>

        <div class="gps-row">
          <div class="gps-field">
            <span>Latitude</span>
            <input type="text" name="latitude" id="latitude" inputmode="decimal"
                   placeholder="-1.9441" value="{{ old('latitude', $entity->latitude ?? '') }}">
          </div>

          <div class="gps-field">
            <span>Longitude</span>
            <input type="text" name="longitude" id="longitude" inputmode="decimal"
                   placeholder="30.0619" value="{{ old('longitude', $entity->longitude ?? '') }}">
          </div>

          <button type="button" class="btn btn-ghost" id="gps-capture">Capture</button>
        </div>

        <div class="gps-note" id="gps-note">
          Capture uses this device's position, or type the coordinates if you have them.
        </div>
      </div>

    </div>
  </div>
@include('partials.construction-fields')
@include('partials.wastewater-fields')
  @if($template)

  {{-- ═══════════ 2. CHECKLIST ═══════════ --}}
  <div class="step">
    <div class="step-bar"><span class="step-no">2</span> Assessment Checklist</div>
  </div>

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
      <span class="score" id="t-score">&mdash;</span>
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
            @if($item->max_score > 0)<span class="wt">{{ rtrim(rtrim(number_format((float) $item->max_score, 2), '0'), '.') }}</span>@endif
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
    <div class="step-bar"><span class="step-no">5</span> Findings</div>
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
      </div>
    </div>
  </div>
{{-- ═══════════ 5. INSPECTION TEAM ═══════════ --}}
  <div class="step" id="team-block">
    <div class="step-bar"><span class="step-no">4</span> Inspection Team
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

    document.dispatchEvent(new Event('stage:changed'));
  }

  sel.addEventListener('change', apply);
  apply();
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
    document.getElementById('t-score').textContent = possible > 0 ? Math.round(100 * earned / possible) + '%' : '\u2014';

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
  .step-bar{background:var(--blue);color:#fff;padding:13px 20px;font-size:14.5px;font-weight:700;
            letter-spacing:-.01em;display:flex;align-items:center;gap:11px}
  .step-no{display:inline-flex;align-items:center;justify-content:center;width:25px;height:25px;
           border-radius:6px;background:var(--gold);color:var(--blue);font-size:13px;font-weight:800}
  .opt{margin-left:auto;font-size:11px;font-weight:600;opacity:.85;letter-spacing:.03em}
  .step-body{padding:20px 22px}

  .sub-head{font-size:11px;font-weight:800;letter-spacing:.09em;text-transform:uppercase;
            color:var(--blue);margin:22px 0 12px;padding-bottom:6px;border-bottom:1px solid var(--line);
            display:flex;align-items:baseline;gap:10px}
  .sub-note{font-size:10.5px;font-weight:500;text-transform:none;letter-spacing:0;color:var(--muted)}

  /* ---- Fields ---- */
  .fgrid{display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}
  .fgrid .f2{grid-column:span 2}
  @media(max-width:660px){.fgrid .f2{grid-column:span 1}}
  .fl{display:block;font-size:10.5px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
      color:var(--muted);margin-bottom:5px}
  .req{color:var(--red)}
  .fi{width:100%;padding:10px 12px;border:1px solid #D3D8E0;border-radius:7px;
      font-size:14px;font-family:inherit;background:#fff;color:var(--ink)}
  .fi:focus{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(0,51,160,.11)}
  .fi:invalid:not(:placeholder-shown){border-color:var(--red)}
  .fi.sm{padding:7px 10px;font-size:12.5px}
  textarea.fi{resize:vertical;line-height:1.6}
  .hint{font-size:11.5px;color:var(--muted);margin-top:5px}

  /* ---- UPI rows ---- */
  .upi-row{display:flex;gap:8px;margin-bottom:8px;align-items:center}
  .upi-input{font-variant-numeric:tabular-nums;letter-spacing:.02em}
  .upi-remove{padding:8px 12px;font-size:16px;line-height:1;color:var(--muted)}
  .upi-row:first-child .upi-remove{visibility:hidden}
  .upi-tools{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-top:4px}
  .upi-warn{color:#8A6D00;font-weight:600}

  /* ---- Progress ---- */
  .progress-bar{position:sticky;top:var(--topbar-h);z-index:60;background:#fff;
    border:1px solid var(--line);border-radius:10px;padding:12px 18px;margin-bottom:16px;
    display:flex;align-items:center;gap:16px;flex-wrap:wrap;box-shadow:var(--sh)}
  .pb-left{font-size:12.5px;color:var(--muted);white-space:nowrap}
  .pb-track{flex:1;min-width:110px;height:8px;background:#EEF1F5;border-radius:5px;overflow:hidden}
  .pb-fill{height:100%;width:0;background:var(--blue);border-radius:5px;transition:width .3s}
  .pb-right{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
  .tally{font-size:11px;font-weight:600;color:var(--muted)}
  .tally b{font-size:13px;margin-left:3px}
  .tally.yes b{color:var(--green)} .tally.no b{color:var(--red)} .tally.na b{color:var(--muted)}
  .score{font-size:16px;font-weight:800;color:var(--blue);font-variant-numeric:tabular-nums}

  /* ---- Checklist ---- */
  .chk-section{background:#fff;border:1px solid var(--line);border-radius:10px;
               margin-bottom:16px;box-shadow:var(--sh);overflow:hidden;padding:0 0 6px}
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
  .ci-label{font-size:13.5px;line-height:1.5}
  .wt{display:inline-block;margin-left:8px;font-size:10px;font-weight:800;color:var(--blue);
      background:#EDF2FC;padding:1px 7px;border-radius:10px;vertical-align:1px}
  .carried-tag{display:inline-block;margin-left:7px;font-size:9.5px;font-weight:800;
    letter-spacing:.05em;text-transform:uppercase;color:#8A6D00;background:#FFF4D6;
    padding:2px 7px;border-radius:10px;vertical-align:1px}
  .ci-status{display:flex;gap:5px}
  .ci-comment{grid-column:1/-1}
  .sbtn{border:1px solid #D3D8E0;background:#fff;color:var(--muted);font-size:11px;font-weight:700;
        padding:7px 14px;border-radius:6px;cursor:pointer;min-width:48px;text-align:center;
        transition:all .12s;user-select:none}
  .sbtn input{position:absolute;opacity:0;width:0;height:0}
  .sbtn:hover{background:#F6F8FB}
  .sbtn.s-yes.on{background:#E4F5EA;border-color:var(--green);color:#00612B}
  .sbtn.s-no.on {background:#FDE8E6;border-color:var(--red);color:var(--red)}
  .sbtn.s-na.on {background:#F1F3F6;border-color:#9AA1AC;color:#4A5361}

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
          border-top:1px solid var(--line);padding:6px;font-size:10.5px;
          font-family:inherit;color:var(--ink);text-align:center;background:#fff}
  .ph-cap:focus{outline:none;background:#F7F9FC}
  .ph-name{padding:6px;font-size:10.5px;color:var(--muted);text-align:center;
           white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
           
    
    .prohibited{display:inline-block;margin-left:8px;font-size:9.5px;font-weight:800;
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
  .gps-block{margin-bottom:18px}
  .gps-row{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap}
  .gps-field{flex:1;min-width:130px}
  .gps-field span{display:block;font-family:var(--f-head);font-size:9.5px;font-weight:600;
                  letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:5px}
  .gps-note{font-size:12px;color:var(--body-text);margin-top:7px}
  .gps-note.bad{color:var(--danger)}
  .gps-note.ok{color:var(--success)}
</style>
@endpush