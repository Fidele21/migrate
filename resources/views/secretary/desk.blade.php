@extends('layouts.app')
@section('title', 'Registry — ' . ($stages[$stage] ?? 'Letters'))

@section('content')

{{--
  The Letter Registry.

  Five stages, one on screen at a time. It used to render all five at
  once, every approved letter in the city loaded into memory and then
  filtered in PHP, which read as one long page the Secretary scrolled
  through looking for the step they were on. Each stage is its own
  address now - ?stage=dispatch - counted from the database, paged, and
  reachable from the strip below, so the queue a Secretary is working is
  the whole of what is in front of them.

  The order is the order the work happens in and each step gates the
  next, so a letter is in exactly one stage at any moment. See
  Document::REGISTRY_STAGES and scopeAtRegistryStage().
--}}

@php
  /* The filters as they stand, so every stage link and the pager keep
     the reader's narrowing instead of silently dropping it. */
  $carry = array_filter([
      'q'        => $filters['q'],
      'district' => $filters['district'],
  ]);
@endphp

{{-- No paragraph under the heading. It restated the five steps in a
     sentence, immediately above the strip that shows them in order with
     a count on each - the strip is the better telling of it, and the
     sentence was two lines of reading before the work. --}}
<div class="page-head ph-tight">
  <div>
    <div class="crumb">Registry</div>
    <h2>Letter Registry</h2>
  </div>
  <div class="head-actions">
    <a href="{{ route('secretary.entities') }}" class="btn btn-ghost">Entities</a>
    <div class="next-ref">
      Last number, {{ now()->format('Y') }}
      <strong>{{ $lastSerial ?: 'none yet' }}</strong>
    </div>
  </div>
</div>

@if($errors->any())
  <div class="callout"><b>Cannot proceed</b>
    <p class="co-msg">{{ $errors->first() }}</p></div>
@endif

{{-- Filters itself: a district change applies the moment it is chosen,
     and the search box applies on Enter or on leaving it, so there is
     nothing to click but Reset. The whole registry is city-wide, and a
     Secretary working one district's queue should not have to scan
     past every other district's to find it.

     The stage rides along as a hidden field - narrowing a search
     should not also move the reader to a different step. --}}
<form method="get" class="fbar" id="fpanel">
  <input type="hidden" name="stage" value="{{ $stage }}">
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
    <div class="fb-group" style="flex:1 1 260px">
      <label for="q">Search</label>
      <input type="text" name="q" id="q" value="{{ $filters['q'] }}"
             placeholder="Owner, UPI, entity name or reference">
    </div>
    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('secretary.desk', ['stage' => $stage]) }}"
         class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

@include('secretary.partials.pipeline', [
    'stages'  => $stages,
    'counts'  => $counts,
    'current' => $stage,
    'carry'   => $carry,
])

@php
  $position = array_search($stage, array_keys($stages), true) + 1;
  $blurb = [
      'print'     => 'Approved by the Chief Inspector. Print it, then record that here — its reference comes next.',
      'reference' => 'Printed. Enter the number taken from the registry book.',
      'scan'      => 'Referenced. Once signed by hand and stamped, upload the PDF or photograph here.',
      'dispatch'  => 'Signed, stamped and scanned. Send it and record how it was delivered.',
      'issued'    => 'Delivered to the owner. A reference here goes straight to the stamped copy that was served.',
  ][$stage];

  $nothing = [
      'print'     => 'Nothing is waiting to be printed. Letters arrive here once the Chief Inspector has approved them.',
      'reference' => 'Nothing is waiting for a reference.',
      'scan'      => 'Nothing is waiting for its signed copy.',
      'dispatch'  => 'Nothing is ready to dispatch.',
      'issued'    => 'No letter has been dispatched yet.',
  ][$stage];
@endphp

