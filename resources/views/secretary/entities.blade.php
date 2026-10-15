@extends('layouts.app')
@section('title', 'Entities Register')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Registry</div>
    <h2>Entities Register</h2>
    <p>Every premises with a signed, scanned letter on file &mdash; by owner, UPI, name or location.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('secretary.desk') }}" class="btn btn-ghost">Letter Registry</a>
  </div>
</div>

{{-- ══════════ Filter bar ══════════
     Applies itself: a select or date filters the moment it changes, a
     text field filters on Enter or on leaving it, so there is nothing
     to click but Reset. See the script below. --}}
<form method="get" class="fbar" id="fpanel">
  <div class="fb-fields">
    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district">
        <option value="">All districts</option>
        @foreach($districts as $d)
          <option value="{{ $d }}" @selected($filters['district'] === $d)>{{ $d }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="sector">Sector</label>
      <input type="text" name="sector" id="sector" value="{{ $filters['sector'] }}" placeholder="e.g. Kinyinya">
    </div>

    <div class="fb-group">
      <label for="cell">Cell</label>
      <input type="text" name="cell" id="cell" value="{{ $filters['cell'] }}" placeholder="e.g. Karembure">
    </div>

    <div class="fb-group">
      <label for="owner">Owner</label>
      <input type="text" name="owner" id="owner" value="{{ $filters['owner'] }}" placeholder="Name">
    </div>

    <div class="fb-group">
      <label for="upi">UPI</label>
      <input type="text" name="upi" id="upi" value="{{ $filters['upi'] }}" placeholder="Parcel number">
    </div>

    <div class="fb-group">
      {{-- One column, two names: a construction visit calls this the
           project name, every other type calls it the premises name -
           both read the same Entity::name. --}}
      <label for="name">Project / premises name</label>
      <input type="text" name="name" id="name" value="{{ $filters['name'] }}" placeholder="Name">
    </div>

    <div class="fb-group">
      <label for="type">Inspection type</label>
      <select name="type" id="type">
        <option value="">All types</option>
        @foreach($types as $code => $t)
          <option value="{{ $code }}" @selected($filters['type'] === $code)>{{ $t['name'] }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="fine">Fine</label>
      <select name="fine" id="fine">
        <option value="">Any</option>
        <option value="with" @selected($filters['fine'] === 'with')>Has a fine</option>
        <option value="without" @selected($filters['fine'] === 'without')>No fine</option>
        <option value="unpaid" @selected($filters['fine'] === 'unpaid')>Unpaid</option>
        <option value="overdue" @selected($filters['fine'] === 'overdue')>Overdue</option>
        <option value="paid" @selected($filters['fine'] === 'paid')>Paid</option>
      </select>
    </div>

    <div class="fb-group">
      <label for="from">From</label>
      <input type="date" name="from" id="from" max="{{ date('Y-m-d') }}" value="{{ $filters['from'] }}">
    </div>

    <div class="fb-group">
      <label for="to">To</label>
      <input type="date" name="to" id="to" max="{{ date('Y-m-d') }}" value="{{ $filters['to'] }}">
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('secretary.entities') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

@push('scripts')
<script>
(function () {
  var form = document.getElementById('fpanel');
  if (!form) return;

  function apply() { form.submit(); }

  form.querySelectorAll('select').forEach(function (el) {
    el.addEventListener('change', apply);
  });

  form.querySelectorAll('input[type=date]').forEach(function (el) {
    el.addEventListener('change', apply);
  });

  form.querySelectorAll('input[type=text]').forEach(function (el) {
    var was = el.value;
    el.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); apply(); }
    });
    el.addEventListener('blur', function () {
      if (el.value.trim() !== was.trim()) apply();
    });
  });
})();
</script>
@endpush

@if($entities->isEmpty())
  <div class="empty">
    <b>No entities found</b>
    <span>
      @if($active)
        Nothing matches this filter. <a href="{{ route('secretary.entities') }}">Reset it</a> to see everything again.
      @else
        No premises has a scanned letter on file yet &mdash; see the
        <a href="{{ route('secretary.desk') }}">Letter Registry</a> for what is still in progress.
      @endif
    </span>
  </div>
@else
<div class="tbl-wrap">
  <table>
    <thead>
      <tr>
        <th>Owner</th>
        <th>UPI</th>
        <th>Entity name</th>
        <th>Location</th>
        <th>Reference</th>
      </tr>
    </thead>
    <tbody>
      @foreach($entities as $e)
        @php $letter = $e->scanned_letter; @endphp
        <tr>
          <td>{{ $e->owner ?: '—' }}</td>
          <td style="font-size:12.5px">{{ $e->upi ?: '—' }}</td>
          <td><strong>{{ $e->name }}</strong></td>
          <td style="font-size:12.5px">
            {{ collect([$e->district, $e->sector, $e->cell])->filter()->implode(', ') ?: '—' }}
          </td>
          <td style="font-size:12.5px">
            @if($letter)
              {{-- Straight to the stamped copy itself, not the letter's
                   full page - this register points at proof already in
                   hand, so opening a reference here should show exactly
                   that and nothing else. --}}
              <a href="{{ route('letter.scan', $letter) }}" target="_blank">
                {{ $letter->case_reference ?: $letter->reference_number ?: '—' }}
              </a>
            @else
              <span class="mini">&mdash;</span>
            @endif
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div>
<div style="margin-top:18px">{{ $entities->links() }}</div>
@endif

@endsection

@push('styles')
<style>
  .fb-group input[type=text], .fb-group input[type=date]{width:100%;padding:8px 11px;
             border:1px solid var(--border);font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}
  .mini{color:var(--tertiary);font-size:11.5px}
</style>
@endpush
