@extends('layouts.app')
@section('title', $import->filename)

@section('content')

@php
  $tabs = [
    'all'       => 'All',
    'proposed'  => 'Proposed',
    'confirmed' => 'Confirmed',
    'removals'  => 'To remove',
    'nil'       => 'No money owed',
  ];
@endphp

<div class="page-head">
  <div>
    <div class="crumb">Fines &middot; {{ $import->filename }}</div>
    <h2>Proposed from the register</h2>
    <p>Every row arrived as a proposal. A proposal is owed by nobody and the Recovery Officer
       cannot see it — correct anything that is wrong, then confirm.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('fine.import.index') }}" class="btn btn-ghost">All registers</a>
    @if($totals['proposed'] > 0)
      <form method="post" action="{{ route('fine.import.confirmAll', $import) }}" style="display:inline"
            onsubmit="return confirm('Confirm all {{ number_format($totals['proposed']) }} proposals? They become owed and the Recovery Officer will see them.')">
        @csrf
        <button type="submit" class="btn btn-primary">Confirm all {{ number_format($totals['proposed']) }}</button>
      </form>
    @endif
  </div>
</div>

@if(session('status'))
  <div class="note" style="border-left-color:var(--green);background:#E9F5EE">
    <strong style="color:#00612B">Done</strong>{{ session('status') }}
  </div>
@endif

@if($errors->any())
  <div class="callout">
    <b>Please correct the following</b>
    <p style="font-size:13.5px;font-weight:400">
      @foreach($errors->all() as $e)&bull; {{ $e }}<br>@endforeach
    </p>
  </div>
@endif

<div class="stats">
  <div class="stat"><b>{{ number_format($totals['all']) }}</b><span>Fines</span></div>
  <div class="stat y"><b>{{ number_format($totals['proposed']) }}</b><span>Proposed</span></div>
  <div class="stat g"><b>{{ number_format($totals['confirmed']) }}</b><span>Confirmed</span></div>
  <div class="stat r"><b>{{ number_format($totals['removals']) }}</b><span>To remove</span></div>
  <div class="stat t"><b>{{ number_format($totals['owed']) }}</b><span>Owed RWF</span></div>
</div>

@if($import->report && ($import->report['duplicates'] ?? 0) > 0)
  <div class="note" style="border-left-color:var(--amber)">
    <strong>{{ number_format($import->report['duplicates']) }} repeated rows were not loaded</strong>
    The same letter to the same premises is one decision, however many times the register writes
    it down. Loading them all would have charged those businesses twice.
  </div>
@endif

