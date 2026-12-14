@extends('layouts.app')
@section('title', 'Load the Fine Register')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Fines</div>
    <h2>Load the Fine Register</h2>
    <p>Upload the register of fines recorded on paper. Every row is checked here before
       anything is owed: nothing reaches the Recovery Officer until it is confirmed.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('fine.index') }}" class="btn btn-ghost">Fines</a>
    <a href="{{ route('fine.import.removals') }}" class="btn btn-ghost">Premises to remove</a>
  </div>
</div>

@if($errors->any())
  <div class="callout">
    <b>That file was not loaded</b>
    <p style="font-size:13.5px;font-weight:400">
      @foreach($errors->all() as $e)&bull; {{ $e }}<br>@endforeach
    </p>
  </div>
@endif

{{--
  Look before recording.

  Placed above both ways of recording a fine because it is the step that
  comes before either of them: the register holds seventeen hundred letters
  and nothing used to tell an officer whether the one in their hand was
  among them. One letter served on one premises is one fine, however many
  sheets carry it. See FineImportController::check().
--}}
<section class="ck-panel">
  <h3>Check before you record</h3>
  <div class="desc">Search every fine the platform holds &mdash; whichever register it came
    in on, or typed in, or raised from an inspection. You are told whether the letter is
    already recorded and whether it has been confirmed, so the same fine is not charged
    to a business twice.</div>

  <form method="get" action="{{ route('fine.import.check') }}">
    <div class="ck-row">
      <input class="ck-input" type="search" name="q"
             placeholder="Letter reference, UPI, owner's name or telephone">
      <button type="submit" class="btn btn-primary">Check the register</button>
    </div>
  </form>

  @if($duplicateCount > 0)
    <div class="ck-dup">
      <div>
        <b>{{ number_format($duplicateCount) }}
           {{ \Illuminate\Support\Str::plural('letter', $duplicateCount) }}
           recorded more than once</b>
        <span>The same decision held twice charges a business twice. Open the list to see
              each group and remove the extra copies.</span>
      </div>
      <a href="{{ route('fine.import.duplicates') }}" class="btn btn-ghost">Clean duplicates</a>
    </div>
  @endif
</section>

{{--
  Loading the register is the City of Kigali Secretary's own act: the
  sheet arrives covering all three districts at once, and half of what
  reading it means is reading the report it produces - rows skipped,
  premises invented, figures refused - across every district it touched.
  A secretary posted to one district is shown what is theirs to do
  instead, and the typed-in form below stays open to both.
  See FineImportController::store().
--}}
<section>
  @if($mayLoadRegister)
    <h3>Upload a register</h3>
    <div class="desc">A CSV or an Excel file with the register's own column headings —
      District, Sector, UPI, Name of Owner, Building Category, Faults, Fines, Action Taken,
      Inspection date and Letter Ref. Number. The file is read, not trusted: figures are
      checked against the sanction schedule and repeated letters are set aside.</div>

    <form method="post" action="{{ route('fine.import.store') }}" enctype="multipart/form-data">
      @csrf

      <div style="display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
        <div>
          <label class="fl">Register file <span style="color:var(--red)">*</span></label>
          <input class="fi" type="file" name="file" accept=".csv,.xlsx,.xls" required>
          <div class="hint">Up to 20 MB. Excel or CSV — whichever the sheet exports.</div>
        </div>
        <div>
          <label class="fl">Note</label>
          <input class="fi" type="text" name="note" maxlength="500"
                 value="{{ old('note') }}" placeholder="Which register this is, and for what period">
        </div>
      </div>

      <div style="margin-top:18px">
        <button type="submit" class="btn btn-success">Read the file</button>
      </div>
    </form>
  @else
    <h3>Record a fine</h3>
    <div class="desc">A register covers all three districts, so it is loaded by the City of
      Kigali's Secretary. Every batch below shows
      {{ $districts[0] ?? 'your district' }}'s own rows — check them, attach each
      scanned letter and confirm them. A fine that arrives on its own is typed in here.</div>
  @endif

  <div style="margin-top:18px;@if($mayLoadRegister)padding-top:18px;border-top:1px solid var(--border)@endif">
    <button type="button" class="btn btn-ghost" id="manual-btn">
      Record one premises by typing{{ $mayLoadRegister ? ', instead' : '' }}
    </button>
  </div>
