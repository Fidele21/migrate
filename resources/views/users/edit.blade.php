@extends('layouts.app')
@section('title', 'Edit Account')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Administration</div>
    <h2>Edit Account</h2>
    <p>Correct this person's details, their district or what they are allowed to do.
       Passwords are not set here — use Reset Password on the accounts list.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('users.index') }}" class="btn btn-ghost">Back to accounts</a>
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

<form method="post" action="{{ route('users.update', $user) }}">
  @csrf
  @method('PUT')

  <section>
    <h3>Person</h3>
    <div class="desc">Identity and contact details</div>

    <div style="display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
      <div>
        <label class="fl">Full name <span style="color:var(--danger)">*</span></label>
        <input class="fi" type="text" name="name" value="{{ old('name', $user->name) }}" required>
      </div>
      <div>
        <label class="fl">Email address <span style="color:var(--danger)">*</span></label>
        <input class="fi" type="email" name="email" value="{{ old('email', $user->email) }}" required>
        <div class="hint">This is the address they sign in with, and where a reset password is sent.</div>
      </div>
      <div>
        <label class="fl">Employee number</label>
        <input class="fi" type="text" name="employee_number" value="{{ old('employee_number', $user->employee_number) }}">
      </div>
      <div>
        <label class="fl">Telephone</label>
        <input class="fi" type="text" name="phone" value="{{ old('phone', $user->phone) }}">
      </div>
    </div>
  </section>

  <section>
    <h3>Authority</h3>
    @if($ownDistrict)
      <div class="desc">The role determines what this person may do. You may set a role that
        works within {{ $ownDistrict->name }} alone; a city-wide role, and any account that
        administers accounts, is a city Administrator's to set. The account cannot be moved
        to another district from here.</div>
    @else
      <div class="desc">The role determines what this person may do. Inspectors, Directors of
        Inspection and DEAs are bound to one district; Senior Inspectors, Chief Inspectors,
        the Mayors and Administrators operate across all three.</div>
    @endif

    @if($user->id === auth()->id())
      <div class="note" style="border-left-color:var(--warning)">
        <strong>This is your own account</strong>
        Your role cannot be changed here. Another administrator has to do it, so that nobody
        can remove their own access by accident.
      </div>
    @endif

    <div style="display:grid;gap:15px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
      <div>
        <label class="fl">Role <span style="color:var(--danger)">*</span></label>
        <select class="fi" name="role" id="role" required @disabled($user->id === auth()->id())>
          @foreach($roles as $r)
            <option value="{{ $r }}" @selected(old('role', $user->roles->pluck('name')->first()) === $r)>{{ $r }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="fl">District <span id="dreq" style="color:var(--danger);display:none">*</span></label>
        {{-- Kept as a select with one option rather than replaced by
             static text: the script below reads this element to fill
             the sector list, and two of the roles a District
             Administrator may set are sector-bound. --}}
        <select class="fi" name="district_id" id="district">
          @unless($ownDistrict)
            <option value="">All districts</option>
          @endunless
          @foreach($districts as $d)
            <option value="{{ $d->id }}"
                    @selected($ownDistrict ? true : (string) old('district_id', $user->district_id) === (string) $d->id)>{{ $d->name }}</option>
          @endforeach
        </select>
        <div class="hint" id="dhint">
          @if($ownDistrict)
            Your district. This account stays in it.
          @else
            City-wide roles are not bound to a district.
          @endif
        </div>
      </div>
      <div>
        <label class="fl">Sector <span id="sreq" style="color:var(--danger);display:none">*</span></label>
        <select class="fi" name="sector" id="sector">
          <option value="">All sectors</option>
        </select>
        <div class="hint" id="shint">Only a sector-bound role is assigned to one sector.</div>
      </div>
    </div>

    <div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap">
      <button type="submit" class="btn btn-success">Save changes</button>
      <a href="{{ route('users.index') }}" class="btn btn-ghost">Cancel</a>
    </div>
  </section>
</form>

{{-- A disabled select sends nothing, so the current role travels separately. --}}
@if($user->id === auth()->id())
  <script>
    document.querySelector('form').addEventListener('submit', function () {
      var h = document.createElement('input');
      h.type = 'hidden';
      h.name = 'role';
      h.value = @json($user->roles->pluck('name')->first());
      this.appendChild(h);
    });
  </script>
@endif

<script>
const BOUND = @json($districtBound);
const SECTOR_BOUND = @json($sectorBound);
/* A district-bound administrator has one district, already selected.
   sync() must not clear or disable it the way it does for a city-wide
   role, or picking a sector-bound role would leave the sector list with
   no district to read. */
const DISTRICT_LOCKED = @json((bool) $ownDistrict);
const role = document.getElementById('role');
const dist = document.getElementById('district');
const dreq = document.getElementById('dreq');
const dhint = document.getElementById('dhint');
const sect = document.getElementById('sector');
const sreq = document.getElementById('sreq');
const shint = document.getElementById('shint');

function districtName() {
  var opt = dist.options[dist.selectedIndex];
  return dist.value ? (opt ? opt.textContent.trim() : '') : '';
}

function fillSectors(selected) {
  var sectors = (window.KIGALI && window.KIGALI[districtName()]) ? Object.keys(window.KIGALI[districtName()]) : [];
  sect.innerHTML = '<option value="">All sectors</option>';
  sectors.forEach(function (s) {
    var o = document.createElement('option');
    o.value = s; o.textContent = s;
    if (s === selected) o.selected = true;
    sect.appendChild(o);
  });
}

function sync(keepSector) {
  const bound = BOUND.includes(role.value);
  dreq.style.display = bound ? 'inline' : 'none';
  dist.required = bound;
  if (DISTRICT_LOCKED) {
    dist.disabled = true;
  } else {
    dist.disabled = !bound && role.value !== '';
    if (!bound) dist.value = '';
    dhint.textContent = bound
      ? 'This role must be assigned to exactly one district.'
      : 'City-wide roles are not bound to a district.';
  }

  const sectorBound = SECTOR_BOUND.includes(role.value);
  sreq.style.display = sectorBound ? 'inline' : 'none';
  sect.required = sectorBound;
  sect.disabled = !sectorBound;
  fillSectors(sectorBound && keepSector ? @json(old('sector', $user->sector)) : '');
  shint.textContent = sectorBound
    ? 'This role must be assigned to exactly one sector within that district.'
    : 'Only a sector-bound role is assigned to one sector.';
}
role.addEventListener('change', function () { sync(false); });
dist.addEventListener('change', function () { fillSectors(''); });
sync(true);
</script>

@endsection

@push('styles')
<style>
  .fl{display:block;font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
      color:var(--body-text);margin-bottom:6px}
  .fi{width:100%;padding:10px 12px;border:1px solid #D3D8E0;border-radius:7px;
      font-size:14px;font-family:inherit;background:#fff;color:var(--ink)}
  .fi:focus{outline:none;border-color:var(--primary);box-shadow:0 0 0 3px rgba(0,51,160,.11)}
  .fi:disabled{background:#F2F4F7;color:var(--body-text)}
  .hint{font-size:11.5px;color:var(--body-text);margin-top:5px}
</style>
@endpush
