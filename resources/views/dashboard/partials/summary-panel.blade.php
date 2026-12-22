{{-- ═══════ The Summary ═══════

     The unit's own summary sheet, on screen: a card per activity, then
     one table per inspection type, each read through its own named
     findings and broken down by place.

     Fetched rather than drawn with the page, and re-fetched whenever
     its own filters change. That is what lets the panel carry filters
     at all - narrowing five tables of eleven columns each cannot be
     done in the browser from the figures already rendered, because a
     count is not a set and there is nothing on the page to re-count.
     The filter row sends the same parameters the page's own filter
     sends, so DashboardController::executiveScope() reads them without
     knowing this panel exists.

     Every figure is a link. A count nobody can open is a count nobody
     can act on, and these are counts the unit works from: "thirty-one
     without permit" has to become thirty-one addresses to visit.

     Takes: $cards, $tables, $level, $filters, $liveTypes, $districts,
            $places, $cityWide, $scopeName, $periodLabel, $mayTransmit,
            $schedules. --}}

@php
  /* What the figures were read under, carried into the panel's own
     controls and into the file it exports. A printed summary that does
     not say which district and which dates it covers is a summary
     nobody can file. */
  $scopeLine = $scopeName
             . ($filters['sector'] ? ' · ' . $filters['sector'] : '')
             . ($filters['cell'] ? ' · ' . $filters['cell'] : '')
             . ($periodLabel ? ' · ' . $periodLabel : '');

  $chosen = array_filter($filters, fn ($v) => $v !== null && $v !== '');
@endphp

