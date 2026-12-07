@extends('layouts.app')
@section('title', 'Start the Response')

@section('content')

@php
  $fine       = $appeal->fine;
  $inspection = $fine->inspection;
  $e          = $fine->entity;
@endphp

<div class="page-head">
  <div>
    <div class="crumb">Enforcement &middot; Appeal &middot; Response</div>
    <h2>{{ $fine->entity->name }}</h2>
    <p>Settle what the response actually changes here. The letter itself &mdash; the wording, review,
       Word export and import &mdash; is the next step, the same screen every other letter uses.</p>
  </div>
  <div class="head-actions">
    @if($inspection)
      <a href="{{ route('inspection.preview', $inspection) }}" class="btn btn-ghost" target="_blank">
        Inspection report
      </a>
    @endif
    <a href="{{ route('appeal.show', $appeal) }}" class="btn btn-ghost">Back to the appeal</a>
  </div>
</div>

@if($errors->any())
  <div class="callout"><b>Cannot proceed</b><p style="font-size:14px;font-weight:400">{{ $errors->first() }}</p></div>
@endif

<div class="grid2">
  <section>
    <h3>What was appealed</h3>
    <table>
      <tbody>
        <tr><td class="k">Premises</td><td>
          {{ $e->upi ?: '—' }}
          <span class="small" style="color:var(--tertiary)">
            &middot; {{ collect([$e->district, $e->sector, $e->cell])->filter()->implode(', ') }}
          </span>
        </td></tr>
        <tr><td class="k">Appellant</td><td>{{ $appeal->appellant_name ?: ($fine->entity->owner ?: '—') }}</td></tr>
        <tr><td class="k">Grounds</td><td style="white-space:pre-wrap">{{ $appeal->grounds }}</td></tr>
        <tr><td class="k">Fine on record</td><td>{{ number_format((float) $fine->amount) }} RWF</td></tr>
      </tbody>
    </table>
  </section>

  <section>
    <h3>What the response changes</h3>

    <form method="post" action="{{ route('appeal.response.store', $appeal) }}" id="response-start">
      @csrf
      <div style="display:grid;gap:16px">

        {{-- Asked first, because the letter's whole form follows from it
             and because a refusal is answered in writing exactly as an
             allowance is - the owner who appealed is written to either
             way, over the Chief Inspector's signature. --}}
        <div>
          <label>What you found</label>
          <div style="display:grid;gap:8px;margin-top:4px">
            @foreach($outcomes as $code => $o)
              <label style="display:flex;align-items:flex-start;gap:10px;padding:10px 12px;
                             border:1px solid var(--border);font-family:var(--f-body);
                             font-size:13.5px;font-weight:400;text-transform:none;letter-spacing:0">
                <input type="radio" name="outcome" value="{{ $code }}" required
                       @checked(old('outcome') === $code) style="margin-top:3px">
                <span style="flex:1">
                  <b style="font-weight:600">{{ $o['label'] }}</b><br>
                  <span style="color:var(--tertiary);font-size:12.5px">{{ $o['hint'] }}</span>
                </span>
              </label>
            @endforeach
          </div>
        </div>

        @if(! $hasSchedule)
          {{-- No schedule to check faults against - a fine typed by hand or
               loaded from the paper register, against an inspection type
               that keeps none. The amount is the Director's own figure
               instead. --}}
          <div>
            <label>Revised amount (RWF), if the fine is being reduced</label>
            <input type="number" name="proposed_amount" step="1" min="0" max="{{ (int) $fine->amount }}"
                   value="{{ old('proposed_amount') }}" placeholder="Leave blank to keep {{ number_format((float) $fine->amount) }}">
            <div class="hint" style="margin-top:6px;font-size:12px;color:var(--tertiary)">
              A response may only reduce the fine, never raise it.
            </div>
          </div>
        @else
          <div>
            <label>Faults the fine still stands on</label>
            <div class="hint" style="margin:2px 0 8px;font-size:12px;color:var(--tertiary)">
              Unchecking a fault removes its amount from the total below &mdash; that total becomes the
              revised fine, not a figure typed in separately.
            </div>

            @if($faults->isEmpty())
              <div class="hint" style="margin-bottom:8px;font-size:12.5px;color:var(--tertiary)">
                Nothing was recorded against this inspection. Check one below if the appeal
                shows it should have been.
              </div>
            @else
              <div style="border:1px solid var(--border)">
                @foreach($faults as $f)
                  <label style="display:flex;align-items:flex-start;gap:10px;padding:10px 12px;
                                 border-bottom:1px solid var(--border);font-family:var(--f-body);
                                 font-size:13.5px;font-weight:400;text-transform:none;letter-spacing:0">
                    <input type="checkbox" name="kept_fault_ids[]" value="{{ $f->id }}"
                           class="fault-amount" data-amount="{{ (float) $f->amount }}"
                           @checked(in_array($f->id, old('kept_fault_ids', $faults->pluck('id')->all())))
                           style="margin-top:3px">
                    <span style="flex:1">
                      {{ $f->fault?->title ?? 'Recorded fault' }}
                      @if($f->action)<br><span class="small" style="color:var(--tertiary)">{{ $f->action }}</span>@endif
                    </span>
                    <span style="white-space:nowrap;font-family:var(--f-head);font-weight:600">
                      {{ number_format((float) $f->amount) }}
                    </span>
                  </label>
                @endforeach
              </div>
            @endif

            @if($others->isNotEmpty())
              <details style="margin-top:10px">
                <summary style="cursor:pointer;font-family:var(--f-head);font-size:11px;font-weight:600;
                                 letter-spacing:.6px;text-transform:uppercase;color:var(--primary)">
                  Check another fault from the schedule ({{ $others->count() }} not recorded)
                </summary>
                <div style="border:1px solid var(--border);margin-top:8px">
                  @foreach($others as $row)
                    <label style="display:flex;align-items:flex-start;gap:10px;padding:10px 12px;
                                   border-bottom:1px solid var(--border);font-family:var(--f-body);
                                   font-size:13.5px;font-weight:400;text-transform:none;letter-spacing:0">
                      <input type="checkbox" name="added_fault_ids[]" value="{{ $row->fault->id }}"
                             class="fault-amount" data-amount="{{ (float) $row->amount }}"
                             @checked(in_array($row->fault->id, old('added_fault_ids', [])))
                             style="margin-top:3px">
                      <span style="flex:1">
                        {{ $row->fault->code }} &middot; {{ $row->fault->title }}
                      </span>
                      <span style="white-space:nowrap;font-family:var(--f-head);font-weight:600">
                        {{ number_format((float) $row->amount) }}
                      </span>
                    </label>
                  @endforeach
                </div>
              </details>
            @endif

            <div style="display:flex;justify-content:space-between;padding:10px 12px;background:var(--canvas);
                        border:1px solid var(--border);border-top:none;font-family:var(--f-head);margin-top:8px">
              <span>Revised amount</span>
              <strong id="kept-total">{{ number_format((float) $fine->amount) }}</strong>
            </div>
          </div>
        @endif

        <div>
          <label>Revised decision, if the outcome itself changes</label>
          <div style="display:grid;gap:8px;margin-top:4px">
            @foreach($decisions as $code => $d)
              <label style="display:flex;align-items:center;gap:8px;font-family:var(--f-body);
                             font-size:13.5px;font-weight:400;text-transform:none;letter-spacing:0">
                <input type="checkbox" name="proposed_decision[]" value="{{ $code }}"
                       @checked(in_array($code, old('proposed_decision', []), true))>
                {{ $d['label'] }}
              </label>
            @endforeach
          </div>
        </div>

        <div>
          <label>Reason for the revision</label>
          <textarea name="proposal_reason" rows="3" maxlength="2000">{{ old('proposal_reason') }}</textarea>
        </div>

        <div><button type="submit" class="btn btn-success">Start the letter</button></div>
      </div>
    </form>
  </section>
</div>

@endsection

@push('styles')
{{-- The same skin the dashboards wear - typeface, text colours,
     the white panel and the green topbar. See partials/unit-skin. --}}
@include('partials.unit-skin')

<style>
  td.k{color:var(--tertiary);width:30%;font-family:var(--f-head);font-size:11.5px;
       text-transform:uppercase;letter-spacing:.5px;vertical-align:top}
  section label{display:block;font-family:var(--f-head);font-size:11px;font-weight:600;
                letter-spacing:.6px;text-transform:uppercase;color:var(--tertiary);margin-bottom:5px}
  section input[type=number],section textarea{width:100%;padding:9px 12px;
                border:1px solid var(--border);font-family:var(--f-body);font-size:14px}
</style>
@endpush

@push('scripts')
<script>
(function () {
  var boxes = document.querySelectorAll('.fault-amount');
  var total = document.getElementById('kept-total');
  if (!boxes.length || !total) return;

  function recalc() {
    var sum = 0;
    boxes.forEach(function (b) { if (b.checked) sum += parseFloat(b.dataset.amount || '0'); });
    total.textContent = sum.toLocaleString('en-US');
  }

  boxes.forEach(function (b) { b.addEventListener('change', recalc); });
  recalc();
})();
</script>
@endpush
