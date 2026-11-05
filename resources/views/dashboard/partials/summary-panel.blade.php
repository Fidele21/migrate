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
            $places, $cityWide, $scopeName, $periodLabel. --}}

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
  </form>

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
