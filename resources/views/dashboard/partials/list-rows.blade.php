{{-- One list, used by every tile that has rows behind its figure.

     Takes:
       $rows        Inspection models, already carrying their siting
                    verdict (see InspectionStats::applySitingVerdicts)
       $total       what the scope really holds, which may exceed the
                    rows loaded
       $noun        'inspection' or 'premises', for the count line
       $exportName  the stem of the downloaded file's name
       $liveTypes   code => label, for naming an activity

     Rendered on demand, into the shell the page left for it (see
     DashboardController::executiveList) - these lists are whole, and
     a whole list for a city-wide year is thousands of rows that no
     page should carry before anybody has asked for them.

     The controls carry classes rather than ids: there is more than
     one of these panels, and two elements cannot share an id. The
     script finds each panel's own controls inside that panel. --}}

@php
  /* Wider than the table shows on purpose. A spreadsheet is where
     somebody follows a case up, and a telephone number or a case
     reference missing from it sends them back into the system to look
     up what the file should already have told them. */
  $exportCols = [
      'Case reference', 'Inspection date', 'Inspection type', 'Visit number',
      'Owner', 'Telephone', 'Email',
      'UPI', 'Premises / project',
      'District', 'Sector', 'Cell', 'Village', 'Zoning', 'Latitude', 'Longitude',
      'Compliance status', 'Compliance rate', 'Earned score', 'Possible score',
      'Deliberation', 'All decisions', 'Officer', 'Report', 'Record',
  ];
  $exportRows = [];
@endphp

  @if(count($rows))
    {{-- The list's own filters, across the top in a single row, and
         narrowing the rows already here rather than asking the server
         again: no reload, and the panel stays open while a reader
         works through it. The place selectors feed each other -
         choosing a district leaves only its own sectors to choose
         from - and every option is built from the rows themselves, so
         none of them can come up empty.

         One row, and it stays one row: on a narrow screen it scrolls
         sideways rather than stacking, so the table below keeps the
         height it was given. --}}
    <div class="list-filters">
      <input type="search" class="lf-text lf-grow"
             placeholder="Premises, UPI or owner" aria-label="Search premises, UPI or owner">

      <select class="lf-activity" aria-label="Activity"><option value="">All activities</option></select>
      <select class="lf-district" aria-label="District"><option value="">All districts</option></select>
      <select class="lf-sector"   aria-label="Sector"><option value="">All sectors</option></select>
      <select class="lf-cell"     aria-label="Cell"><option value="">All cells</option></select>

      {{-- Fixed options rather than ones built from the rows: the
           Compliant tile opens this list with the filter already set,
           and a choice that only exists when something matches it
           could not be set in the first place. --}}
      <select class="lf-status" aria-label="Compliance status">
        <option value="">Any status</option>
        <option value="Compliant">Compliant</option>
        <option value="Not compliant">Not compliant</option>
      </select>

      <span class="lf-dates">
        <input type="date" class="lf-from" aria-label="From date">
        <span>to</span>
        <input type="date" class="lf-to" aria-label="To date">
      </span>

      <button type="button" class="lf-clear" hidden>Clear</button>

      {{-- Exports what is on screen, filters and all - not the scope
           behind it - so the file and the table always agree. A
           spreadsheet of 500 rows that quietly held 1,200 would be
           worse than no export at all. --}}
      <button type="button" class="lf-export" data-name="{{ $exportName }}">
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
    <span>{{ \Illuminate\Support\Str::plural($noun, $total) }} in this scope</span>

    {{-- Never true while the list is whole, and left standing for
         the day somebody caps it again: a table that stops at its own
         limit without a word reads as the whole register. --}}
    @if($total > count($rows))
      {{-- Said rather than silently truncated: a table that stops at
           500 without saying so reads as the whole register - and the
           filters above search the rows it holds, not the register
           behind them, which is worth saying in the same breath. --}}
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
            <th>Owner</th>
            <th>UPI</th>
            {{-- One column, two names: the premises' own name on a
                 petrol station, an occupied building or a wastewater
                 plant, and the project's name on a desk review or
                 ongoing construction. It is one field either way
                 (Entity::name) and a table header cannot change per
                 row, so the header names both. --}}
            <th>Premises / project</th>
            <th>Inspection date</th>
            <th>Location</th>
            <th>Inspection type</th>
            <th>Zoning</th>
            <th>Compliance status</th>
            <th class="num">Compliance rate</th>
            <th>Deliberation</th>
            <th class="list-act"></th>
          </tr>
        </thead>
        <tbody>
          @foreach($rows as $r)
            @php
              /* Everything a filter asks about, on the row that
                 answers it: the date in a form that sorts as text,
                 and one lowercased haystack for the free search so it
                 never has to touch three attributes. */
              $rowDate     = \Illuminate\Support\Carbon::parse($r->inspection_date);
              $rowActivity = $liveTypes[$r->type_code] ?? $r->type_code;
              $rowHaystack = mb_strtolower(trim(implode(' ', array_filter([
                  $r->name, $r->upi, $r->owner,
              ]))));

              /* The team's own verdict where they recorded one, and
                 the score's band where they did not - worked out by
                 the model, so this list and an inspection's own page
                 can never disagree about what was decided. The siting
                 question behind both was answered in bulk; see
                 InspectionStats::applySitingVerdicts(). */
              $rowBand      = $r->band();
              $rowCompliant = $r->isCompliant();
              $rowDecisions = $r->decisions();
              $rowStatus    = $rowCompliant ? 'Compliant' : 'Not compliant';

              /* Built once each. route() is not free, and a whole
                 list asks for these four times a row otherwise -
                 which at two thousand rows is a second of the panel's
                 time spent rebuilding the same two strings. */
              $urlReport = route('inspection.preview', $r->id);
              $urlRecord = route('inspection.show', $r->id);

              $exportRows[$r->id] = [
                  $r->case_reference,
                  $rowDate->format('d M Y'),
                  $rowActivity,
                  $r->visit_number,
                  $r->owner,
                  $r->telephone,
                  $r->email,
                  $r->upi,
                  $r->name,
                  $r->district,
                  $r->sector,
                  $r->cell,
                  $r->village,
                  $r->zoning,
                  $r->latitude,
                  $r->longitude,
                  $rowStatus,
                  round((float) $r->compliance, 1),
                  $r->earned_score,
                  $r->possible_score,
                  $rowBand['label'],
                  /* Every decision the team recorded, not just the
                     most severe one the pill shows. */
                  implode('; ', array_map(
                      fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'] ?? $d,
                      $rowDecisions
                  )),
                  $r->inspector_name,
                  $urlReport,
                  $urlRecord,
              ];
            @endphp

            {{-- The row opens the report, which is what a reader
                 scanning this list is after: what was found. The whole
                 record - history, documents, fines - is one click
                 further, behind the button at the end of the row, so
                 neither is reached by accident. --}}
            <tr class="rowclick" data-href="{{ $urlReport }}"
                data-blank="1"
                data-id="{{ $r->id }}"
                data-activity="{{ $rowActivity }}"
                data-district="{{ $r->district }}"
                data-sector="{{ $r->sector }}"
                data-cell="{{ $r->cell }}"
                data-status="{{ $rowStatus }}"
                data-date="{{ $rowDate->toDateString() }}"
                data-text="{{ $rowHaystack }}">

              <td class="num list-no">{{ $loop->iteration }}</td>
              <td class="list-owner" title="{{ $r->owner }}">{{ $r->owner ?: '—' }}</td>
              <td class="list-upi">{{ $r->upi ?: '—' }}</td>
              <td class="list-name">
                <a href="{{ $urlReport }}" target="_blank" rel="noopener"
                   title="{{ $r->name }}">{{ $r->name }}</a>
              </td>
              <td>{{ $rowDate->format('d M Y') }}</td>
              <td>
                {{ $r->district }}@if($r->sector) &middot; {{ $r->sector }}@endif
                @if($r->cell)<small>{{ $r->cell }}</small>@endif
              </td>
              <td>{{ $rowActivity }}</td>
              <td>{{ $r->zoning ?: '—' }}</td>
              <td><span class="pill {{ $rowCompliant ? 'good' : 'poor' }}">{{ $rowStatus }}</span></td>
              <td class="num">{{ round((float) $r->compliance, 1) }}%</td>
              <td>
                <span class="pill {{ $rowBand['tone'] }}">{{ $rowBand['label'] }}</span>
                @if(count($rowDecisions) > 1)
                  {{-- The most severe carries the pill; the rest are
                       counted rather than dropped, so a row showing
                       "Removal" never hides the fine beside it. --}}
                  <small>+{{ count($rowDecisions) - 1 }} more</small>
                @endif
              </td>
              <td class="list-act">
                <a class="row-view" href="{{ $urlRecord }}"
                   title="Open the full record">View</a>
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

    {{-- The export's own copy of each row, wider than the table:
         held once per pane as a table of values rather than as
         attributes on every cell, which keeps the markup the browser
         has to parse down to what the screen actually shows. --}}
    <script type="application/json" class="lf-data">@json(['cols' => $exportCols, 'rows' => $exportRows])</script>
  @else
    <div class="empty" style="padding:34px 20px"><b>No {{ \Illuminate\Support\Str::plural($noun, 2) }} in this scope</b></div>
  @endif