<section class="stage {{ $stage === 'issued' ? 'stage-done' : '' }}" id="stage">
  <div class="sc-head">
    <span class="sc-n">{!! $stage === 'issued' ? '&check;' : $position !!}</span>
    {{ $stages[$stage] }}
  </div>
  <div class="desc">{{ $blurb }}</div>

  @if(! $letters->count())

    <div class="empty">
      <b>{{ $active ? 'Nothing here matches that search' : 'Nothing at this step' }}</b>
      <span>{{ $active
          ? 'Reset the filters above, or try another stage on the strip.'
          : $nothing }}</span>
    </div>

  @elseif($stage === 'print')

    {{-- ---------- 1. Print ---------- --}}
    <div class="tbl-wrap">
      <table>
        <thead><tr>
          <th>Owner</th><th>UPI</th><th>Entity name</th><th>Location</th><th>Approved</th><th></th>
        </tr></thead>
        <tbody id="print-rows">
          @foreach($letters as $l)
            @php $entity = $l->inspection?->entity; @endphp
            <tr data-row-for="{{ $l->id }}">
              <td><strong>{{ $entity?->owner ?: '—' }}</strong></td>
              <td class="t-sm">{{ $entity?->upi ?: '—' }}</td>
              <td>{{ $l->title }}</td>
              <td class="t-sm">
                {{ $entity ? (collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(', ') ?: '—') : '—' }}
              </td>
              <td class="t-sm">{{ $l->approved_at?->format('j M Y') }}</td>
              <td class="num">
                <a href="{{ route('letter.show', $l) }}" class="btn btn-ghost btn-sm">View</a>
                {{-- letter.word, not letter.docx directly: it is the one
                     route that knows whether this letter has an approved
                     form to fill, an imported file to serve, or neither -
                     and refuses with a reason only when there is truly
                     nothing to download, rather than whenever this one
                     inspection type happens to have no City stationery
                     yet. letter.docx on its own 404s or 422s for exactly
                     that case, which is most of them. --}}
                <a href="{{ route('letter.word', $l) }}" class="btn btn-ghost btn-sm">Download</a>
                {{-- Submitted by fetch (see the script below), not as a
                     plain form: a full-page reload after every single
                     "Mark Printed" click threw the Secretary back to the
                     top of the page, losing their place in a list they
                     are working down one row at a time. The row is
                     removed in place instead, so marking several letters
                     printed in a row never loses the scroll position. A
                     plain form submission is still the fallback if the
                     request fails for any reason. --}}
                <form method="post" action="{{ route('secretary.printed', $l) }}"
                      class="js-mark-printed" style="display:inline">
                  @csrf<button type="submit" class="btn btn-primary btn-sm">Mark Printed</button>
                </form>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

  @elseif($stage === 'reference')

    {{-- ---------- 2. Reference ---------- --}}
    @if($lastSerial)
      <div class="band">
        The last number recorded in this platform for {{ now()->format('Y') }} was
        <strong>{{ $lastSerial }}</strong>. The registry is shared across the City,
        so the next number is not necessarily {{ $lastSerial + 1 }}.
      </div>
    @endif

    @foreach($letters as $l)
      @php
        $entity = $l->inspection?->entity;
        /* Off the eager-loaded fines, not a query per row. */
        $fine = $l->inspection?->fines->firstWhere('status', \App\Models\Fine::PROPOSED);
      @endphp
      <div class="item">
        <form method="post" action="{{ route('secretary.reference', $l) }}" class="ref-row">
          @csrf
          <div class="rr-info">
            <strong>{{ $entity?->owner ?: $l->title }}</strong><br>
            <span class="mini">{{ $l->title }}
              @if($entity) &middot; {{ $entity->upi ?: '—' }} &middot;
                {{ collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(', ') ?: '—' }}
              @endif
            </span><br>
            <span class="mini">{{ Str::limit($l->subject, 60) }} &middot;
              printed {{ $l->printed_at?->format('j M Y') }}</span>
          </div>

          @if($fine)
            <div class="rr-fine" title="Recording the reference will confirm this fine">
              <span>Fine</span>
              <b>FRW {{ number_format((float) $fine->amount, 0) }}</b>
              <em>confirmed on recording</em>
            </div>
          @endif

          <div class="rr-ref">
            <input type="number" name="serial" required min="1" max="999999"
                   placeholder="8211" value="{{ old('serial') }}"
                   aria-label="Registry number">
            <span class="rr-fixed">/{{ config('letters.reference.registry_code') }}/{{ now()->format('y') }}</span>
          </div>

          <div class="rr-acts">
            <a href="{{ route('letter.show', $l) }}" class="btn btn-ghost btn-sm">View</a>
            <button type="submit" class="btn btn-primary btn-sm">Record</button>
          </div>
        </form>
      </div>
    @endforeach

  @elseif($stage === 'scan')

    {{-- ---------- 3. Scan ---------- --}}
    @foreach($letters as $l)
      @php $entity = $l->inspection?->entity; @endphp
      <div class="item">
        <form method="post" action="{{ route('secretary.scan', $l) }}"
              enctype="multipart/form-data" class="scan-row">
          @csrf
          <div class="sr-info">
            <strong>{{ $entity?->owner ?: $l->title }}</strong><br>
            <span class="mini">{{ $l->reference_number }} &middot; {{ $l->title }}
              @if($entity) &middot; {{ $entity->upi ?: '—' }} &middot;
                {{ collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(', ') ?: '—' }}
              @endif
            </span>
          </div>
          <a href="{{ route('letter.show', $l) }}" class="btn btn-ghost btn-sm">View</a>
          <input type="file" name="scan" accept=".pdf,image/*" required>
          <button type="submit" class="btn btn-primary btn-sm">Upload</button>
        </form>
        @include('secretary.partials.correct', ['l' => $l])
      </div>
    @endforeach

  @elseif($stage === 'dispatch')

    {{-- ---------- 4. Dispatch ---------- --}}
    @foreach($letters as $l)
      @php $entity = $l->inspection?->entity; @endphp
      <div class="item">
        <form method="post" action="{{ route('secretary.dispatch', $l) }}" class="disp">
          @csrf
          <div class="d-head">
            <div>
              <strong>{{ $entity?->owner ?: $l->title }}</strong> &middot; {{ $l->reference_number }}
              <br><span class="mini">{{ $l->title }}
                @if($entity) &middot; {{ $entity->upi ?: '—' }} &middot;
                  {{ collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(', ') ?: '—' }}
                @endif
              </span>
            </div>
            <a href="{{ route('letter.show', $l) }}" class="btn btn-ghost btn-sm">View</a>
            <a href="{{ route('letter.scan', $l) }}"
               target="_blank" class="btn btn-ghost btn-sm">View scan</a>
          </div>
          <div class="d-grid">
            <div><label>Send to</label>
              <input type="email" name="to" required value="{{ $entity?->email }}"
                     placeholder="{{ $entity?->email ? '' : 'No email on record' }}"></div>
            <div><label>Copy to</label>
              <input type="text" name="cc" placeholder="Optional, comma separated"></div>
            <div><label>Method</label>
              <select name="method">
                <option value="email">Email</option>
                <option value="hand">By hand</option>
                <option value="post">By post</option>
                <option value="both">Email and by hand</option>
              </select></div>
            <div><label>Note</label><input type="text" name="note" placeholder="Optional"></div>
          </div>
          <div style="text-align:right;margin-top:12px">
            <button type="submit" class="btn btn-success">Dispatch</button>
          </div>
        </form>
        @include('secretary.partials.correct', ['l' => $l])
      </div>
    @endforeach

  @else

    {{-- ---------- Issued ---------- --}}
    <div class="tbl-wrap">
      <table class="issued-tbl">
        <thead>
          <tr>
            <th>Reference</th><th>Owner</th><th>UPI</th><th>Entity name</th><th>Location</th>
            <th>Sent to</th><th>Dispatched</th>
          </tr>
        </thead>
        @foreach($letters as $l)
          @php $entity = $l->inspection?->entity; @endphp
          {{-- A tbody per letter, so the row and its corrections panel
               stay one unit when the table stripes or scrolls. --}}
          <tbody>
            <tr>
              <td>
                {{-- Straight to the stamped copy, and nothing else - once a
                     letter is issued, what a reference opens is the proof
                     it was actually sent, not the working page behind it. --}}
                @if($l->scan_path)
                  <a href="{{ route('letter.scan', $l) }}" target="_blank"><strong>{{ $l->reference_number }}</strong></a>
                @else
                  <strong>{{ $l->reference_number }}</strong>
                @endif
                @if($l->amendments->count())
                  <span class="am-flag" title="This entry has been corrected">corrected</span>
                @endif
              </td>
              <td>{{ $entity?->owner ?: '—' }}</td>
              <td class="t-sm">{{ $entity?->upi ?: '—' }}</td>
              <td>{{ $l->title }}</td>
              <td class="t-sm">
                {{ $entity ? (collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(', ') ?: '—') : '—' }}
              </td>
              {{-- Both blank for a letter the reviewer recorded as
                   issued: it went out without passing this desk, so the
                   registry holds no address and no dispatch time for
                   it. Said, rather than left as two empty cells. --}}
              <td class="t-sm">{{ $l->dispatched_to ?: '—' }}</td>
              <td class="t-sm">
                {{ $l->wentOutAt()?->timezone(\App\Support\Kigali::ZONE)->format('j M Y, H:i') ?: '—' }}
                @unless($l->dispatched_at)
                  <small class="t-out">issued outside the registry</small>
                @endunless
              </td>
            </tr>
            @php $panel = view('secretary.partials.correct', ['l' => $l])->render(); @endphp
            @if(trim($panel) !== '')
              <tr class="am-row"><td colspan="7">{!! $panel !!}</td></tr>
            @endif
          </tbody>
        @endforeach
      </table>
    </div>

  @endif

  {{ $letters->links('vendor.pagination.cok') }}
