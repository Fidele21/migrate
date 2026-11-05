{{-- A follow-up list: who and where, where it stood, where it stands,
     which way it moved, what was done, and what is left.

     Drawn three times from here - every follow-up inspection, the
     buildings that came up, and the ones that did not - because the
     three differ only in which rows they hold. A reader comparing them
     should be reading the same columns in the same order, and three
     copies of this markup would drift apart the first time one of them
     gained a column.

     Six columns, where there were eleven. Four of those held a single
     word each - building, UPI, district, sector - beside two holding
     whole paragraphs, which on a printed page is a table nobody can
     read. Everything naming the premises is one cell now; see
     DashboardController::listRow().

     The filter row and the row attributes under it are the ones
     list-rows.blade.php uses, and the same script wires both: place, a
     free search, and a movement filter standing where that list keeps
     its compliance status. See the panel script in
     dashboard/executive.blade.php.

     Expects: $rows, $caption, $note, $emptyTitle, $emptyLine,
              $exportName. --}}
@php
  $moves = \App\Services\InspectionStats::MOVEMENTS;

  /* The pill tone for each direction. "No change" is its own flat
     grey rather than borrowed from a compliance band - it is not a
     verdict on the building, only a statement that nothing moved. */
  $tone = ['improved' => 'good', 'declined' => 'poor', 'unchanged' => 'flat'];

  /* The movement's colour in a file. Not the same word as the pill's
     class - the platform calls a bad band "poor" and the export
     palette calls it "bad" - so the two are mapped rather than
     assumed to match. */
  $ink = ['improved' => 'good', 'declined' => 'bad', 'unchanged' => 'flat'];

  /* The columns on screen, in the order they are on screen. A file
     that quietly held different columns from the table it came from
     would be a second document, and this is meant to be the same one
     taken away. */
  $exportCols = [
      'Entity Information', 'Previous Inspection', 'Recent Inspection',
      'Compliance Change', 'Change made', 'Outstanding Recommendations',
  ];
  $exportRows = [];

  /* An exported cell: one toned line, or a stack of them. The tone
     names are TableExport's, which colours the PDF and the Word
     document - the same four colours this page's own pills use. */
  $tint  = fn ($text, $tone = null) => ['t' => (string) $text, 'c' => $tone];
  $stack = fn (array $lines) => ['p' => array_map(
      fn ($l) => ['t' => $l['text'], 'c' => $l['tone'], 'k' => $l['kind']],
      $lines
  )];

  /* How far it moved, said the way the City says it: "Risen by 10.5%",
     not a signed number a reader has to work out the sign of. */
  $moved = function ($r) use ($moves) {
      if ($r->direction === 'unchanged') {
          return 'No change';
      }

      return ($r->direction === 'improved' ? 'Risen by ' : 'Reduced by ')
           . abs($r->delta) . '%';
  };
@endphp

@if($rows->count())
  <div class="list-filters">
    <input type="search" class="lf-text lf-grow"
           placeholder="Building, UPI or owner" aria-label="Search building, UPI or owner">

    <select class="lf-district" aria-label="District"><option value="">All districts</option></select>
    <select class="lf-sector"   aria-label="Sector"><option value="">All sectors</option></select>
    <select class="lf-cell"     aria-label="Cell"><option value="">All cells</option></select>

    {{-- Which way the building moved. Fixed options rather than ones
         built from the rows, the way the inspection list's own status
         filter is: the three directions exist whether or not anything
         in this scope went that way, and a reader looking for the ones
         that fell should be told there are none rather than offered no
         way to ask. --}}
    <select class="lf-status" aria-label="Compliance change">
      <option value="">Any change</option>
      @foreach($moves as $m)
        <option value="{{ $m['short'] }}">{{ $m['label'] }}</option>
      @endforeach
    </select>

    {{-- When the follow-up was made. A row carries two dates and this
         narrows on the later one - the inspection that did the
         checking - because "which follow-ups were made in October" is
         the question somebody asks of this list, not "which ones
         answered an October visit".

         The page's own period filter above reloads and changes what
         the figures count; this narrows the rows already here, so a
         reader can pick a fortnight out of the quarter without
         losing the panel they are reading. --}}
    <span class="lf-dates" title="Narrow to follow-ups made between these dates">
      <span>Recent</span>
      <input type="date" class="lf-from" aria-label="Recent inspection on or after">
      <span>to</span>
      <input type="date" class="lf-to" aria-label="Recent inspection on or before">
    </span>

    <button type="button" class="lf-clear" hidden>Clear</button>

    @include('dashboard.partials.list-export', ['exportName' => $exportName])
  </div>
@endif

<div class="list-head">
  <b class="lf-count">{{ $rows->count() }}</b>
  <span>{{ $caption }}</span>
  <span class="list-note">{{ $note }}</span>
</div>

