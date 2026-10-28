{{-- The fines behind the three figures under the map.

     Takes:
       $rows   Fine models, each with its entity
       $total  how many the scope really holds

     Only the fines those figures are made of - confirmed, part-paid
     or paid. A proposed fine carries no agreed amount yet and a
     waived one is no longer a debt, so neither is counted in the
     cards and neither belongs in the list behind them. The register
     is where every fine lives, whatever its standing.

     The controls carry the same classes the inspection and premises
     lists use, so the one script on the page filters, numbers and
     exports this panel too without knowing anything about fines. --}}

@php
  $exportCols = [
      'Reference', 'Case reference', 'Premises', 'Owner', 'Telephone', 'UPI',
      'District', 'Sector', 'Cell',
      'Amount', 'Paid', 'Outstanding', 'Settlement', 'Due date', 'Overdue',
      'Record',
  ];
  $exportRows = [];
@endphp

  @if(count($rows))
    <div class="list-filters">
      <input type="search" class="lf-text lf-grow"
             placeholder="Premises, owner, UPI or reference"
             aria-label="Search premises, owner, UPI or reference">

      <select class="lf-district" aria-label="District"><option value="">All districts</option></select>
      <select class="lf-sector"   aria-label="Sector"><option value="">All sectors</option></select>
      <select class="lf-cell"     aria-label="Cell"><option value="">All cells</option></select>

      {{-- The two the cards above divide the money into, fixed
           rather than built from the rows: a card opens this panel
           with one of them already chosen, and a choice that only
           exists once something matches it could not be chosen at
           all.

           They overlap on purpose. A part-paid fine is money
           received and money still owed at once, so it answers to
           both - which is exactly why the Paid card's figure and the
           Outstanding card's figure can both be traced to rows here
           without either double-counting the other. --}}
      <select class="lf-status" aria-label="Settlement">
        <option value="">Any settlement</option>
        <option value="Paid">Money received</option>
        <option value="Owing">Still owing</option>
      </select>

      <span class="lf-dates">
        <input type="date" class="lf-from" aria-label="Due from">
        <span>to</span>
        <input type="date" class="lf-to" aria-label="Due to">
      </span>

      <button type="button" class="lf-clear" hidden>Clear</button>

      <button type="button" class="lf-export" data-name="fines">
        <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M7.1 1.2h1.8v7.2l2.4-2.4 1.3 1.3L8 12 3.4 7.3l1.3-1.3 2.4 2.4z"/>
          <path d="M1.5 12.4h13v2.4h-13z"/>
        </svg>
        Export to Excel
      </button>
    </div>
  @endif

  <div class="list-head">
    <b class="lf-count">{{ number_format($total) }}</b>
    <span>{{ \Illuminate\Support\Str::plural('fine', $total) }} behind these figures</span>

    {{-- Never true while the list is whole, and left standing for
         the day somebody caps it again: a table that stops at its own
         limit without a word reads as the whole register. --}}
    @if($total > count($rows))
      <span class="list-note">newest {{ number_format(count($rows)) }} loaded, and
            what these filters search &mdash; narrow the period or the district
            on the page itself to reach the rest</span>
    @endif
  </div>

  @if(count($rows))
    <div class="list-wrap">
      <table class="esri-tbl list-tbl">
        <thead>
          <tr>
            <th class="num list-no-h">#</th>
            <th>Reference</th>
            <th>Premises</th>
            <th>Owner</th>
            <th>Location</th>
            <th class="num">Amount</th>
            <th class="num">Paid</th>
            <th class="num">Outstanding</th>
            <th>Settlement</th>
            <th>Due date</th>
            <th class="list-act"></th>
          </tr>
        </thead>
        <tbody>
          @foreach($rows as $f)
            @php
              $owed = $f->outstanding();

              /* What the row says, and what it answers to, are two
                 different things. The pill tells a reader precisely
                 where this fine stands; the tokens tell the filter
                 which of the two cards above it belongs to - and a
                 part-paid fine belongs to both, because it has put
                 money in and still owes some. */
              $settle = $owed <= 0 ? 'Paid'
                      : ((float) $f->amount_paid > 0 ? 'Part paid' : 'Unpaid');

              $settleTokens = implode('|', array_filter([
                  (float) $f->amount_paid > 0 ? 'Paid'  : null,
                  $owed > 0                   ? 'Owing' : null,
              ]));

              $due     = $f->due_date;
              $overdue = $f->isOverdue();
              $ref     = $f->case_reference ?: $f->reference;
              $place   = $f->entity;

              /* Built once: route() is asked three times a row
                 otherwise, for the same string each time. */
              $urlFine = route('fine.show', $f->id);

              $haystack = mb_strtolower(trim(implode(' ', array_filter([
                  $place?->name, $place?->owner, $place?->upi, $ref,
              ]))));

              $exportRows[$f->id] = [
                  $f->reference,
                  $f->case_reference,
                  $place?->name,
                  $place?->owner,
                  $place?->telephone,
                  $place?->upi,
                  $place?->district,
                  $place?->sector,
                  $place?->cell,
                  round((float) $f->amount, 0),
                  round((float) $f->amount_paid, 0),
                  round($owed, 0),
                  $settle,
                  $due?->toDateString(),
                  $overdue ? 'Yes' : 'No',
                  $urlFine,
              ];
            @endphp

            <tr class="rowclick {{ $overdue ? 'late' : '' }}"
                data-href="{{ $urlFine }}"
                data-id="{{ $f->id }}"
                data-district="{{ $place?->district }}"
                data-sector="{{ $place?->sector }}"
                data-cell="{{ $place?->cell }}"
                data-status="{{ $settleTokens }}"
                data-date="{{ $due?->toDateString() }}"
                data-text="{{ $haystack }}">

              <td class="num list-no">{{ $loop->iteration }}</td>
              <td class="list-upi">{{ $ref ?: '—' }}</td>
              <td class="list-name" title="{{ $place?->name }}">{{ $place?->name ?: '—' }}</td>
              <td class="list-owner" title="{{ $place?->owner }}">{{ $place?->owner ?: '—' }}</td>
              <td>
                {{ $place?->district }}@if($place?->sector) &middot; {{ $place->sector }}@endif
                @if($place?->cell)<small>{{ $place->cell }}</small>@endif
              </td>
              <td class="num">{{ number_format((float) $f->amount, 0) }}</td>
              <td class="num">{{ number_format((float) $f->amount_paid, 0) }}</td>
              <td class="num">{{ number_format($owed, 0) }}</td>
              <td>
                <span class="pill {{ $settle === 'Paid' ? 'good' : ($settle === 'Part paid' ? 'weak' : 'poor') }}">{{ $settle }}</span>
              </td>
              <td>
                {{ $due ? $due->format('d M Y') : '—' }}
                @if($overdue)<small>overdue</small>@endif
              </td>
              <td class="list-act">
                <a class="row-view" href="{{ $urlFine }}"
                   title="Open the fine">View</a>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>

      <div class="empty lf-none" hidden style="padding:34px 20px">
        <b>Nothing matches these filters</b>
        <span>Clear one of them, or search for something else.</span>
      </div>
    </div>

    <script type="application/json" class="lf-data">@json(['cols' => $exportCols, 'rows' => $exportRows])</script>
  @else
    <div class="empty" style="padding:34px 20px"><b>No confirmed fines in this scope</b></div>
  @endif
