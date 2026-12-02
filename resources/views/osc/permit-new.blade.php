@extends('layouts.app')
@section('title', 'Load a permit')

@section('content')

{{--
  Loading a permit the One Stop Center has given.

  The parcel is asked for first and asked for whole, because everything
  in this portal is found by it: half a UPI matches a good part of the
  city, and a permit filed against a fragment is a permit nobody can
  find again. What stands on the parcel is shown as it is typed, so the
  officer can see whether this platform already knows the plot before
  they fill in the rest.

  Nothing here is required but the four facts that make a permit a
  permit: the parcel, the number, the kind of application and the day it
  was given. The rest is what the Center's own file happens to carry,
  and a register that refuses a permit for want of a telephone number is
  a register that will be kept somewhere else instead.
--}}

<div class="page-head ph-tight">
  <div>
    <div class="crumb">One Stop Center</div>
    <h2>Load a permit</h2>
    <p>Into the Center's own register. The Inspection Unit's desk review of the
       file attaches itself to the parcel and to the permit number.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('osc.permits') }}" class="btn btn-ghost">The register</a>
  </div>
</div>

@if($errors->any())
  <div class="callout">
    <b>Cannot load it yet</b>
    <p>{{ $errors->first() }}</p>
    @if($errors->count() > 1)
      <small>{{ $errors->count() - 1 }} other {{ Str::plural('field', $errors->count() - 1) }} also need attention.</small>
    @endif
  </div>
@endif

