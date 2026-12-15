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

  /* What the one date button says while it is shut. Either end on its
     own is still a range - "since March" and "up to March" are both
     things a reader asks for - so each is named rather than only the
     pair. */
  $day = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('j M Y');

  $dateLabel = match (true) {
      (bool) ($filters['from'] && $filters['to']) => $day($filters['from']) . ' – ' . $day($filters['to']),
      (bool) $filters['from']                     => 'Since ' . $day($filters['from']),
      (bool) $filters['to']                       => 'Up to ' . $day($filters['to']),
      default                                     => 'Any date',
  };
@endphp

{{-- ══════════ The filter ══════════
     One line, the operations screens' own - see
     dashboard/partials/ops-filter-skin.blade.php, which the executive
     dashboard wears too. It was nine stacked label-and-control groups
     that wrapped to three rows on any normal screen, and the register
     those rows are about began below the fold.

     data-sector/data-cell carry the current selection past the
     cascading script's rebuild of those two selects on load - see the
     shared #fpanel script in layouts.app, which reads them to keep a
     filter chosen before a page reload selected rather than silently
     falling back to "All". The date button and its popover are that
     same script's, which is why the two inputs keep their ids. --}}
<div class="ops-filters">
  <form method="get" class="of-bar" id="fpanel"
        data-sector="{{ $filters['sector'] }}" data-cell="{{ $filters['cell'] }}">
    {{-- Carries a Recovery-dashboard drill-through (see
         FineController::index()) forward across any later filter
         change - there is no visible control for it here, so without
         this hidden field the next auto-submit would silently drop
         back to the unscoped register. --}}
    @if($filters['scope'] ?? null)
      <input type="hidden" name="scope" value="{{ $filters['scope'] }}">
    @endif

    <span class="of-fixed">Fine register</span>
    <span class="of-div" aria-hidden="true"></span>

    <select class="of-sel {{ $filters['district'] ? 'on' : '' }}"
            name="district" id="district" aria-label="District">
      <option value="">All districts</option>
      @foreach(array_keys(config('kigali')) as $d)
        <option value="{{ $d }}" @selected(($filters['district'] ?? '') === $d)>{{ $d }}</option>
      @endforeach
    </select>

    <select class="of-sel {{ $filters['sector'] ? 'on' : '' }}"
            name="sector" id="sector" aria-label="Sector">
      <option value="">All sectors</option>
    </select>

    <select class="of-sel {{ $filters['cell'] ? 'on' : '' }}"
            name="cell" id="cell" aria-label="Cell">
      <option value="">All cells</option>
    </select>

    <span class="of-div" aria-hidden="true"></span>

    <select class="of-sel {{ $filters['status'] ? 'on' : '' }}"
            name="status" id="status" aria-label="Status"
            onchange="this.form.submit()">
      <option value="">Any status</option>
      @foreach([
          'confirmed' => 'Unpaid',
          'part_paid' => 'Part paid',
          'paid'      => 'Paid',
      ] as $k => $label)
        <option value="{{ $k }}" @selected(($filters['status'] ?? '') === $k)>{{ $label }}</option>
      @endforeach
    </select>

    {{-- Two dates behind one button, as on the dashboard: a range is
         asked for rarely and took a third of the line standing open.
         No "period" field here - this register is narrowed by the two
         dates themselves, and the shared script only writes that
         field where a page has one. --}}
    <div class="date-field of-date">
      <button type="button" class="date-btn of-datebtn {{ $filters['from'] || $filters['to'] ? 'on' : '' }}"
              id="date-btn" aria-expanded="false" aria-controls="date-pop">
        <span>{{ $dateLabel }}</span><i>&#9662;</i>
      </button>

      <div class="date-pop" id="date-pop">
        <div class="dp-custom">
          <div class="dp-group">Proposed between</div>
          <div class="dp-row">
            <label for="from">From</label>
            <input type="date" name="from" id="from" max="{{ date('Y-m-d') }}"
                   value="{{ $filters['from'] }}">
          </div>
          <div class="dp-row">
            <label for="to">To</label>
            <input type="date" name="to" id="to" max="{{ date('Y-m-d') }}"
                   value="{{ $filters['to'] }}">
          </div>
          <button type="button" class="btn btn-primary btn-sm dp-apply" id="date-apply">Apply range</button>
        </div>
      </div>
    </div>

    <input type="text" class="of-txt {{ $filters['q'] ? 'on' : '' }}"
           name="q" id="q" value="{{ $filters['q'] }}"
           placeholder="Reference, owner, premises or UPI" aria-label="Search">

    <div class="of-right">
      <a href="{{ route('fine.export', $q) }}" class="of-act"
         title="Download this register as a spreadsheet">Excel</a>

      @if($active)
        <a class="of-clear" href="{{ route('fine.index') }}"
           title="Drop every filter">Clear <i>{{ $active }}</i></a>
      @endif
    </div>
  </form>
</div>

{{-- ══════════ What is owed, at each stage ══════════
     One strip, not a grid of cards. .flow is the platform's own - the
     registry's five stages wear it on two screens already - and it
     puts seven figures in the height two rows of tiles were taking,
     which on this page is the difference between seeing the register
     and scrolling to it. Each cell still opens the rows behind its own
     figure, which is what makes the strip navigation and not
     decoration. --}}
<nav class="flow fig-flow" aria-label="What is owed, at each stage">
  {{-- A proposal is not a debt, and the Recovery Officer only ever
       collects what is owed - a proposed fine never reaches them at
       all, see FineController::collectorOnly(), so these two would
       read "0" on every visit. Dropped rather than shown permanently
       empty. --}}
  @unless($collectorOnly)
  {{-- "Proposed" is what the Secretary can actually confirm today: a
       proposal whose letter is attached. One with no letter cannot be
       confirmed at all, and counting it here made a figure that never
       moved however much work was done - it is the cell beside this
       one instead. --}}
  <a href="{{ $link(['scope' => 'ready']) }}" class="flow-step">
    <b>{{ $money($figures['proposed']) }}</b>
    <span>Proposed</span>
    <small>{{ number_format($counts['proposed']) }} ready to confirm</small>
  </a>

  {{-- Blocked, and named as blocked. A row loaded from the paper
       register arrives with no scan, and nothing it says becomes owed
       until the letter that served it is attached - so this is the
       queue to work through, and the figure held up behind it. --}}
  @if($counts['awaiting'] > 0)
  <a href="{{ $link(['scope' => 'awaiting']) }}" class="flow-step over">
    <b>{{ $money($figures['awaiting']) }}</b>
    <span>Awaiting letter</span>
    <small>{{ number_format($counts['awaiting']) }} cannot be confirmed yet</small>
  </a>
  @endif
  @endunless

  {{-- "Approved" is everything confirmed against a letter and not
       withdrawn since - confirmed, part paid and paid alike. Paying a
       fine does not unapprove it, so the paid rows stay in: this is
       how much the City has levied, not how much is left to collect,
       which is the outstanding cell further along. Its link therefore
       uses the "recoverable" scope, the one that carries paid with it
       - "unpaid" would open a list missing every settled row the
       figure above it counts. --}}
  <a href="{{ $link(['scope' => 'recoverable']) }}" class="flow-step">
    <b>{{ $money($figures['approved']) }}</b>
    <span>Approved</span>
    <small>{{ number_format($counts['approved']) }} confirmed against the letter</small>
  </a>

  <a href="{{ $link(['status' => 'paid']) }}" class="flow-step done">
    <b>{{ $money($figures['paid']) }}</b>
    <span>Paid</span>
    <small>{{ number_format($counts['paid']) }} with a payment recorded</small>
  </a>

  {{-- Pending and overdue are this same figure split by whether the
       due date has passed - one total, with the two slices of it
       right after. --}}
  <a href="{{ $link(['scope' => 'unpaid']) }}" class="flow-step">
    <b>{{ $money($figures['pending'] + $figures['overdue']) }}</b>
    <span>Outstanding</span>
    <small>{{ number_format($counts['outstanding']) }} still owed, in full or in part</small>
  </a>

  <a href="{{ $link(['scope' => 'pending']) }}" class="flow-step due">
    <b>{{ $money($figures['pending']) }}</b>
    <span>Pending</span>
    <small>{{ number_format($counts['pending']) }} owed, not yet due</small>
  </a>

  <a href="{{ $link(['scope' => 'overdue']) }}" class="flow-step over">
    <b>{{ $money($figures['overdue']) }}</b>
    <span>Overdue</span>
    <small>{{ number_format($counts['overdue']) }} past the due date</small>
  </a>

  @if($canConfirmPayment && $pendingPayments->isNotEmpty())
  <a href="#awaiting-confirmation" class="flow-step due">
    <b>{{ $money($pendingPayments->sum('amount')) }}</b>
    <span>Awaiting confirmation</span>
    <small>{{ number_format($pendingPayments->count()) }} recorded by an Assistant Recovery Officer</small>
  </a>
  @endif
</nav>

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
    <span class="mini">
      {{ number_format($fines->total()) }} {{ Str::plural('fine', $fines->total()) }}@if($fines->hasPages()),
        showing {{ number_format($fines->firstItem()) }}&ndash;{{ number_format($fines->lastItem()) }}@endif
    </span>
  </h3>

  {{-- Opened from the "Awaiting letter" card, which is a worklist as
       much as a figure: say what unblocks these rows, and where a whole
       register of them is worked through at once rather than one page
       at a time. --}}
  @if(($filters['scope'] ?? null) === 'awaiting')
    <div class="note bad">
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
{{-- Inter, for the same reason the executive dashboard loads it: this
     screen is almost entirely figures, and Inter's are tabular by
     design, so a column of francs reads as a column. --}}
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  {{-- The operations skin, as the executive dashboard and the One Stop
       Center portal wear it: the green header, Inter, the ArcGIS light
       palette, outlined panels and the tight sizes that go with them.
       The register is read by the same people in the same sitting as
       that dashboard - a figure is clicked there and lands here - and
       it had been arriving at a different-looking screen. --}}
  @include('dashboard.partials.ops-skin')
  {{-- And the filter line those screens wear, now shared. --}}
  @include('dashboard.partials.ops-filter-skin')

  /* ═══════ What the skin assumes that this page does not ═══════
     ops-skin hides the topbar's own name badge and link buttons,
     because the dashboard draws its own My Box button down in the
     filter row. This page draws none, and a register with no way to
     My Box and no way to tell who is signed in is a dead end. So they
     come back - on the green header, where the skin has already put
     white type and a translucent border for them. (The theme toggle
     is a button, not a link, so the skin never hid it; only the
     dashboard does, and only because it redraws it.)

     a.tb-btn, not .tb-btn: the skin hides these with an element-plus-
     class selector, which a bare class cannot outweigh however late it
     is declared, and My Box would have gone on being invisible. */
  .tb-right .who{display:flex}
  .tb-right .tb-box,
  .tb-right a.tb-btn{display:inline-flex;
                     border-color:rgba(255,255,255,.55);color:#fff}
  .tb-right a.tb-btn:hover{background:rgba(255,255,255,.18);color:#fff}
  .tb-right a.tb-btn.tb-box.on{background:rgba(255,255,255,.22);color:#fff}
  .tb-right .who b,.tb-right .who span{color:#fff}
  /* The badges on My Box keep their own colours - they are the one
     thing on this header that is not decoration. */
  .tb-right .tb-count{color:#fff}

  /* The skin's one-screen box is for a dashboard that fits one screen.
     A register is a table with a pager under it and is read by
     scrolling, so it keeps the page's own height and the window's own
     scrollbar - an inner scroller here would put a second bar beside
     the first and hide the pager below the fold of a box nobody knew
     they were in. */
  .content{height:auto;overflow-y:visible;padding:8px 10px}

  /* ═══════ The figure strip ═══════
     .flow is the platform's, and it was drawn for counts: 30px figures
     in cells 118px wide. These are francs, ten digits of them, and
     they carry a line of explanation each. Same strip, outlined like
     every other panel in this skin, one step down the type scale. */
  .fig-flow{border:1px solid var(--esri-line);box-shadow:none;margin-bottom:8px}
  .fig-flow .flow-step{min-width:136px;padding:7px 10px 8px;text-align:left;
                       border-bottom:0;border-left:3px solid transparent}
  .fig-flow .flow-step + .flow-step{border-left-width:3px;
                                    box-shadow:-1px 0 0 0 var(--esri-line)}
  .fig-flow .flow-step b{font-size:17px;font-weight:800;letter-spacing:-.3px;
                         color:var(--esri-figure);font-variant-numeric:tabular-nums}
  .fig-flow .flow-step span{font-size:10px;letter-spacing:.5px;margin-top:2px;
                            color:var(--tertiary)}
  .fig-flow .flow-step small{display:block;font-family:var(--f-body);font-size:10.5px;
                             font-weight:400;letter-spacing:0;text-transform:none;
                             color:var(--body-text);margin-top:3px;line-height:1.35}
  .fig-flow .flow-step:hover{background:var(--esri-tint)}
  /* The tones, as border-left here rather than the strip's own
     border-bottom - the cells are read across, and a rule under one of
     seven reads as an underline rather than as that cell's colour. */
  .fig-flow .flow-step.due{border-left-color:var(--warning)}
  .fig-flow .flow-step.done{border-left-color:var(--success)}
  .fig-flow .flow-step.over{border-left-color:var(--danger)}
  .fig-flow .flow-step.due b,
  .fig-flow .flow-step.done b,
  .fig-flow .flow-step.over b{color:var(--esri-figure)}
  @media(max-width:760px){.fig-flow .flow-step{flex:1 1 45%}}

  /* ═══════ The register ═══════
     Outlined like every other panel in this skin, and tight enough
     that a page of fifty is a page rather than a scroll. */
  section{background:var(--esri-el);border:1px solid var(--esri-line);
          box-shadow:none;padding:8px 10px;margin:0 0 8px}
  section>h3{font-size:14.5px;font-weight:700;color:var(--esri-text);margin-bottom:6px}
  table{font-size:12px}
  th{font-size:10px;letter-spacing:.5px;padding:6px 8px}
  td{padding:6px 8px}

  tr.overdue td{background:var(--esri-tint)}
  .late{font-family:var(--f-head);font-size:10px;font-weight:700;color:var(--danger)}
  /* font-weight because .mini is used inside an h3 here, which is
     var(--f-head) at 700 - a caption has no business inheriting it. */
  .mini{font-size:11px;font-weight:400;color:var(--tertiary)}

  /* ---- The panel of payments not yet confirmed: closed until the card above
     is clicked, open once its #awaiting-confirmation anchor is the
     page's current target, closed again by the panel's own "Hide"
     link, which simply points at an id nothing on the page has. ---- */
  #awaiting-confirmation{display:none;scroll-margin-top:16px}
  #awaiting-confirmation:target{display:block}
</style>
@endpush