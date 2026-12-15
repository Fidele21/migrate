@extends('layouts.app')
@section('title', 'Fines')

@section('content')

@php
  $q = collect($filters)->filter()->all();

  $money = fn ($n) => number_format((float) $n, 0);

  /* Each figure links to the list filtered by its status. Overdue and
     pending are both confirmed fines, distinguished by whether the due
     date has passed, so they share a status and differ by a flag. */
  $link = fn (array $extra = []) => route('fine.index',
      array_merge(collect($filters)->except(['status', 'scope'])->filter()->all(), $extra));
@endphp

{{-- ══════════ Filter bar ══════════ --}}
{{-- data-sector/data-cell carry the current selection past the cascading
     script's rebuild of those two selects on load - see the shared #fpanel
     script in layouts.app, which reads them to keep a filter chosen before
     a page reload selected rather than silently falling back to "All". --}}
<form method="get" class="fbar" id="fpanel"
      data-sector="{{ $filters['sector'] }}" data-cell="{{ $filters['cell'] }}">
  {{-- Carries a Recovery-dashboard drill-through (see FineController::index())
       forward across any later filter change - there is no visible control
       for it here, so without this hidden field the next auto-submit would
       silently drop back to the unscoped register. --}}
  @if($filters['scope'] ?? null)
    <input type="hidden" name="scope" value="{{ $filters['scope'] }}">
  @endif
  <div class="fb-fields">
    <div class="fb-group">
      <label for="district">District</label>
      <select name="district" id="district">
        <option value="">All districts</option>
        @foreach(array_keys(config('kigali')) as $d)
          <option value="{{ $d }}" @selected(($filters['district'] ?? '') === $d)>{{ $d }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="sector">Sector</label>
      <select name="sector" id="sector">
        <option value="">All sectors</option>
      </select>
    </div>

    <div class="fb-group">
      <label for="cell">Cell</label>
      <select name="cell" id="cell">
        <option value="">All cells</option>
      </select>
    </div>

    <div class="fb-group">
      <label for="status">Status</label>
      <select name="status" id="status">
        <option value="">Any status</option>
        @foreach([
            'confirmed' => 'Unpaid',
            'part_paid' => 'Part paid',
            'paid'      => 'Paid',
        ] as $k => $label)
          <option value="{{ $k }}" @selected(($filters['status'] ?? '') === $k)>{{ $label }}</option>
        @endforeach
      </select>
    </div>

    <div class="fb-group">
      <label for="from">Proposed from</label>
      <input type="date" name="from" id="from" max="{{ date('Y-m-d') }}"
             value="{{ $filters['from'] }}">
    </div>

    <div class="fb-group">
      <label for="to">To</label>
      <input type="date" name="to" id="to" max="{{ date('Y-m-d') }}"
             value="{{ $filters['to'] }}">
    </div>

    <div class="fb-group">
      <label for="q">Search</label>
      <input type="text" name="q" id="q" value="{{ $filters['q'] }}"
             placeholder="Reference, owner, premises or UPI">
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('fine.export', $q) }}" class="fb-export">Excel</a>
    </div>

    <div class="fb-group fb-end">
      <label>&nbsp;</label>
      <a href="{{ route('fine.index') }}" class="fb-reset {{ $active ? 'live' : '' }}">
        Reset @if($active)<i>{{ $active }}</i>@endif
      </a>
    </div>
  </div>
</form>