<form method="post" action="{{ route('osc.permit.store') }}" enctype="multipart/form-data">
  @csrf

  <section>
    <h3>The parcel</h3>
    <div class="desc">
      Province / district / sector / cell / parcel, as 1/02/05/03/4745. A
      condominium unit adds its suffix &mdash; 1/03/02/04/750-1.
    </div>

    <div class="pf-grid">
      <div class="pf-field pf-wide">
        <label for="upi">UPI <span class="req">*</span></label>
        <input type="text" name="upi" id="upi" required maxlength="32"
               value="{{ old('upi', $upi) }}" autocomplete="off" spellcheck="false"
               placeholder="1/02/05/03/4745"
               data-lookup="{{ route('parcel.lookup') }}">
        <div class="pf-note" id="upi-note" aria-live="polite"></div>
      </div>
    </div>

    {{-- What the platform already knows about the plot. Shown and never
         applied on its own: a lookup that filled the form in as a side
         effect of being read is how one building's record came to be
         written over another's. See App\Services\PremisesLookup. --}}
    <div class="pf-standing" id="pf-standing" @unless($premises->count()) hidden @endunless>
      <b>On this parcel already</b>
      <ul id="pf-standing-list">
        @foreach($premises as $p)
          <li>{{ $p->fullName() }} <small>{{ $p->owner }}{{ $p->district ? ' · ' . $p->district : '' }}</small></li>
        @endforeach
      </ul>
      <small class="pf-standing-note">
        A permit on a parcel carrying exactly one premises is linked to it.
        Where a parcel carries several, the permit stays on the parcel &mdash;
        every building on the plot is shown on the parcel's own page regardless.
      </small>
    </div>
  </section>

  <section>
    <h3>The permit</h3>
    <div class="desc">As the Center's file states it.</div>

    <div class="pf-grid">
      <div class="pf-field">
        <label for="permit_number">Permit number <span class="req">*</span></label>
        <input type="text" name="permit_number" id="permit_number" required maxlength="60"
               value="{{ old('permit_number') }}" placeholder="As printed on the permit">
        <div class="pf-note">A number already in the register is refused &mdash; search for it instead.</div>
      </div>

      <div class="pf-field">
        <label for="kind">Kind of application <span class="req">*</span></label>
        <select name="kind" id="kind" required>
          <option value="">Choose</option>
          @foreach($kinds as $code => $label)
            <option value="{{ $code }}" @selected(old('kind') === $code)>{{ $label }}</option>
          @endforeach
        </select>
        <div class="pf-note">The same seven the desk review is scored under.</div>
      </div>

      <div class="pf-field">
        <label for="application_number">Application number</label>
        <input type="text" name="application_number" id="application_number" maxlength="60"
               value="{{ old('application_number') }}" placeholder="As submitted">
      </div>

      <div class="pf-field">
        <label for="issued_on">Day it was given <span class="req">*</span></label>
        <input type="date" name="issued_on" id="issued_on" required max="{{ date('Y-m-d') }}"
               value="{{ old('issued_on', date('Y-m-d')) }}">
      </div>

      <div class="pf-field">
        <label for="expires_on">Runs out</label>
        <input type="date" name="expires_on" id="expires_on" value="{{ old('expires_on') }}">
        <div class="pf-note">Leave empty where the permit carries no expiry.</div>
      </div>

      <div class="pf-field pf-span2">
        <label for="project">What was permitted</label>
        <input type="text" name="project" id="project" maxlength="255"
               value="{{ old('project') }}" placeholder="Four-storey commercial block">
      </div>

      <div class="pf-field">
        <label for="use_type">Use</label>
        <input type="text" name="use_type" id="use_type" maxlength="80"
               value="{{ old('use_type') }}" placeholder="Commercial, residential, mixed">
      </div>

      {{-- Both are facts about the permitted plot that the Center's own
           file carries, and both are things the office is reported by -
           how many Category 1 permits this quarter, how much of what we
           permitted sits in a commercial zoning. The vocabularies are
           the platform's own: the five categories of the Urban Planning
           Code, and the Master Plan codes. --}}
      <div class="pf-field">
        <label for="building_category">Building category</label>
        <select name="building_category" id="building_category">
          <option value="">Not stated</option>
          @foreach(\App\Support\BuildingCategory::all() as $c)
            <option value="{{ $c }}" @selected(old('building_category') === $c)>{{ $c }}</option>
          @endforeach
        </select>
      </div>

      <div class="pf-field">
        <label for="zoning">Zoning</label>
        <select name="zoning" id="zoning">
          <option value="">Not stated</option>
          @foreach(config('zoning', []) as $group => $codes)
            <optgroup label="{{ $group }}">
              @foreach($codes as $code => $name)
                <option value="{{ $code }}" @selected(old('zoning') === $code)>{{ $code }} &mdash; {{ $name }}</option>
              @endforeach
            </optgroup>
          @endforeach
        </select>
      </div>
    </div>
  </section>

  <section>
    <h3>Who holds it</h3>
    <div class="desc">So the Center can reach the applicant when a review goes against the file.</div>

    <div class="pf-grid">
      <div class="pf-field">
        <label for="applicant">Applicant</label>
        <input type="text" name="applicant" id="applicant" maxlength="255" value="{{ old('applicant') }}">
      </div>
      <div class="pf-field">
        <label for="telephone">Telephone</label>
        <input type="text" name="telephone" id="telephone" maxlength="40" value="{{ old('telephone') }}">
      </div>
      <div class="pf-field">
        <label for="email">Email</label>
        <input type="email" name="email" id="email" maxlength="255" value="{{ old('email') }}">
      </div>
    </div>
  </section>

  <section>
    <h3>Where</h3>
    <div class="desc">
      Filled in from the premises where the parcel carries exactly one, so
      these can be left empty when the plot is already on the platform.
    </div>

    <div class="pf-grid">
      <div class="pf-field">
        <label for="district">District</label>
        <input type="text" name="district" id="district" maxlength="60" value="{{ old('district') }}"
               list="osc-districts">
        <datalist id="osc-districts">
          @foreach($districts as $d)<option value="{{ $d }}">@endforeach
        </datalist>
      </div>
      <div class="pf-field">
        <label for="sector">Sector</label>
        <input type="text" name="sector" id="sector" maxlength="60" value="{{ old('sector') }}">
      </div>
      <div class="pf-field">
        <label for="cell">Cell</label>
        <input type="text" name="cell" id="cell" maxlength="60" value="{{ old('cell') }}">
      </div>
    </div>
  </section>

  <section>
    <h3>The permit itself</h3>
    <div class="desc">
      A PDF or a photograph of the signed permit, kept on file. It is served
      through the application and never from a public address &mdash; a permit
      names an owner and a plot.
    </div>

    <div class="pf-grid">
      <div class="pf-field pf-wide">
        <label for="permit_file">Copy of the permit</label>
        <input type="file" name="permit_file" id="permit_file" accept=".pdf,.jpg,.jpeg,.png">
        <div class="pf-note">PDF, JPG or PNG, up to 8 MB.</div>
      </div>

      <div class="pf-field pf-wide">
        <label for="note">Note</label>
        <textarea name="note" id="note" rows="3" maxlength="2000"
                  placeholder="Anything the file says that the fields above cannot hold">{{ old('note') }}</textarea>
      </div>
    </div>
  </section>

  <div class="pf-actions">
    <button type="submit" class="btn btn-primary">Load into the register</button>
    <a href="{{ route('osc.permits') }}" class="btn btn-ghost">Cancel</a>
  </div>
</form>

@endsection

@push('styles')
{{-- One typeface across the whole Center - see the partial. --}}
@include('osc.partials.type')
<style>
  .pf-grid{display:grid;gap:var(--gap);grid-template-columns:repeat(auto-fit,minmax(220px,1fr))}
  .pf-field.pf-wide{grid-column:1 / -1;max-width:560px}
  /* "Four-storey commercial block" is a sentence, not a field-width
     value, and at a wide window the six-across row clipped it. */
  .pf-field.pf-span2{grid-column:span 2}
  @media(max-width:700px){.pf-field.pf-span2{grid-column:auto}}
  .pf-note{font-size:var(--fs-cap);color:var(--tertiary);margin-top:5px;line-height:1.5}
  .pf-note.bad{color:var(--red);font-weight:600}
  .pf-note.ok{color:var(--green);font-weight:600}
  .req{color:var(--red)}

  .pf-standing{margin-top:var(--gap);padding:var(--pad-tight) var(--pad);
               background:#E8F4FA;border-left:4px solid var(--primary)}
  .pf-standing b{display:block;font-family:var(--f-head);font-size:var(--fs-micro);
                 font-weight:600;letter-spacing:.9px;text-transform:uppercase;
                 color:var(--blue);margin-bottom:7px}
  .pf-standing ul{list-style:none;display:grid;gap:5px}
  .pf-standing li{font-family:var(--f-head);font-size:var(--fs-base);font-weight:600;color:var(--ink)}
  .pf-standing li small{display:block;font-family:var(--f-body);font-weight:400;
                        font-size:var(--fs-cap);color:var(--body-text)}
  .pf-standing-note{display:block;margin-top:9px;font-size:var(--fs-cap);
                    color:var(--body-text);line-height:1.55}

  .pf-actions{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:22px}
  .callout .co-msg,.callout p{margin:0}
  .callout small{display:block;margin-top:8px;font-family:var(--f-body);
                 font-size:var(--fs-cap);color:var(--body-text)}
</style>
@endpush

@push('scripts')
<script>
/* What stands on the parcel, as the UPI is typed.

   The same lookup the inspection form uses - ParcelController::lookup,
   behind App\Services\PremisesLookup - so there is one answer to "what
   is on this plot" and not two. It only ever shows: nothing here fills
   a field in, because a lookup that corrected the form as a side effect
   of being read is how a second building on a parcel came to be saved
   over the first. */
(function () {
  var box   = document.getElementById('upi');
  var note  = document.getElementById('upi-note');
  var panel = document.getElementById('pf-standing');
  var list  = document.getElementById('pf-standing-list');
  if (!box || !note || !panel || !list) return;

  var WHOLE = /^[1-5]\/\d{2}\/\d{2}\/\d{2}\/\d+(-\d+)?$/;
  var timer = null;
  var last  = '';

  function say(text, tone) {
    note.className = 'pf-note' + (tone ? ' ' + tone : '');
    note.textContent = text;
  }

  function look() {
    var upi = box.value.trim();

    if (upi === last) return;
    last = upi;

    if (upi === '') { say(''); panel.hidden = true; return; }

    if (!WHOLE.test(upi)) {
      say('Keep going — a whole UPI has five parts.');
      panel.hidden = true;
      return;
    }

    say('Looking…');

    fetch(box.dataset.lookup + '?upi=' + encodeURIComponent(upi), {
      headers: { 'Accept': 'application/json' },
    })
      .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
      .then(function (data) {
        /* ParcelController::lookup answers {upi, whole_upi, buildings},
           each building as PremisesLookup::describe() shapes it. */
        var rows = (data && data.buildings) || [];
        if (!Array.isArray(rows)) rows = [];

        list.innerHTML = '';

        if (!rows.length) {
          say('A parcel this platform has no premises on yet. That is fine — the permit is filed against the parcel.', 'ok');
          panel.hidden = true;
          return;
        }

        rows.forEach(function (row) {
          var li = document.createElement('li');
          li.textContent = row.full_name || row.name || '—';
          var small = document.createElement('small');
          small.textContent = [row.owner, row.district].filter(Boolean).join(' · ');
          li.appendChild(small);
          list.appendChild(li);
        });

        panel.hidden = false;
        say(rows.length === 1
          ? 'One premises stands here; the permit will be linked to it.'
          : rows.length + ' premises stand here, so the permit stays on the parcel itself.', 'ok');
      })
      .catch(function () {
        /* A lookup that cannot be reached must not stop a permit being
           loaded: the parcel is typed off the permit, not off this.

           The panel is left exactly as it was, rather than hidden. It
           may be carrying what the server already drew for a UPI that
           arrived in the address, and taking that away because a later
           request failed would lose the officer something they could
           already see. */
        say('Could not check the parcel just now. The permit can still be loaded.');
      });
  }

  box.addEventListener('input', function () {
    clearTimeout(timer);
    timer = setTimeout(look, 350);
  });
  box.addEventListener('blur', look);

  if (box.value.trim()) look();
})();
</script>
@endpush