</section>

@endsection

@push('styles')
<style>
  .co-msg{font-size:var(--fs-base);font-weight:400}
  .next-ref{background:var(--white);padding:12px 18px;box-shadow:var(--shadow-sm);
            border-left:4px solid var(--primary);font-family:var(--f-head);font-size:var(--fs-cap);
            font-weight:600;letter-spacing:.7px;text-transform:uppercase;color:var(--tertiary)}
  .next-ref strong{display:block;font-size:var(--fs-lg);color:var(--primary);letter-spacing:0;
                   text-transform:none;margin-top:3px}

  /* The panel reads as the continuation of the marked step above it. */
  .stage{border-top:4px solid var(--blue);margin-top:0}
  .stage.stage-done{border-top-color:var(--success)}
  .sc-head{font-family:var(--f-head);font-size:var(--fs-lg);font-weight:600;color:var(--ink);
           display:flex;align-items:center;gap:11px;margin-bottom:4px}
  .sc-n{display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;
        background:var(--blue);color:#fff;font-size:var(--fs-base);font-weight:700;border-radius:50%;flex-shrink:0}
  .stage-done .sc-n{background:var(--success)}

  .band{background:#E8F4FA;border-left:4px solid var(--primary);padding:12px 16px;
        font-size:var(--fs-sm);color:var(--ink);margin:14px 0 4px}
  .mini{font-size:var(--fs-cap);color:var(--tertiary)}
  .t-sm{font-size:var(--fs-sm)}
  /* A letter the reviewer recorded as issued: it never passed this
     desk, so the registry holds no dispatch particulars for it. */
  .t-out{display:block;font-size:var(--fs-micro);color:var(--tertiary);
         font-style:italic;margin-top:2px}

  /* One letter's whole block - the step's own form and, folded shut
     beneath it, the corrections panel. */
  .item{border-top:1px solid var(--border);padding:4px 0 10px}
  .item:first-of-type{border-top:none}

  .scan-row{display:flex;gap:14px;align-items:center;flex-wrap:wrap;padding:14px 0}
  .sr-info{flex:1;min-width:200px}
  .disp{padding:18px 0}
  .d-head{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;font-size:var(--fs-base)}
  .d-head>div:first-child{flex:1;min-width:220px}
  .d-grid{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(190px,1fr))}
  .ref-row{display:flex;gap:16px;align-items:center;flex-wrap:wrap;padding:16px 0}
  .rr-info{flex:1;min-width:220px}
  .rr-fine{background:#FFF8E1;border-left:3px solid var(--warning);padding:7px 12px;
           font-size:var(--fs-cap);color:var(--tertiary);text-align:center;flex-shrink:0}
  .rr-fine span{display:block;font-family:var(--f-head);font-weight:600;letter-spacing:.5px;
                text-transform:uppercase;font-size:var(--fs-micro)}
  .rr-fine b{display:block;font-family:var(--f-head);font-size:var(--fs-base);color:var(--ink);margin-top:2px}
  .rr-fine em{display:block;font-style:normal;font-size:var(--fs-micro);margin-top:1px}
  .rr-ref{display:flex;align-items:center;gap:2px}
  .rr-ref input{width:110px;padding:10px 12px;border:2px solid var(--primary);
                font-family:var(--f-head);font-size:var(--fs-lg);font-weight:700;
                text-align:right;color:var(--primary)}
  .rr-fixed{font-family:var(--f-head);font-size:var(--fs-lg);font-weight:700;color:var(--tertiary)}
  .rr-acts{display:flex;gap:8px}

  /* ---------- Corrections ---------- */
  .issued-tbl tbody{border:none}
  .am-row>td{padding:0 12px 10px;border-top:none}
  .am-flag{display:inline-block;margin-left:7px;padding:2px 7px;background:#FFF8E1;
           color:var(--amber);font-family:var(--f-head);font-size:var(--fs-micro);font-weight:700;
           letter-spacing:.6px;text-transform:uppercase;vertical-align:middle}

  .amend{border-left:3px solid var(--border);background:var(--canvas);margin-top:4px}
  .amend[open]{border-left-color:var(--tertiary)}
  .amend>summary{cursor:pointer;padding:8px 14px;display:flex;align-items:center;gap:10px;
                 flex-wrap:wrap;list-style:none}
  .amend>summary::-webkit-details-marker{display:none}
  .amend>summary::before{content:'\25B8';color:var(--tertiary);font-size:var(--fs-cap);
                         transition:transform .15s;display:inline-block}
  .amend[open]>summary::before{transform:rotate(90deg)}
  .amend>summary:hover .am-tag{color:var(--blue)}
  .am-tag{font-family:var(--f-head);font-size:var(--fs-micro);font-weight:700;letter-spacing:.8px;
          text-transform:uppercase;color:var(--tertiary)}
  .am-count{font-family:var(--f-head);font-size:var(--fs-cap);font-weight:600;color:var(--amber);
            background:#FFF8E1;padding:2px 8px}
  .am-none{font-size:var(--fs-cap);color:var(--disabled)}

  .am-body{padding:4px 14px 16px;border-top:1px solid var(--border)}
  .am-err{background:#FDECEA;border-left:3px solid var(--danger);padding:9px 12px;
          margin:12px 0;font-size:var(--fs-base);color:#8B2A20}

  .am-trail{list-style:none;margin:12px 0 0}
  .am-trail li{background:var(--white);border:1px solid var(--border);padding:11px 13px;
               margin-bottom:8px}
  .am-head{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
  .am-head b{font-family:var(--f-head);font-size:var(--fs-sm);color:var(--ink)}
  .am-when{font-size:var(--fs-cap);color:var(--tertiary)}
  .am-delta{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:6px;
            font-family:var(--f-head);font-size:var(--fs-sm)}
  .am-was{color:var(--red);text-decoration:line-through}
  .am-arrow{color:var(--tertiary)}
  .am-now{color:var(--green);font-weight:700}
  .am-trail blockquote{margin:7px 0 0;padding-left:11px;border-left:2px solid var(--border);
                       font-size:var(--fs-base);color:var(--body-text);line-height:1.5}
  .am-file{display:inline-block;margin-top:8px;font-family:var(--f-head);font-size:var(--fs-cap);
           font-weight:600;color:var(--blue)}

  .am-forms{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(290px,1fr));
            margin-top:16px}
  .am-form{background:var(--white);border:1px solid var(--border);
           border-top:3px solid var(--warning);padding:15px 16px}
  .am-form h4{font-family:var(--f-head);font-size:var(--fs-base);font-weight:700;color:var(--ink);
              margin-bottom:6px}
  .am-std{font-size:var(--fs-sm);color:var(--body-text);line-height:1.55;margin-bottom:12px}
  .am-form label{margin-top:12px;margin-bottom:6px;font-size:var(--fs-cap)}
  .am-form textarea{font-size:var(--fs-base);padding:9px 11px;resize:vertical}
  .am-form input[type=file]{font-size:var(--fs-sm);width:100%}
  .am-form button{margin-top:12px}
  .am-ref{display:flex;align-items:center;gap:2px}
  .am-ref input{width:106px;padding:8px 11px;border:2px solid var(--warning);
                font-family:var(--f-head);font-size:var(--fs-md);font-weight:700;
                text-align:right;color:var(--ink)}
  .am-fixed{font-family:var(--f-head);font-size:var(--fs-md);font-weight:700;color:var(--tertiary)}

  /* A brief confirmation that does not move the page - the point of
     handling "Mark Printed" in place at all. */
  #inline-toast{position:fixed;left:50%;bottom:28px;transform:translate(-50%,16px);
                padding:11px 20px;font-family:var(--f-head);font-size:var(--fs-base);font-weight:600;
                color:#fff;box-shadow:0 4px 18px rgba(0,0,0,.18);z-index:200;
                opacity:0;pointer-events:none;transition:opacity .2s,transform .2s}
  #inline-toast.on{opacity:1;transform:translate(-50%,0)}
  #inline-toast.ok{background:var(--success)}
  #inline-toast.err{background:var(--danger)}
  .fb-group input[type=text]{width:100%;padding:8px 11px;border:1px solid var(--border);
             font-family:var(--f-body);font-size:var(--fs-base);height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}
</style>
@endpush

@push('scripts')
<script>
(function () {
  var form = document.getElementById('fpanel');
  if (!form) return;

  function apply() { form.submit(); }

  form.querySelectorAll('select').forEach(function (el) {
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

/* "Mark Printed" stays on the page.
   A full reload after every row threw the Secretary back to the top -
   fine for one letter, not for working down a list of several. The
   row is removed in place and the count above it updated; the row
   still becomes "Awaiting reference" underneath, the Secretary just
   sees that on the next visit to that step rather than this instant.
   Any button whose form is not this one keeps submitting normally. */
(function () {
  var toast;

  function flash(message, ok) {
    if (!toast) {
      toast = document.createElement('div');
      toast.id = 'inline-toast';
      document.body.appendChild(toast);
    }
    toast.textContent = message;
    toast.className = ok ? 'ok' : 'err';
    toast.classList.add('on');
    clearTimeout(toast._t);
    toast._t = setTimeout(function () { toast.classList.remove('on'); }, 3200);
  }

  function bump(stage, by) {
    var count = document.getElementById('count-' + stage);
    if (!count) return;
    var left = Math.max(0, parseInt(count.textContent, 10) + by);
    count.textContent = left;
    var step = document.getElementById('flow-' + stage);
    if (step && left === 0) { step.classList.remove('due'); }
    if (step && left > 0)   { step.classList.add('due'); }
  }

  document.querySelectorAll('form.js-mark-printed').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();

      var button = form.querySelector('button');
      var row    = form.closest('tr');
      button.disabled = true;

      fetch(form.action, {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: new FormData(form),
      }).then(function (res) {
        if (!res.ok) { throw new Error('request failed'); }

        if (row) {
          row.style.transition = 'opacity .25s';
          row.style.opacity = '0';
          setTimeout(function () { row.remove(); }, 250);
        }

        /* The letter has left this stage for the next one, so both
           counts on the strip move. */
        bump('print', -1);
        bump('reference', 1);

        flash('Marked printed. Record its reference when ready.', true);
      }).catch(function () {
        /* Whatever went wrong, the plain form still works - resubmit
           it the ordinary way rather than leave the button dead. */
        button.disabled = false;
        form.submit();
      });
    });
  });
})();

/* A correction panel that failed validation is reopened by the server
   (the details element carries `open`), so bring it into view too -
   it may be twenty rows down a page the reader has just been returned
   to the top of. */
(function () {
  var failed = document.querySelector('details.amend[open]');
  if (failed) { failed.scrollIntoView({ block: 'center' }); }
})();
</script>
@endpush