<section>
  <div class="tabs-sm" style="margin-bottom:14px">
    @foreach($tabs as $key => $label)
      <a class="tsm {{ $status === $key ? 'on' : '' }}"
         href="{{ route('fine.import.show', [$import, 'status' => $key, 'q' => request('q')]) }}">
        {{ $label }}
        @if(isset($totals[$key])) ({{ number_format($totals[$key]) }}) @endif
      </a>
    @endforeach
  </div>

  <form method="get" action="{{ route('fine.import.show', $import) }}" style="margin-bottom:16px">
    <input type="hidden" name="status" value="{{ $status }}">
    <div style="display:flex;gap:10px;max-width:520px">
      <input class="fi" type="text" name="q" value="{{ request('q') }}"
             placeholder="Find by UPI, owner or letter reference">
      <button type="submit" class="btn btn-ghost">Find</button>
      @if(request('q'))
        <a href="{{ route('fine.import.show', [$import, 'status' => $status]) }}" class="btn btn-ghost">Clear</a>
      @endif
    </div>
  </form>

  @if($fines->isEmpty())
    <div class="empty" style="padding:30px"><b>Nothing here</b><span>No fines in this view.</span></div>
  @else
    <div class="tbl-wrap">
      <table class="fi-table">
        <thead>
          <tr>
            <th>Premises</th>
            <th>UPI</th>
            <th>District</th>
            <th>Letter</th>
            <th>Issued</th>
            <th>Due</th>
            <th class="num">Fine</th>
            <th class="num">Paid</th>
            <th class="num">Unpaid</th>
            <th>Status</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($fines as $fine)
            @php $proposed = $fine->status === \App\Models\Fine::PROPOSED; @endphp
            <tr class="{{ $fine->removal_ordered ? 'fi-removal' : '' }}">
              <td>
                <strong>{{ $fine->entity?->owner ?: ($fine->entity?->name ?? '—') }}</strong>
                @if($fine->removal_ordered)
                  <span class="pill poor">Remove</span>
                @endif
                <div class="fi-sub">
                  {{ \Illuminate\Support\Str::limit($fine->reason, 70) ?: '—' }}
                </div>
              </td>
              <td class="fi-mono">{{ $fine->entity?->upi ?? '—' }}</td>
              <td class="fi-small">
                {{ $fine->entity?->district ?? '—' }}
                <div class="fi-sub">{{ $fine->building_category ?? '' }}</div>
              </td>
              <td class="fi-mono">
                {{ $fine->case_reference ?? '—' }}
                <div class="fi-sub">
                  @if($fine->inspected_on) inspected {{ $fine->inspected_on->format('j M Y') }} @endif
                </div>
              </td>
              <td class="fi-small">{{ $fine->issued_on?->format('j M Y') ?? '—' }}</td>
              <td class="fi-small">
                {{ $fine->due_date?->format('j M Y') ?? '—' }}
                @if($fine->issued_on)
                  <div class="fi-sub">7 days</div>
                @endif
              </td>
              <td class="num">{{ number_format((float) $fine->amount) }}</td>
              <td class="num">{{ number_format((float) $fine->amount_paid) }}</td>
              <td class="num"><strong>{{ number_format($fine->outstanding()) }}</strong></td>
              <td>
                @switch($fine->status)
                  @case(\App\Models\Fine::PROPOSED)   <span class="pill weak">Proposed</span> @break
                  @case(\App\Models\Fine::CONFIRMED)  <span class="pill good">Confirmed</span> @break
                  @case(\App\Models\Fine::PART_PAID)  <span class="pill weak">Part paid</span> @break
                  @case(\App\Models\Fine::PAID)       <span class="pill good">Paid</span> @break
                  @default <span class="pill na">{{ ucfirst(str_replace('_', ' ', $fine->status)) }}</span>
                @endswitch
              </td>
              <td class="num" style="white-space:nowrap">
                @if($proposed)
                  <button type="button" class="btn btn-ghost btn-sm"
                          onclick="document.getElementById('edit-{{ $fine->id }}').hidden = !document.getElementById('edit-{{ $fine->id }}').hidden">
                    Edit
                  </button>
                  <form method="post" action="{{ route('fine.import.fine.confirm', $fine) }}" style="display:inline">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm">Confirm</button>
                  </form>
                @else
                  <a href="{{ route('fine.show', $fine) }}" class="btn btn-ghost btn-sm">Open</a>
                @endif
              </td>
            </tr>

            @if($proposed)
              <tr id="edit-{{ $fine->id }}" hidden class="fi-edit">
                <td colspan="11">
                  <form method="post" action="{{ route('fine.import.fine.update', $fine) }}">
                    @csrf @method('PUT')
                    <div class="fi-grid">
                      <div>
                        <label class="fl">Fine (RWF)</label>
                        <input class="fi" type="number" step="0.01" min="0" name="amount"
                               value="{{ (float) $fine->amount }}" required>
                      </div>
                      <div>
                        <label class="fl">Paid (RWF)</label>
                        <input class="fi" type="number" step="0.01" min="0" name="amount_paid"
                               value="{{ (float) $fine->amount_paid }}" required>
                        <div class="hint">The Recovery Officer updates this after collection.</div>
                      </div>
                      <div>
                        <label class="fl">Letter issued</label>
                        <input class="fi" type="date" name="issued_on"
                               value="{{ $fine->issued_on?->format('Y-m-d') }}">
                        <div class="hint">Payment is due seven days after this.</div>
                      </div>
                      <div>
                        <label class="fl">Due</label>
                        <input class="fi" type="date" name="due_date"
                               value="{{ $fine->due_date?->format('Y-m-d') }}">
                        <div class="hint">Leave blank to take issued plus seven.</div>
                      </div>
                      <div>
                        <label class="fl">Premises inspected</label>
                        <input class="fi" type="date" name="inspected_on"
                               value="{{ $fine->inspected_on?->format('Y-m-d') }}">
                        <div class="hint">As written in the register.</div>
                      </div>
                      <div>
                        <label class="fl">Letter reference</label>
                        <input class="fi" name="case_reference" value="{{ $fine->case_reference }}" maxlength="60">
                        <div class="hint">This is the case reference.</div>
                      </div>
                      <div>
                        <label class="fl">Building category</label>
                        <input class="fi" name="building_category" value="{{ $fine->building_category }}" maxlength="40">
                      </div>
                      <div>
                        <label class="fl">Action taken</label>
                        <input class="fi" name="legal_basis" value="{{ $fine->legal_basis }}" maxlength="255">
                      </div>
                      <div>
                        <label class="fl">&nbsp;</label>
                        <label style="font-size:13px;display:inline-flex;gap:8px;align-items:center;padding-top:8px">
                          <input type="checkbox" name="removal_ordered" value="1" @checked($fine->removal_ordered)>
                          Ordered removed
                        </label>
                      </div>
                    </div>

                    <div style="margin-top:10px">
                      <label class="fl">Faults</label>
                      <textarea class="fi" name="reason" rows="2" maxlength="2000">{{ $fine->reason }}</textarea>
                    </div>

                    <div style="margin-top:12px;display:flex;gap:10px;align-items:center">
                      <button type="submit" class="btn btn-success btn-sm">Save</button>
                      <span class="hint">Only while proposed. Once confirmed, a change is an
                        adjustment and needs a reason.</span>
                    </div>
                  </form>

                  <form method="post" action="{{ route('fine.import.fine.destroy', $fine) }}"
                        style="margin-top:10px"
                        onsubmit="return confirm('Remove this proposal? It was loaded in error.')">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-ghost btn-sm">Remove this proposal</button>
                  </form>
                </td>
              </tr>
            @endif
          @endforeach
        </tbody>
      </table>
    </div>

    <div style="margin-top:18px">{{ $fines->links() }}</div>
  @endif