{{-- ══════════ What is owed, at each stage ══════════ --}}
<div class="fig-row">
  {{-- A proposal is not a debt, and the Recovery Officer only ever
       collects what is owed - a proposed fine never reaches them at
       all, see FineController::collectorOnly(), so this card would
       read "0" on every visit. Dropped rather than shown permanently
       empty. --}}
  @unless($collectorOnly)
  {{-- "Proposed" is what the Secretary can actually confirm today: a
       proposal whose letter is attached. One with no letter cannot be
       confirmed at all, and counting it here made a figure that never
       moved however much work was done - it is the card beside this
       one instead. --}}
  <a href="{{ $link(['scope' => 'ready']) }}" class="fig">
    <span class="f-label">Proposed</span>
    <b class="f-value">{{ $money($figures['proposed']) }}</b>
    <span class="f-note">
      {{ $counts['proposed'] }} {{ Str::plural('fine', $counts['proposed']) }} ready to confirm
    </span>
  </a>

  {{-- Blocked, and named as blocked. A row loaded from the paper
       register arrives with no scan, and nothing it says becomes owed
       until the letter that served it is attached - so this is the
       queue to work through, and the figure held up behind it. --}}
  @if($counts['awaiting'] > 0)
  <a href="{{ $link(['scope' => 'awaiting']) }}" class="fig bad">
    <span class="f-label">Awaiting letter</span>
    <b class="f-value">{{ $money($figures['awaiting']) }}</b>
    <span class="f-note">
      {{ $counts['awaiting'] }} {{ Str::plural('fine', $counts['awaiting']) }} cannot be confirmed yet
    </span>
  </a>
  @endif
  @endunless

  {{-- "Approved" is everything confirmed against a letter and not
       withdrawn since - confirmed, part paid and paid alike. Paying a
       fine does not unapprove it, so the paid rows stay in: this is
       how much the City has levied, not how much is left to collect,
       which is the outstanding card further along. Its link therefore
       uses the "recoverable" scope, the one that carries paid with it
       - "unpaid" would open a list missing every settled row the
       figure above it counts. --}}
  <a href="{{ $link(['scope' => 'recoverable']) }}" class="fig ok">
    <span class="f-label">Approved</span>
    <b class="f-value">{{ $money($figures['approved']) }}</b>
    <span class="f-note">
      {{ $counts['approved'] }} confirmed against the letter
    </span>
  </a>

  <a href="{{ $link(['status' => 'paid']) }}" class="fig paid">
    <span class="f-label">Paid</span>
    <b class="f-value">{{ $money($figures['paid']) }}</b>
    <span class="f-note">{{ $counts['paid'] }} with a payment recorded</span>
  </a>

  {{-- Pending and overdue are this same figure split by whether the due
       date has passed - shown here as one headline total, with the two
       slices of it right after. --}}
  <a href="{{ $link(['scope' => 'unpaid']) }}" class="fig ok">
    <span class="f-label">Total outstanding</span>
    <b class="f-value">{{ $money($figures['pending'] + $figures['overdue']) }}</b>
    <span class="f-note">
      {{ $counts['outstanding'] }} {{ Str::plural('fine', $counts['outstanding']) }} still owed, in full or in part
    </span>
  </a>

  <a href="{{ $link(['scope' => 'pending']) }}" class="fig warn">
    <span class="f-label">Pending</span>
    <b class="f-value">{{ $money($figures['pending']) }}</b>
    <span class="f-note">{{ $counts['pending'] }} owed, not yet due</span>
  </a>

  <a href="{{ $link(['scope' => 'overdue']) }}" class="fig bad">
    <span class="f-label">Overdue</span>
    <b class="f-value">{{ $money($figures['overdue']) }}</b>
    <span class="f-note">{{ $counts['overdue'] }} past the due date</span>
  </a>

  @if($canConfirmPayment && $pendingPayments->isNotEmpty())
  <a href="#awaiting-confirmation" class="fig warn">
    <span class="f-label">Awaiting confirmation</span>
    <b class="f-value">{{ $pendingPayments->count() }}</b>
    <span class="f-note">
      {{ $money($pendingPayments->sum('amount')) }} RWF recorded by an Assistant Recovery Officer
    </span>
  </a>
  @endif
</div>

{{-- ══════════ Payments an Assistant Recovery Officer recorded ══════════
     Hidden until the "Awaiting confirmation" card above is opened - see
     #awaiting-confirmation:target in the styles below - rather than
     shown on every visit to a page that is otherwise about fines, not
     individual payments. --}}