<div class="sum-panel" data-scope="{{ $scopeLine }}">

  {{-- ---- The filter row ----
       Activity, then where, then when, on one line, in the order the
       page's own filter puts them. Each control re-fetches the panel;
       there is no Apply button, because a reader who has chosen a
       district has already said what they want. --}}
  <form class="sum-filters" data-src="{{ route('dashboard.list', ['pane' => 'summary-panel']) }}">
    <select name="type" class="sf-c" aria-label="Activity">
      <option value="">All activities</option>
      @foreach($liveTypes as $code => $name)
        <option value="{{ $code }}" @selected(($filters['type'] ?? null) === $code)>{{ $name }}</option>
      @endforeach
    </select>

    {{-- An officer bound to one district does not choose one: the
         scope decides it, and a selector offering the others would be
         offering what it cannot give. --}}
    @if($cityWide)
      <select name="district" class="sf-c" aria-label="District">
        <option value="">All districts</option>
        @foreach($districts as $d)
          <option value="{{ $d }}" @selected(($filters['district'] ?? null) === $d)>{{ $d }}</option>
        @endforeach
      </select>
    @endif

    <select name="sector" class="sf-c" aria-label="Sector">
      <option value="">All sectors</option>
      @foreach($places[0] as $s)
        <option value="{{ $s }}" @selected(($filters['sector'] ?? null) === $s)>{{ $s }}</option>
      @endforeach
    </select>

    <select name="cell" class="sf-c" aria-label="Cell">
      <option value="">All cells</option>
      @foreach($places[1] as $c)
        <option value="{{ $c }}" @selected(($filters['cell'] ?? null) === $c)>{{ $c }}</option>
      @endforeach
    </select>

    <label class="sf-date">From
      <input type="date" name="from" class="sf-c" value="{{ $filters['from'] }}">
    </label>
    <label class="sf-date">To
      <input type="date" name="to" class="sf-c" value="{{ $filters['to'] }}">
    </label>

    {{-- Carried so that executiveScope() reads the two dates above as
         a range of their own rather than looking for a named period. --}}
    <input type="hidden" name="period" value="custom">

    @if($chosen)
      <button type="button" class="sf-clear">Clear</button>
    @endif

    <span class="sf-scope">{{ $scopeLine }}</span>

    {{-- Every table at once, as one file: the sheet a reader was
         looking at, not five downloads to collate by hand. See
         TableExport::buildSections(). --}}
    @include('dashboard.partials.list-export', ['exportName' => 'Inspection Summary'])

    {{-- ---- Transmit ----
         The same sheet sent rather than downloaded: to the City
         Manager, with the Vice Mayor and the Director of Inspection
         copied in, as a PDF. Who exactly is config/reports.php's
         business and not this page's.

         Drawn for the two offices that may send it - Chief Inspector
         and Senior Inspector, by report.summary.transmit - and for
         nobody else. The other four offices that read this panel get
         the Export and no Transmit, rather than a button that answers
         403. See DashboardController::TRANSMIT_SUMMARY.

         Beside the Export and not instead of it, because the two are
         different acts. Export hands the reader their own copy of what
         is on screen; Transmit puts a document under the City's name in
         an office that did not ask for it this morning, and whose staff
         will quote the figures in it. So this one recounts every figure
         from the register under the scope shown rather than posting the
         screen's own rows up - see DashboardController::transmitSummary().

         It covers the scope the filter row above states, which is why
         the button sits inside that row: a reader who has narrowed to
         Gasabo and to last week transmits Gasabo and last week.

         The button opens the composer below rather than sending; see
         dashboard/partials/summary-transmit, and wireTransmit() in this
         page's own script. --}}
    @if($mayTransmit ?? false)
      <button type="button" class="sum-transmit"
              aria-haspopup="dialog" aria-expanded="false"
              title="Email this summary as a PDF to the City's named offices"
              aria-label="Transmit this summary">
        <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
          <path d="M1 7.4 15 1.2l-4.1 13.6-2.6-5z"/>
        </svg>
        Transmit
      </button>

      {{-- ---- Whether anything sends itself ----
           The state of the two automatic sends, in the filter row, where
           it is read without opening anything. It used to be inside the
           composer, which meant that the answer to "is this report
           going out on its own?" - the question an officer actually
           asks - was behind a button whose other meaning is "send a
           report to the City Manager". Nobody should have to open that
           to find out that the answer is no.

           A button rather than a label: it opens the composer on the
           automatic section, so reading the state and changing it are
           one gesture apart. Re-worded by the script the moment a
           schedule is saved, from the same words the model states - see
           ReportSchedule::whenInShort(). --}}
      @php
        $autoOn = collect($schedules)->filter->enabled;
      @endphp

      <button type="button"
              class="sum-auto {{ $autoOn->isNotEmpty() ? 'on' : '' }}"
              aria-label="Automatic sending"
              title="{{ $autoOn->isNotEmpty()
                          ? 'This summary is sent automatically ' . $autoOn->map->whenInWords()->join(', and ') . '. Open to change it.'
                          : 'This summary is not sent automatically. Open to switch it on.' }}">
        {{ $autoOn->isNotEmpty()
             ? 'Auto · ' . $autoOn->map->whenInShort()->join(' · ')
             : 'Auto off' }}
      </button>
    @endif
  </form>

  {{-- The composer the button above opens. Outside the filter form on
       purpose - that form's own script reads every element in it to
       build the scope, so an email box inside it would travel as a
       filter. See the partial's own note. --}}
  @if($mayTransmit ?? false)
    @include('dashboard.partials.summary-transmit', ['schedules' => $schedules])
  @endif

  {{-- ---- Every activity ----
       The first thing read, and the way back out to the others: a
       plain count of visits per activity, so a reader sees the shape
       of the quarter before reading any one type's findings. An
       activity with nothing in scope still gets a card reading zero -
       leaving it out makes a reader wonder whether it was asked. --}}
  <h4 class="sum-h">Every activity</h4>

  <div class="sum-cards">
    @foreach($cards as $card)
      <button type="button"
              class="sum-card {{ ($filters['type'] ?? null) === $card['code'] ? 'on' : '' }} {{ $card['count'] ? '' : 'nil' }}"
              data-type="{{ $card['code'] }}"
              title="{{ $card['count']
                          ? 'Narrow the Summary to ' . $card['name']
                          : 'No ' . $card['name'] . ' inspection in this scope' }}">
        <b>{{ number_format($card['count']) }}</b>
        <span>{{ $card['name'] }}</span>
      </button>
    @endforeach
  </div>

  {{-- ---- The tables ---- --}}
  @forelse($tables as $table)
    <div class="sum-block" data-table="{{ $table['key'] }}">
      <h4 class="sum-h">
        {{ $table['label'] }}
        <i>{{ number_format($table['total']) }} {{ Str::plural('inspection', $table['total']) }}</i>
      </h4>

      @if($table['total'])
        <div class="sum-wrap">
          <table class="sum-tbl">
            <thead>
              <tr>
                <th class="sum-place">{{ $table['levelLabel'] }}</th>
                @foreach($table['columns'] as $col)
                  <th class="sum-{{ $col['tone'] }}" title="{{ $col['note'] ?? '' }}">
                    {{ $col['label'] }}
                  </th>
                @endforeach
              </tr>
            </thead>
            <tbody>
              @foreach($table['rows'] as $row)
                {{-- "All" above the places it is made of, and set
                     apart: it is the line a reader reads first and the
                     one they quote, and a total that looks like one
                     more district gets read as one more district. --}}
                <tr class="{{ $row['isAll'] ? 'sum-all' : '' }}">
                  <th class="sum-place" scope="row">{{ $row['label'] }}</th>

                  @foreach($row['figures'] as $fig)
                    <td class="sum-cell sum-{{ $fig['tone'] }}">
                      {{-- Nothing found is not a list worth opening, so
                           a zero is printed rather than offered as a
                           link onto an empty panel. --}}
                      @if($fig['count'])
                        <button type="button" class="chart-expand sum-num"
                                data-chart="list-summary-col"
                                data-src="{{ route('dashboard.list', array_filter([
                                    'pane'  => 'summary',
                                    'for'   => $table['key'],
                                    'col'   => $fig['name'],
                                    'place' => $row['place'],
                                ] + $chosen + ['period' => 'custom'], fn ($v) => $v !== null && $v !== '')) }}"
                                data-title="{{ $table['label'] }} — {{ $table['columns'][$loop->index]['label'] }}{{ $row['isAll'] ? '' : ' — ' . $row['label'] }}"
                                title="List these inspections">{{ number_format($fig['count']) }}</button>
                      @else
                        <span class="sum-nil">0</span>
                      @endif
                    </td>
                  @endforeach
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @else
        <div class="sum-empty">
          <b>Nothing in this scope</b>
          <span>No {{ strtolower($table['label']) }} inspection was completed under these filters.</span>
        </div>
      @endif
    </div>
  @empty
    <div class="sum-empty">
      <b>No summary for this activity</b>
      <span>The activity chosen has no summary table declared for it yet.
            Clear the activity filter to read the ones that do.</span>
    </div>
  @endforelse
</div>
