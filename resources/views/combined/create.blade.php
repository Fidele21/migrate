@extends('layouts.app')
@section('title', 'New combined report')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Reports &middot; Combined</div>
    <h2>New combined report</h2>
    <p>Choose the period and the kind of inspection, then pick the premises the report covers.
       Only inspections you took part in are offered: a report about work you had no part in is
       somebody else's report.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('combined.index') }}" class="btn btn-ghost">All combined reports</a>
  </div>
</div>

@if($errors->any())
  <div class="callout">
    <b>Please correct the following</b>
    <p style="font-size:13.5px;font-weight:400">
      @foreach($errors->all() as $e) &bull; {{ $e }}<br> @endforeach
    </p>
  </div>
@endif

<section>
  <h3>What the report covers</h3>
  <div class="desc">Changing any of these reloads the list of inspections below.</div>

  <form method="get" action="{{ route('combined.create') }}">
    <div class="cr-grid">
      <div>
        <label class="fl">From</label>
        <input class="fi" type="date" name="from" value="{{ $from->toDateString() }}">
      </div>
      <div>
        <label class="fl">To</label>
        <input class="fi" type="date" name="to" value="{{ $to->toDateString() }}">
      </div>
      <div>
        <label class="fl">Inspection type</label>
        <select class="fi" name="type_code">
          <option value="">All types</option>
          @foreach($types as $t)
            <option value="{{ $t }}" @selected($typeCode === $t)>
              {{ \Illuminate\Support\Str::headline($t) }}
            </option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="fl">&nbsp;</label>
        <button type="submit" class="btn btn-ghost">Show inspections</button>
      </div>
    </div>
  </form>
</section>

<section>
  <h3>Inspections to include</h3>
  <div class="desc">
    Your completed inspections between {{ $from->format('j M Y') }} and {{ $to->format('j M Y') }}.
    All the inspections in one report must be of the same type — findings from a petrol station
    and a construction site are not comparable.
  </div>

  @if($inspections->isEmpty())
    <div class="empty" style="padding:30px">
      <b>Nothing to include</b>
      <span>You have no completed inspections of this kind in that period.</span>
    </div>
  @else
    <form method="post" action="{{ route('combined.store') }}">
      @csrf
      <input type="hidden" name="period_from" value="{{ $from->toDateString() }}">
      <input type="hidden" name="period_to" value="{{ $to->toDateString() }}">

      <div style="margin-bottom:16px">
        <label class="fl">Title</label>
        <input class="fi" name="title" maxlength="200"
               value="{{ old('title', 'Combined inspection report — ' . $from->format('F Y')) }}">
      </div>

      <div class="tbl-wrap">
        <table>
          <thead>
            <tr>
              <th style="width:40px"></th>
              <th>Premises</th><th>Location</th><th>Date</th>
              <th>Type</th><th class="num">Compliance</th>
            </tr>
          </thead>
          <tbody>
            @foreach($inspections as $i)
              <tr>
                <td>
                  <input type="checkbox" name="inspections[]" value="{{ $i->id }}"
                         data-type="{{ $i->type_code }}" class="cr-pick" checked>
                </td>
                <td>
                  <strong>{{ $i->entity?->name ?? 'Unnamed premises' }}</strong>
                  @if($i->entity?->upi)
                    <div class="cr-sub cr-mono">{{ $i->entity->upi }}</div>
                  @endif
                </td>
                <td style="font-size:12.5px">
                  {{ collect([$i->entity?->district, $i->entity?->sector])->filter()->implode(', ') ?: '—' }}
                </td>
                <td style="font-size:12.5px">{{ $i->inspection_date?->format('j M Y') }}</td>
                <td style="font-size:12.5px">{{ \Illuminate\Support\Str::headline($i->type_code) }}</td>
                <td class="num">{{ round((float) $i->compliance) }}%</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>

      {{-- One type per report, chosen from what is ticked. Sent as a field
           rather than inferred server-side so the officer can see which type
           the report will be about before creating it. --}}
      <input type="hidden" name="type_code" id="cr-type" value="{{ $typeCode ?: $inspections->first()->type_code }}">

      <div style="margin-top:18px;display:flex;gap:12px;align-items:center">
        <button type="submit" class="btn btn-success">Create report</button>
        <span class="hint" id="cr-hint"></span>
      </div>
    </form>
  @endif
</section>

<footer>City of Kigali &mdash; IDMS (Inspection Data Management System) &middot; Combined reports</footer>

@endsection

@push('styles')
<style>
  .cr-grid{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));align-items:end}
  .fl{display:block;font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
      color:var(--tertiary);margin-bottom:6px}
  .fi{width:100%;padding:10px 12px;border:1px solid #D3D8E0;border-radius:7px;
      font-size:14px;font-family:inherit;background:#fff;color:var(--ink)}
  .cr-sub{font-size:11px;color:var(--tertiary);margin-top:2px}
  .cr-mono{font-family:Consolas,monospace}
  .hint{font-size:12px;color:var(--tertiary)}
</style>
@endpush

@push('scripts')
<script>
  /* The report is about one kind of inspection. Ticking a second kind is
     refused by the server anyway; saying so here saves the officer a round
     trip and explains why. */
  (function () {
    var picks = document.querySelectorAll('.cr-pick');
    var type  = document.getElementById('cr-type');
    var hint  = document.getElementById('cr-hint');

    if (! picks.length || ! type) { return; }

    function review() {
      var kinds = [];

      picks.forEach(function (p) {
        if (p.checked && kinds.indexOf(p.dataset.type) === -1) { kinds.push(p.dataset.type); }
      });

      type.value = kinds[0] || '';

      hint.textContent = kinds.length > 1
        ? 'These are not all the same kind of inspection — the report can only cover one.'
        : (kinds.length === 0 ? 'Choose at least one inspection.' : '');
    }

    picks.forEach(function (p) { p.addEventListener('change', review); });
    review();
  })();
</script>
@endpush
