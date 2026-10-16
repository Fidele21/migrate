@extends('layouts.app')
@section('title', 'Registry')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Registry</div>
    <h2>Letter Registry</h2>
    <p>Approved letters pass through here, in order: printed, given a reference number, signed
       by hand and stamped, scanned back in, then dispatched to the owner.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('secretary.entities') }}" class="btn btn-ghost">Entities Register</a>
    <div class="next-ref">
      Last number used this year
      <strong>{{ $lastSerial ?: 'none yet' }}</strong>
    </div>
  </div>
</div>

@if($errors->any())
  <div class="callout"><b>Cannot proceed</b>
    <p style="font-size:14px;font-weight:400">{{ $errors->first() }}</p></div>
@endif

{{-- Filters itself: a district change applies the moment it is chosen,
     and the search box applies on Enter or on leaving it, so there is
     nothing to click but Reset. The whole registry is city-wide, and a
     Secretary working one district's queue should not have to scan
     past every other district's to find it. --}}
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
    <div class="fb-group" style="flex:1 1 260px">
      <label for="q">Search</label>
      <input type="text" name="q" id="q" value="{{ $filters['q'] }}"
             placeholder="Owner, UPI, entity name or reference">
    </div>
    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('secretary.desk') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

{{-- One strip, in the order the work actually happens, so the Secretary
     reads their own queue left to right rather than hunting for which
     number means what. --}}
<div class="flow">
  <a href="#step-print" class="flow-step {{ $toPrint->count() ? 'due' : '' }}" id="flow-print">
    <b id="count-print">{{ $toPrint->count() }}</b><span>To print</span>
  </a>
  <span class="flow-arrow">&rsaquo;</span>
  <a href="#step-reference" class="flow-step {{ $awaiting->count() ? 'due' : '' }}">
    <b>{{ $awaiting->count() }}</b><span>Awaiting reference</span>
  </a>
  <span class="flow-arrow">&rsaquo;</span>
  <a href="#step-scan" class="flow-step {{ $toScan->count() ? 'due' : '' }}">
    <b>{{ $toScan->count() }}</b><span>awaiting scan</span>
  </a>
  <span class="flow-arrow">&rsaquo;</span>
  <a href="#step-dispatch" class="flow-step {{ $toDispatch->count() ? 'due' : '' }}">
    <b>{{ $toDispatch->count() }}</b><span>Ready to dispatch</span>
  </a>
  <span class="flow-arrow">&rsaquo;</span>
  <a href="#step-issued" class="flow-step done">
    <b>{{ $issued->count() }}</b><span>Issued</span>
  </a>
</div>

{{-- ---------- 1. Print ---------- --}}
@if($toPrint->count())
<section class="step-card" id="step-print">
  <div class="sc-head"><span class="sc-n">1</span> Print</div>
  <div class="desc">Approved by the Chief Inspector. Print it, then record that here &mdash; its reference comes next.</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Owner</th><th>UPI</th><th>Entity name</th><th>Location</th><th>Approved</th><th></th></tr></thead>
      <tbody id="print-rows">
        @foreach($toPrint as $l)
          @php $entity = $l->inspection?->entity; @endphp
          <tr data-row-for="{{ $l->id }}">
            <td><strong>{{ $entity?->owner ?: '—' }}</strong></td>
            <td style="font-size:12.5px">{{ $entity?->upi ?: '—' }}</td>
            <td>{{ $l->title }}</td>
            <td style="font-size:12.5px">
              {{ $entity ? (collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(', ') ?: '—') : '—' }}
            </td>
            <td style="font-size:12.5px">{{ $l->approved_at?->format('j M Y') }}</td>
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
</section>
@endif

{{-- ---------- 2. Reference ---------- --}}
@if($awaiting->count())
<section class="step-card" id="step-reference">
  <div class="sc-head"><span class="sc-n">2</span> Record the reference</div>
  <div class="desc">Printed. Enter the number taken from the registry book.</div>

  @if($lastSerial)
    <div class="mini" style="margin-bottom:14px">
      The last number recorded in this platform for {{ now()->format('Y') }} was
      <strong>{{ $lastSerial }}</strong>. The registry is shared across the City,
      so the next number is not necessarily {{ $lastSerial + 1 }}.
    </div>
  @endif

  @foreach($awaiting as $l)
    @php $entity = $l->inspection?->entity; @endphp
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

      @php
        $fine = \App\Models\Fine::where('inspection_id', $l->inspection_id)
            ->where('status', \App\Models\Fine::PROPOSED)->first();
      @endphp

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
  @endforeach
</section>
@endif

{{-- ---------- 3. Scan ---------- --}}
@if($toScan->count())
<section class="step-card" id="step-scan">
  <div class="sc-head"><span class="sc-n">3</span> Sign, stamp, then upload the copy</div>
  <div class="desc">Referenced. Once signed by hand and stamped, upload the PDF or photograph here.</div>
  @foreach($toScan as $l)
    @php $entity = $l->inspection?->entity; @endphp
    <form method="post" action="{{ route('secretary.scan', $l) }}" enctype="multipart/form-data" class="scan-row">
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
  @endforeach
</section>
@endif

{{-- ---------- 4. Dispatch ---------- --}}
@if($toDispatch->count())
<section class="step-card" id="step-dispatch">
  <div class="sc-head"><span class="sc-n">4</span> Dispatch to the owner</div>
  <div class="desc">Signed, stamped and scanned. Send it and record how it was delivered.</div>
  @foreach($toDispatch as $l)
    @php $entity = $l->inspection?->entity; @endphp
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
  @endforeach
</section>
@endif

{{-- ---------- Issued ---------- --}}
<section id="step-issued">
  <h3>Issued</h3>
  <div class="desc">Delivered to the owner</div>
  @if($issued->count())
  <div class="tbl-wrap">
    <table>
      <thead>
        <tr>
          <th>Reference</th><th>Owner</th><th>UPI</th><th>Entity name</th><th>Location</th>
          <th>Sent to</th><th>Dispatched</th>
        </tr>
      </thead>
      <tbody>
        @foreach($issued as $l)
          @php $entity = $l->inspection?->entity; @endphp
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
            </td>
            <td>{{ $entity?->owner ?: '—' }}</td>
            <td style="font-size:12.5px">{{ $entity?->upi ?: '—' }}</td>
            <td>{{ $l->title }}</td>
            <td style="font-size:12.5px">
              {{ $entity ? (collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(', ') ?: '—') : '—' }}
            </td>
            <td style="font-size:12.5px">{{ $l->dispatched_to }}</td>
            <td style="font-size:12.5px">{{ $l->dispatched_at?->format('j M Y, H:i') }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
  @else
    <div class="empty"><b>None yet</b><span>Dispatched letters appear here.</span></div>
  @endif
</section>

@if(! $toPrint->count() && ! $awaiting->count() && ! $toScan->count() && ! $toDispatch->count())
  <section>
    <div class="empty"><b>Nothing awaiting handling</b>
      <span>Letters appear here once the Chief Inspector has approved them.</span></div>
  </section>
@endif

@endsection

@push('styles')
<style>
  .next-ref{background:var(--white);padding:12px 18px;box-shadow:var(--shadow-sm);
            border-left:4px solid var(--primary);font-family:var(--f-head);font-size:11px;
            font-weight:600;letter-spacing:.7px;text-transform:uppercase;color:var(--tertiary)}
  .next-ref strong{display:block;font-size:17px;color:var(--primary);letter-spacing:0;
                   text-transform:none;margin-top:3px}

  /* The queue, in order, as one strip instead of five loose stat tiles -
     an arrow between each reads as "then", so the order the work
     actually happens in is the thing on the page, not something the
     Secretary has to already know. */
  .flow{display:flex;align-items:stretch;gap:0;margin-bottom:24px;background:var(--white);
        box-shadow:var(--shadow-sm);overflow-x:auto}
  .flow-step{flex:1;min-width:118px;padding:16px 14px;text-align:center;text-decoration:none;
             color:var(--tertiary);border-bottom:3px solid transparent;transition:background .15s}
  .flow-step:hover{background:var(--canvas)}
  .flow-step b{display:block;font-family:var(--f-head);font-size:26px;font-weight:800;color:var(--ink)}
  .flow-step span{display:block;font-size:11px;font-weight:600;letter-spacing:.3px;
                   text-transform:uppercase;margin-top:4px;line-height:1.3}
  .flow-step.due{border-bottom-color:var(--warning)}
  .flow-step.due b{color:var(--warning)}
  .flow-step.done{border-bottom-color:var(--success)}
  .flow-step.done b{color:var(--success)}
  .flow-arrow{display:flex;align-items:center;color:var(--border);font-size:20px;flex-shrink:0;padding:0 2px}
  @media(max-width:760px){.flow{flex-wrap:wrap}.flow-arrow{display:none}.flow-step{flex:1 1 45%}}

  .step-card{border-left:4px solid var(--primary);scroll-margin-top:16px}
  .sc-head{font-family:var(--f-head);font-size:16px;font-weight:600;color:var(--ink);
           display:flex;align-items:center;gap:11px;margin-bottom:4px}
  .sc-n{display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;
        background:var(--primary);color:#fff;font-size:13px;font-weight:700;border-radius:50%;flex-shrink:0}
  .mini{font-size:11.5px;color:var(--tertiary)}
  .scan-row{display:flex;gap:14px;align-items:center;flex-wrap:wrap;padding:14px 0;
            border-top:1px solid var(--border)}
  .sr-info{flex:1;min-width:200px}
  .disp{padding:18px 0;border-top:1px solid var(--border)}
  .d-head{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;font-size:14px}
  .d-head>div:first-child{flex:1;min-width:220px}
  .d-grid{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(190px,1fr))}
  .ref-row{display:flex;gap:16px;align-items:center;flex-wrap:wrap;
           padding:16px 0;border-top:1px solid var(--border)}
  .rr-info{flex:1;min-width:220px}
  .rr-fine{background:#FFF8E1;border-left:3px solid var(--warning);padding:7px 12px;
           font-size:11px;color:#8D6E63;text-align:center;flex-shrink:0}
  .rr-fine span{display:block;font-family:var(--f-head);font-weight:600;letter-spacing:.5px;
                text-transform:uppercase;font-size:9.5px}
  .rr-fine b{display:block;font-family:var(--f-head);font-size:14px;color:var(--ink);margin-top:2px}
  .rr-fine em{display:block;font-style:normal;font-size:10px;margin-top:1px}
  .rr-ref{display:flex;align-items:center;gap:2px}
  .rr-ref input{width:110px;padding:10px 12px;border:2px solid var(--primary);
                font-family:var(--f-head);font-size:16px;font-weight:700;
                text-align:right;color:var(--primary)}
  .rr-fixed{font-family:var(--f-head);font-size:16px;font-weight:700;color:var(--tertiary)}
  .rr-acts{display:flex;gap:8px}
  #step-issued{margin-top:28px}

  /* A brief confirmation that does not move the page - the point of
     handling "Mark Printed" in place at all. */
  #inline-toast{position:fixed;left:50%;bottom:28px;transform:translate(-50%,16px);
                padding:11px 20px;font-family:var(--f-head);font-size:13px;font-weight:600;
                color:#fff;box-shadow:0 4px 18px rgba(0,0,0,.18);z-index:200;
                opacity:0;pointer-events:none;transition:opacity .2s,transform .2s}
  #inline-toast.on{opacity:1;transform:translate(-50%,0)}
  #inline-toast.ok{background:var(--success)}
  #inline-toast.err{background:var(--danger)}
  .fb-group input[type=text]{width:100%;padding:8px 11px;border:1px solid var(--border);
             font-family:var(--f-body);font-size:13px;height:35px}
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

        var count = document.getElementById('count-print');
        if (count) {
          var left = Math.max(0, parseInt(count.textContent, 10) - 1);
          count.textContent = left;
          if (left === 0) {
            document.getElementById('flow-print')?.classList.remove('due');
          }
        }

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
</script>
@endpush
