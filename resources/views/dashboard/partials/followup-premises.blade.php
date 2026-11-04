{{-- One premises per row: where it stood before the follow-up, where
     it stands now, and which criteria account for the difference.

     Drawn twice from here - the buildings that came up, and the ones
     that did not - because the two lists differ only in which rows
     they hold. A reader comparing them should be reading the same
     columns in the same order, and two copies of this markup would
     drift apart the first time one of them gained a column.

     The filter row and the row attributes under it are the ones
     list-rows.blade.php uses, and the same script wires both: place,
     a free search, and a movement filter standing where that list
     keeps its compliance status. See the panel script in
     dashboard/executive.blade.php.

     Expects: $rows, $caption, $note, $emptyTitle, $emptyLine,
              $exportName. --}}
@php
  $moves = \App\Services\InspectionStats::MOVEMENTS;

  /* The pill tone for each direction. "No change" is its own flat
     grey rather than borrowed from a compliance band - it is not a
     verdict on the building, only a statement that nothing moved. */
  $tone = ['improved' => 'good', 'declined' => 'poor', 'unchanged' => 'flat'];

  /* The columns on screen, in the order they are on screen. A file
     that quietly held different columns from the table it came from
     would be a second document, and this is meant to be the same one
     taken away - the dates each percentage was recorded on travel in
     the cell beneath it, exactly as they do here. */
  $exportCols = [
      'Building', 'UPI', 'District', 'Sector',
      'Follow-ups', 'Before follow-up', 'Last inspection', 'Movement',
      'Change made', 'Rest to comply',
  ];
  $exportRows = [];

  /* An exported cell: one toned line, two plain ones, or the stack of
     lines the "what changed" column holds. The tone names are
     TableExport's, which colours the PDF and the Word document - the
     same four colours this page's own pills use, said once there. */
  $tint  = fn ($text, $tone = null) => ['t' => (string) $text, 'c' => $tone];
  $pair  = fn ($a, $b) => ['p' => [['t' => (string) $a], ['t' => (string) $b]]];
  $stack = fn (array $lines) => ['p' => array_map(
      fn ($l) => ['t' => $l['text'], 'c' => $l['tone'], 'k' => $l['kind']],
      $lines
  )];

  /* The movement's colour in a file. Not the same word as the pill's
     class above - the platform calls a bad band "poor" and the export
     palette calls it "bad" - so the two are mapped rather than
     assumed to match. */
  $ink = ['improved' => 'good', 'declined' => 'bad', 'unchanged' => 'flat'];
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
         way to ask. The values are the pills' own short forms, stated
         once in InspectionStats::MOVEMENTS. --}}
    <select class="lf-status" aria-label="Movement after the follow-up">
      <option value="">Any movement</option>
      @foreach($moves as $m)
        <option value="{{ $m['short'] }}">{{ $m['label'] }}</option>
      @endforeach
    </select>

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
    <table class="esri-tbl list-tbl">
      <thead>
        <tr>
          <th class="num list-no-h">#</th>
          <th>Building</th>
          <th>UPI</th>
          <th>District</th>
          <th>Sector</th>
          <th class="num">Follow-ups</th>
          <th class="num">Before follow-up</th>
          <th class="num">Last inspection</th>
          <th>Movement</th>
          <th class="list-chg-h">Change made</th>
          <th class="list-chg-h">Rest to comply</th>
          <th class="list-act"></th>
        </tr>
      </thead>
      <tbody>
        @foreach($rows as $r)
          @php
            $move  = $moves[$r->direction];
            $first = \Carbon\Carbon::parse($r->baseline_date);
            $last  = \Carbon\Carbon::parse($r->latest_date);

            $urlRecord = route('inspection.show', $r->latest_id);

            $points = ($r->delta > 0 ? '+' : '') . $r->delta;

            $exportRows[$r->entity_id] = [
                $r->name, $r->upi, $r->district, $r->sector, $r->follow_ups,
                $pair($r->before . '%', $first->format('d M Y')),
                $pair($r->after . '%', $last->format('d M Y')),
                $tint($move['short'] . ($r->direction === 'unchanged' ? '' : ' ' . $points . ' pts'),
                      $ink[$r->direction]),
                $stack($r->changes['lines'] ?? []),
                $stack($r->changes['rest'] ?? []),
            ];
          @endphp

          <tr class="rowclick" data-href="{{ $urlRecord }}"
              data-id="{{ $r->entity_id }}"
              data-district="{{ $r->district }}"
              data-sector="{{ $r->sector }}"
              data-cell="{{ $r->cell }}"
              data-status="{{ $move['short'] }}"
              data-date="{{ $last->toDateString() }}"
              data-text="{{ mb_strtolower(trim(implode(' ', array_filter([$r->name, $r->upi, $r->owner])))) }}">

            <td class="num list-no">{{ $loop->iteration }}</td>
            <td class="list-name"><b>{{ $r->name ?: '—' }}</b></td>
            <td>{{ $r->upi ?: '—' }}</td>
            <td>{{ $r->district ?: '—' }}</td>
            <td>{{ $r->sector ?: '—' }}</td>
            <td class="num">{{ $r->follow_ups }}</td>

            {{-- Each percentage carries the visit it came from, so a
                 reader can open the visit that found the faults as
                 easily as the one that checked them. Dates, not
                 reference numbers: the question asked of this list is
                 always "how long did they have". --}}
            <td class="num">
              <a href="{{ route('inspection.show', $r->baseline_id) }}"
                 title="The visit this was measured against">{{ $r->before }}%</a>
              <i class="fu-when">{{ $first->format('j M y') }}</i>
            </td>
            <td class="num">
              {{ $r->after }}%
              <i class="fu-when">{{ $last->format('j M y') }}</i>
            </td>

            <td>
              <span class="pill {{ $tone[$r->direction] }}">
                {{ $move['short'] }}
                @if($r->direction !== 'unchanged')
                  {{ ($r->delta > 0 ? '+' : '') . $r->delta }} pts
                @endif
              </span>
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
                 title="Open the latest visit to this building">Open</a>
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