</section>

{{--
  One premises, typed rather than uploaded.

  For the fine that does not belong in a spreadsheet of its own. It goes
  through the same checks a row from a sheet gets - the sanction schedule,
  the three districts - and is held as a batch of one so it can be traced
  the same way a sheet of many rows is. See FineImporter::recordOne().

  Open by default when the 'manual' error bag is not empty, so a failed
  submission reopens showing the problem rather than snapping shut on it.
--}}
@php
  /* Arrived from "nothing recorded for X - record this premises". What was
     searched for is put where it belongs: a reference with letters in it is
     an owner's name, one without is a UPI or a letter reference. */
  $prefill    = trim((string) request('prefill'));
  $prefillUpi = $prefill !== '' && ! preg_match('/[a-z]/i', $prefill);
@endphp

<section id="manual-form"
         @if(! $errors->manual->any() && $prefill === '') style="display:none" @endif>
  <h3>Record one premises</h3>
  <div class="desc">For a single fine that does not belong in a spreadsheet of its own.
    Checked the same way a row from the register is: matched against the sanction
    schedule, and held as a batch of one so it can be traced back the same way.</div>

  @if($errors->manual->any())
    <div class="callout">
      <b>That premises was not recorded</b>
      <p style="font-size:13.5px;font-weight:400">
        @foreach($errors->manual->all() as $e)&bull; {{ $e }}<br>@endforeach
      </p>
    </div>
  @endif

  <form method="post" action="{{ route('fine.import.manual') }}" enctype="multipart/form-data">
    @csrf

    <div style="display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
      <div>
        <label class="fl">District <span style="color:var(--red)">*</span></label>
        <select class="fi" name="district" id="manual-district" required>
          <option value="">Choose a district</option>
          @foreach($districts as $d)
            <option value="{{ $d }}" @selected(old('district') === $d)>{{ $d }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="fl">Sector</label>
        <select class="fi" name="sector" id="manual-sector">
          <option value="">Select a district first</option>
        </select>
      </div>
      <div>
        <label class="fl">Cell</label>
        <select class="fi" name="cell" id="manual-cell">
          <option value="">Select a sector first</option>
        </select>
      </div>
      <div>
        <label class="fl">UPI</label>
        <input class="fi" type="text" name="upi" maxlength="60"
               value="{{ old('upi', $prefillUpi ? $prefill : '') }}"
               placeholder="Leave blank if unknown and the owner's name is given">
      </div>
      <div>
        <label class="fl">Name of owner</label>
        <input class="fi" type="text" name="owner" maxlength="160"
               value="{{ old('owner', $prefillUpi ? '' : $prefill) }}">
      </div>
      <div>
        <label class="fl">Phone number</label>
        <input class="fi" type="text" name="telephone" maxlength="40" value="{{ old('telephone') }}">
      </div>
      <div>
        <label class="fl">Building category</label>
        <select class="fi" name="building_category">
          <option value="">Not recorded</option>
          @for($i = 1; $i <= 5; $i++)
            <option value="Category {{ $i }}" @selected(old('building_category') === 'Category ' . $i)>
              Category {{ $i }}
            </option>
          @endfor
        </select>
      </div>
      <div style="grid-column:1/-1">
        <label class="fl">Faults <span style="color:var(--red)">*</span></label>
        {{-- Picked from the schedule, not typed - the same list an
             inspection is scored against - so a typed fine always rests
             on a fault the platform can price. Several may be held. --}}
        <select class="fi" name="faults[]" multiple size="6" required
                style="height:auto">
          @foreach($faults as $fault)
            <option value="{{ $fault->id }}" @selected(in_array((string) $fault->id, (array) old('faults', []), true))>
              {{ $fault->code }} &mdash; {{ $fault->title }}
            </option>
          @endforeach
        </select>
        <div class="hint">Ctrl/Cmd-click, or drag, to select more than one.</div>
      </div>
      <div>
        <label class="fl">Fine (RWF) <span style="color:var(--red)">*</span></label>
        <input class="fi" type="text" name="amount" maxlength="40" required
               value="{{ old('amount') }}" placeholder="300,000">
      </div>
      <div>
        <label class="fl">Action taken</label>
        <input class="fi" type="text" name="action" maxlength="200" value="{{ old('action') }}">
      </div>
      <div>
        <label class="fl">Inspection date <span style="color:var(--red)">*</span></label>
        <input class="fi" type="date" name="inspection_date" required
               max="{{ date('Y-m-d') }}" value="{{ old('inspection_date') }}">
      </div>
      <div>
        <label class="fl">Letter ref. number</label>
        <input class="fi" type="text" name="letter_reference" maxlength="80" value="{{ old('letter_reference') }}">
      </div>
      <div>
        <label class="fl">Issued date</label>
        <input class="fi" type="date" name="issued_date" max="{{ date('Y-m-d') }}" value="{{ old('issued_date') }}">
        <div class="hint">When the letter was served. Left blank, payment falls due a week
          after the inspection date instead.</div>
      </div>
      <div>
        <label class="fl">Already paid (RWF)</label>
        <input class="fi" type="text" name="paid" maxlength="40" value="{{ old('paid') }}">
      </div>
      <div style="grid-column:1/-1">
        <label class="fl">Note</label>
        <input class="fi" type="text" name="manual_note" maxlength="500" value="{{ old('manual_note') }}"
               placeholder="Where this came from, if worth recording">
      </div>
      <div style="grid-column:1/-1">
        <label class="fl">Scanned letter</label>
        <input class="fi" type="file" name="evidence" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff">
        <div class="hint">Optional here - the fine can be recorded without it and the scan
          attached afterwards, from the fine's own page. It is required before the fine
          can be confirmed.</div>
      </div>
    </div>

    {{-- Shown only once the server has said the letter is already held.
         A standing checkbox would be ticked out of habit, which is the
         opposite of what it is for. --}}
    @if($errors->manual->any())
      <label class="ck-anyway">
        <input type="checkbox" name="record_anyway" value="1" @checked(old('record_anyway'))>
        <span>Record it anyway &mdash; this is a second fine on the same letter, not a repeat
              of one already recorded.</span>
      </label>
    @endif

    <div style="margin-top:18px;display:flex;gap:10px">
      <button type="submit" class="btn btn-success">Record the Fine</button>
      <button type="button" class="btn btn-ghost" id="manual-cancel">Cancel</button>
    </div>
  </form>
</section>

<section>
  <h3>Registers loaded</h3>
  <div class="desc">A batch stays here so an imported fine can always be traced back to the
    file it came from. One loaded in error &mdash; the wrong sheet, or the same sheet twice
    &mdash; can be deleted whole, with the fines it created, unless somebody has paid
    against it or appealed one of them.</div>

  @if($batches->isEmpty())
    <div class="empty" style="padding:30px">
      <b>Nothing loaded yet</b>
      <span>Upload a register above to begin.</span>
    </div>
  @else
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>File</th><th>Loaded by</th><th class="num">Fines</th>
            <th class="num">Proposed</th><th class="num">Confirmed</th>
            <th class="num">Total</th><th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($batches as $batch)
            <tr>
              <td>
                <strong>{{ $batch->filename }}</strong>
                <div style="font-size:11.5px;color:var(--muted)">
                  {{ $batch->created_at->format('j M Y, H:i') }}
                  @if($batch->note) &middot; {{ $batch->note }} @endif
                </div>
              </td>
              <td style="font-size:12.5px">{{ $batch->user?->name ?? '—' }}</td>
              <td class="num">{{ number_format($batch->fines_count) }}</td>
              <td class="num">
                @if($batch->proposed_count)
                  <span class="pill weak">{{ number_format($batch->proposed_count) }}</span>
                @else
                  —
                @endif
              </td>
              <td class="num">
                @if($batch->confirmed_count)
                  <span class="pill good">{{ number_format($batch->confirmed_count) }}</span>
                @else
                  —
                @endif
              </td>
              <td class="num">{{ number_format((float) $batch->total_amount) }}</td>
              <td class="num">
                <a href="{{ route('fine.import.show', $batch) }}" class="btn btn-ghost btn-sm">
                  {{ $batch->proposed_count ? 'Review' : 'Open' }}
                </a>
                {{-- The delete form itself lives on the batch's own page, where
                     the officer can see what would go. This only points at it. --}}
                <a href="{{ route('fine.import.show', $batch) }}#delete" class="link-danger">Delete</a>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
</section>

<footer>City of Kigali &mdash; IDMS (Inspection Data Management System) &middot; Fine register</footer>

<script>
(function () {
  var mb = document.getElementById('manual-btn');
  var mf = document.getElementById('manual-form');
  var mc = document.getElementById('manual-cancel');
  if (mb && mf) {
    mb.addEventListener('click', function () {
      mf.style.display = '';
      mf.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
  }
  if (mc) mc.addEventListener('click', function () { mf.style.display = 'none'; });
})();

/* ---------- Cascading sector / cell, same structure as the inspection
   form: district picks the sectors, sector picks the cells. ---------- */
(function () {
  var KIGALI = @json(config('kigali'));

  var dEl = document.getElementById('manual-district');
  var sEl = document.getElementById('manual-sector');
  var cEl = document.getElementById('manual-cell');

  var savedSector = @json(old('sector', ''));
  var savedCell   = @json(old('cell', ''));

  function fill(select, values, selected, placeholder) {
    select.innerHTML = '<option value="">' + placeholder + '</option>';
    values.forEach(function (v) {
      var o = document.createElement('option');
      o.value = v; o.textContent = v;
      if (v === selected) o.selected = true;
      select.appendChild(o);
    });
    select.disabled = values.length === 0;
  }

  function onDistrict(keepSector) {
    var sectors = KIGALI[dEl.value] ? Object.keys(KIGALI[dEl.value]) : [];
    fill(sEl, sectors, keepSector ? savedSector : '', sectors.length ? 'Select sector' : 'Select a district first');
    onSector(keepSector);
  }

  function onSector(keepCell) {
    var cells = (KIGALI[dEl.value] && KIGALI[dEl.value][sEl.value]) || [];
    fill(cEl, cells, keepCell ? savedCell : '', cells.length ? 'Select cell' : 'Select a sector first');
  }

  dEl.addEventListener('change', function () { onDistrict(false); });
  sEl.addEventListener('change', function () { onSector(false); });
  onDistrict(true);
})();
</script>

@endsection

@push('styles')
<style>
  .fl{display:block;font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
      color:var(--muted);margin-bottom:6px}
  .fi{width:100%;padding:10px 12px;border:1px solid #D3D8E0;border-radius:7px;
      font-size:14px;font-family:inherit;background:#fff;color:var(--ink)}
  .fi:focus{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(0,51,160,.11)}
  .hint{font-size:11.5px;color:var(--muted);margin-top:5px}

  .ck-panel{border-left:3px solid var(--blue)}
  .ck-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
  .ck-input{flex:1;min-width:250px;padding:13px 15px;border:1px solid #D3D8E0;border-radius:8px;
            font-size:15px;font-family:inherit;background:#fff;color:var(--ink)}
  .ck-input:focus{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(0,51,160,.11)}
  .ck-dup{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;
          margin-top:16px;padding:14px 16px;background:#FFF8E6;border-left:4px solid var(--warning);
          border-radius:0 6px 6px 0}
  .ck-dup b{display:block;font-size:13.5px;color:#8A6100}
  .ck-dup span{font-size:12px;color:var(--muted)}
  .ck-anyway{display:flex;gap:9px;align-items:flex-start;margin-top:18px;padding:12px 14px;
             background:#FDECEA;border-left:4px solid var(--danger);font-size:12.5px;max-width:70ch}
  .ck-anyway input{margin-top:2px}

  .link-danger{color:var(--danger);text-decoration:none;font-size:11.5px;font-weight:700;
               letter-spacing:.05em;text-transform:uppercase;margin-left:10px}
  .link-danger:hover{text-decoration:underline}
</style>
@endpush