@if($canConfirmPayment && $pendingPayments->isNotEmpty())
<section id="awaiting-confirmation">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap">
    <h3>Payments awaiting confirmation</h3>
    <a href="#_" class="btn btn-ghost btn-sm">Hide</a>
  </div>
  <form method="post" action="{{ route('fine.payment.confirm.bulk') }}"
        onsubmit="if(!this.querySelector('.pp-check:checked')){alert('Choose at least one payment to confirm.');return false;}">
    @csrf
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th><input type="checkbox" id="pp-select-all"></th>
            <th>Date</th>
            <th>Reference</th>
            <th>Premises</th>
            <th class="num">Amount</th>
            <th>Recorded by</th>
          </tr>
        </thead>
        <tbody>
          @foreach($pendingPayments as $p)
            <tr>
              <td><input type="checkbox" name="payment_ids[]" value="{{ $p->id }}" class="pp-check"></td>
              <td style="white-space:nowrap">{{ $p->paid_on->format('j M Y') }}</td>
              <td><a href="{{ route('fine.show', $p->fine) }}">{{ $p->fine->reference ?: $p->fine->case_reference ?: '—' }}</a></td>
              <td>{{ $p->fine->entity->name ?? '—' }}</td>
              <td class="num">{{ $money($p->amount) }}</td>
              <td style="font-size:12.5px">{{ $p->recorder?->name }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
    <div style="margin-top:14px">
      <button type="submit" class="btn btn-success">Confirm selected</button>
    </div>
  </form>
</section>
<script>
  document.getElementById('pp-select-all')?.addEventListener('change', function () {
    document.querySelectorAll('.pp-check').forEach(function (cb) { cb.checked = this.checked; }.bind(this));
  });
</script>
@endif


{{-- ══════════ The register ══════════ --}}
<section>
  <h3>
    Fines on record
    <span class="mini" style="font-weight:400">
      {{ number_format($fines->total()) }} {{ Str::plural('fine', $fines->total()) }}@if($fines->hasPages()),
        showing {{ number_format($fines->firstItem()) }}&ndash;{{ number_format($fines->lastItem()) }}@endif
    </span>
  </h3>

  {{-- Opened from the "Awaiting letter" card, which is a worklist as
       much as a figure: say what unblocks these rows, and where a whole
       register of them is worked through at once rather than one page
       at a time. --}}
  @if(($filters['scope'] ?? null) === 'awaiting')
    <div class="note" style="border-left-color:var(--danger)">
      <strong>These are waiting on the letter that served them</strong>
      A typed or uploaded row is not proof that a business was told what it owes — the
      signed letter is, and it is what would be produced if the debt were ever disputed.
      Open a fine to attach its scan; it can be confirmed straight afterwards, and the
      amount moves from <em>Awaiting letter</em> to <em>Proposed</em> as it does.
      @if($canConfirm)
        A register loaded from a spreadsheet is worked through in its own screen —
        <a href="{{ route('fine.import.index') }}">the registers</a>, under
        <em>Awaiting letter</em>.
      @endif
    </div>
  @endif
  
  <div class="tbl-wrap">
    <table>
      <thead>
        <tr>
          <th>Reference</th>
          <th>Premises</th>
          <th>District</th>
          <th class="num">Amount</th>
          <th class="num">Paid</th>
          <th class="num">Outstanding</th>
          <th>Due</th>
          <th>Status</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        @forelse($fines as $f)
          @php
            $over = $f->isOverdue();
            $tone = match ($f->status) {
                'paid'      => 'good',
                'part_paid' => 'weak',
                'proposed'  => 'na',
                'waived', 'cancelled' => 'na',
                default     => $over ? 'poor' : 'weak',
            };
          @endphp
          <tr class="{{ $over ? 'overdue' : '' }}">
            <td>
              {{-- The letter's own reference, as it is written on the
                   letter - not the platform's internal tracking number -
                   and linked straight to the letter where one can be
                   opened. See Fine::letterLink(). --}}
              @php $link = $f->letterLink(auth()->user()); @endphp
              @if($link)
                <a href="{{ $link['url'] }}" @if($link['kind'] === 'scan') target="_blank" @endif>
                  {{ $link['reference'] }}
                </a>
              @else
                {{ $f->case_reference ?: '—' }}
              @endif
            </td>
            <td>
              {{ $f->entity->name ?? '—' }}
              @if($f->entity?->owner)<br><span class="mini">{{ $f->entity->owner }}</span>@endif
            </td>
            <td style="font-size:12.5px">
              {{ $f->entity->district ?? '—' }}
              @if($f->entity?->sector)
                <br><span class="mini">{{ collect([$f->entity->sector, $f->entity->cell])->filter()->implode(' · ') }}</span>
              @endif
              @if($f->building_category)
                <br><span class="mini">{{ $f->building_category }}</span>
              @endif
            </td>
            <td class="num">{{ $money($f->amount) }}</td>
            <td class="num">{{ $f->amount_paid ? $money($f->amount_paid) : '—' }}</td>
            <td class="num">
              {{ $f->isPayable() ? $money($f->outstanding()) : '—' }}
            </td>
            <td style="font-size:12.5px">
              {{ $f->due_date?->format('j M Y') ?: '—' }}
              @if($over)<br><span class="late">{{ $f->due_date->diffForHumans() }}</span>@endif
            </td>
            <td>
              <span class="pill {{ $tone }}">
                {{ $f->status === 'confirmed' ? 'Unpaid' : Str::headline($f->status) }}
              </span>
              @if($f->removal_ordered)
                <br><span class="pill poor">Remove</span>
              @endif
            </td>
            <td class="num">
              <a href="{{ route('fine.show', $f) }}" class="btn btn-ghost btn-sm">Open</a>
            </td>
          </tr>
        @empty
          <tr>
            <td colspan="9" style="text-align:center;color:var(--tertiary);padding:34px">
              @if($active)
                No fine matches this selection.
              @else
                No fines on record. A fine is proposed from the faults found at
                an inspection, once its report has been signed.
              @endif
            </td>
          </tr>
        @endforelse
      </tbody>
    </table>
  </div>

  {{-- The register is read a page at a time. It had been printed whole,
       which on some thousands of rows is a page nobody can read and,
       with every row's relations loaded to print it, more memory than
       PHP is given. The figures above still describe all of it - they
       are counted by the database, not by what is on this page. --}}
  @if($fines->hasPages())
    <div style="margin-top:18px">{{ $fines->links() }}</div>
  @endif
</section>

@endsection

@push('styles')
<style>
  /* ---- What is owed at each stage ----
     auto-fit rather than a fixed column count: how many cards show up
     varies by role and by what is currently pending, so a fixed
     repeat() either leaves a ragged gap or squeezes an extra card
     into a row sized for fewer. */
  .fig-row{display:grid;gap:10px;grid-template-columns:repeat(2,1fr);margin-bottom:16px}
  @media(min-width:700px){.fig-row{grid-template-columns:repeat(auto-fit,minmax(160px,1fr))}}

  .fig{background:var(--white);box-shadow:var(--shadow-sm);padding:12px 15px;
       border-top:3px solid var(--tertiary);text-decoration:none;display:block;
       transition:all .18s}
  .fig:hover{box-shadow:var(--shadow);transform:translateY(-1px)}
  .fig.ok{border-top-color:var(--primary)}
  .fig.paid{border-top-color:var(--success)}
  .fig.warn{border-top-color:var(--warning)}
  .fig.bad{border-top-color:var(--danger)}
  .fig.quiet{border-top-color:var(--border);opacity:.9;cursor:default}
  .fig.quiet:hover{box-shadow:var(--shadow-sm);transform:none}

  .f-label{display:block;font-family:var(--f-head);font-size:8.5px;font-weight:600;
           letter-spacing:.9px;text-transform:uppercase;color:var(--tertiary);line-height:1.3}
  .f-value{display:block;font-family:var(--f-head);font-size:20px;font-weight:800;
           color:var(--ink);line-height:1.15;margin-top:3px;font-variant-numeric:tabular-nums}
  .fig.ok .f-value{color:var(--primary)}
  .fig.paid .f-value{color:var(--success)}
  .fig.warn .f-value{color:#B8860B}
  .fig.bad .f-value{color:var(--danger)}
  .f-note{display:block;font-size:10px;color:var(--body-text);margin-top:2px;line-height:1.4}

  tr.overdue td{background:#FFF8F7}
  .late{font-size:10.5px;color:var(--danger);font-family:var(--f-head);font-weight:600}
  .mini{font-size:11px;color:var(--tertiary)}

  .fb-export{display:inline-flex;align-items:center;height:35px;padding:0 15px;
             background:var(--success);color:#fff;text-decoration:none;
             font-family:var(--f-head);font-size:10.5px;font-weight:600;letter-spacing:.8px;
             text-transform:uppercase;transition:background .2s;white-space:nowrap}
  .fb-export:hover{background:var(--success-hover)}
  .fb-group input[type=text],.fb-group input[type=date]{width:100%;padding:8px 11px;
             border:1px solid var(--border);font-family:var(--f-body);font-size:13px;height:35px}
  .fb-group input:focus{outline:none;border-color:var(--primary)}

  .note{padding:14px 18px;margin-bottom:18px;font-size:14px;line-height:1.65;
        border-left:4px solid var(--primary);background:#E8F4FA;max-width:900px}
  .note strong{display:block;font-family:var(--f-head);font-size:11px;font-weight:600;
               letter-spacing:.9px;text-transform:uppercase;margin-bottom:5px;color:var(--primary)}
  .note.warn{border-left-color:var(--warning);background:#FFF8E5;color:#6B4A00}
  .note.warn strong{color:#8A6D00}

  /* ---- The panel of payments not yet confirmed: closed until the card above
     is clicked, open once its #awaiting-confirmation anchor is the
     page's current target, closed again by the panel's own "Hide"
     link, which simply points at an id nothing on the page has. ---- */
  #awaiting-confirmation{display:none;scroll-margin-top:16px}
  #awaiting-confirmation:target{display:block}
</style>
@endpush