</section>

<footer>City of Kigali &mdash; Digital Inspection Platform &middot; {{ $import->filename }}</footer>

@endsection

@push('styles')
<style>
  .fl{display:block;font-size:10.5px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;
      color:var(--muted);margin-bottom:4px}
  .fi{width:100%;padding:7px 9px;border:1px solid #D3D8E0;border-radius:6px;
      font-size:13px;font-family:inherit;background:#fff;color:var(--ink)}
  .fi:focus{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(0,51,160,.11)}
  .hint{font-size:10.5px;color:var(--muted);margin-top:3px}

  table.fi-table td{vertical-align:top;font-size:12.5px}
  .fi-mono{font-family:Consolas,monospace;font-size:11.5px}
  .fi-small{font-size:12px}
  .fi-sub{font-size:10.5px;color:var(--muted);margin-top:2px}
  .fi-removal{background:#FFF7F7}
  .fi-edit td{background:var(--canvas)}
  .fi-grid{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(150px,1fr))}

  .tabs-sm{display:flex;gap:6px;flex-wrap:wrap}
  .tsm{padding:7px 13px;border:1px solid var(--line);border-radius:999px;font-size:12.5px;
       color:var(--ink);text-decoration:none;background:#fff}
  .tsm.on{background:var(--blue);color:#fff;border-color:var(--blue)}
</style>
@endpush