@if($rows->count())
  <div class="list-wrap">
    <table class="esri-tbl list-tbl fu-tbl">
      <thead>
        <tr>
          <th class="num list-no-h">#</th>
          <th class="fu-ent-h">Entity Information</th>
          <th class="fu-score-h">Previous Inspection</th>
          <th class="fu-score-h">Recent Inspection</th>
          <th class="fu-move-h">Compliance Change</th>
          <th class="list-chg-h">Change made</th>
          <th class="list-chg-h">Outstanding Recommendations</th>
          <th class="list-act"></th>
        </tr>
      </thead>
      <tbody>
        @foreach($rows as $r)
          @php
            $move  = $moves[$r->direction];
            $first = \Carbon\Carbon::parse($r->before_date);
            $last  = \Carbon\Carbon::parse($r->after_date);

            $urlRecord = route('inspection.show', $r->open_id);
            $urlBefore = route('inspection.show', $r->before_id);

            /* The premises, as the one cell that names it. Blank
               fields are still labelled - an empty UPI is a record
               worth finishing, and a missing line reads as a field
               that does not exist. */
            $entity = [
                ['kind' => 'field',   'tone' => null, 'text' => 'Owner name: ' . ($r->owner ?: '—')],
                ['kind' => 'caption', 'tone' => null, 'text' => 'Premise name: ' . ($r->name ?: '—')],
                ['kind' => 'field',   'tone' => null, 'text' => 'UPI: ' . ($r->upi ?: '—')],
                ['kind' => 'field',   'tone' => null, 'text' => 'District: ' . ($r->district ?: '—')],
                ['kind' => 'field',   'tone' => null, 'text' => 'Sector: ' . ($r->sector ?: '—')],
                ['kind' => 'field',   'tone' => null, 'text' => 'Inspection frequency number: ' . $r->frequency],
            ];

            $exportRows[$r->key] = [
                $stack($entity),
                $stack([
                    ['kind' => 'caption', 'tone' => null, 'text' => $r->before . '%'],
                    ['kind' => 'field',   'tone' => null, 'text' => $first->format('d M Y')],
                ]),
                $stack([
                    ['kind' => 'caption', 'tone' => null, 'text' => $r->after . '%'],
                    ['kind' => 'field',   'tone' => null, 'text' => $last->format('d M Y')],
                ]),
                $tint($moved($r), $ink[$r->direction]),
                $stack($r->changes['lines'] ?? []),
                $stack($r->changes['rest'] ?? []),
            ];
          @endphp

          <tr class="rowclick" data-href="{{ $urlRecord }}"
              data-id="{{ $r->key }}"
              data-district="{{ $r->district }}"
              data-sector="{{ $r->sector }}"
              data-cell="{{ $r->cell }}"
              data-status="{{ $move['short'] }}"
              data-date="{{ $last->toDateString() }}"
              data-text="{{ mb_strtolower(trim(implode(' ', array_filter([$r->name, $r->upi, $r->owner])))) }}">

            <td class="num list-no">{{ $loop->iteration }}</td>

            <td class="fu-ent">
              <span class="fu-f"><i>Owner name</i>{{ $r->owner ?: '—' }}</span>
              <span class="fu-f fu-f-name"><i>Premise name</i>{{ $r->name ?: '—' }}</span>
              <span class="fu-f"><i>UPI</i>{{ $r->upi ?: '—' }}</span>
              <span class="fu-f"><i>District</i>{{ $r->district ?: '—' }}</span>
              <span class="fu-f"><i>Sector</i>{{ $r->sector ?: '—' }}</span>
              <span class="fu-f"><i>Inspection frequency number</i>{{ $r->frequency }}
                @if($r->recorded === false)
                  <em class="fu-when" title="A second visit opened from the register rather than through the follow-up form">not filed as a follow-up</em>
                @endif
              </span>
            </td>

            {{-- Each percentage carries the inspection it came from, so
                 a reader can open the one that found the faults as
                 easily as the one that checked them. Dates, not
                 reference numbers: the question asked of this list is
                 always "how long did they have". --}}
            <td class="fu-score">
              <a href="{{ $urlBefore }}" title="The inspection this was measured against">{{ $r->before }}%</a>
              <i class="fu-when">{{ $first->format('d M Y') }}</i>
            </td>
            <td class="fu-score">
              <b>{{ $r->after }}%</b>
              <i class="fu-when">{{ $last->format('d M Y') }}</i>
            </td>

            <td class="fu-move {{ $tone[$r->direction] }}">
              <span class="pill {{ $tone[$r->direction] }}">{{ $moved($r) }}</span>
            </td>

            <td class="list-chg">
              @include('dashboard.partials.followup-lines', ['lines' => $r->changes['lines']])
            </td>

            {{-- What is left to do, which is a different question from
                 what moved - and the one an officer asks on the way
                 back out. --}}
            <td class="list-chg">
              @include('dashboard.partials.followup-lines', ['lines' => $r->changes['rest']])
            </td>

            <td class="list-act">
              <a class="row-view" href="{{ $urlRecord }}"
                 title="Open the latest inspection of this building">Open</a>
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
  <div class="empty" style="padding:34px 20px">
    <b>{{ $emptyTitle }}</b>
    <span>{{ $emptyLine }}</span>
  </div>
@endif
