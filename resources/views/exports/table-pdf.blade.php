{{--
  Any one of the dashboard's panels, as a printable table.

  The same arms, the same unit line and the same foot as the work plan,
  because they are the same kind of document: a working list the unit
  prints, marks up and tables at a meeting. What differs is only that
  this one knows nothing about its own columns - every panel exports
  through here, so the headers and the cells arrive as plain strings.

  A4 landscape, always. These are printed and filed, and A4 is the
  paper the unit has - so the table is made to fit the paper rather
  than the paper found to fit the table. Each column takes a share of
  the width worked out from what is actually in it (see
  TableExport::shares()), which is what lets ten columns sit on one
  sheet with the two that hold sentences still readable.

  No row count is printed - it repeated what the reader had just been
  looking at and cost a line off the top of every page. The period does
  stand under the title: a printed list that does not say what dates it
  covers is a list nobody can file.

  TCPDF's HTML is a small subset - no flexbox, no grid, no
  border-collapse. Layout is tables with width attributes and the few
  properties it honours.

  Expects: $title, $note, $cols, $rows, $shares, $tones, $printedAt, $officer.

  A cell is a list of lines, each with an optional tone - the same
  green and red the screen gives a movement and a corrected criterion.
  A cell is shaded only where the whole of it is one toned line;
  where several lines each carry their own, the shading would have to
  pick one of them and would be saying something the cell does not.
--}}
@php
  $letterhead = \App\Services\Branding::letterhead();
  $mark       = \App\Services\Branding::embedded();

  /* The running number takes a narrow fixed column and the rest share
     what is left, in the proportions worked out from their content.
     TCPDF needs the figure on the cell; it will not work one out, and
     without it a wide table runs off the page. */
  $numbered = 5;
  $width    = fn (array $shares, $i) => round(($shares[$i] ?? 0) * (100 - $numbered) / 100, 3);
@endphp

<style>
  .crest{ text-align: center; }
  .org  { text-align: center; font-size: 7.5pt; font-weight: bold; color: #606874; }
  .city { text-align: center; font-size: 13pt; font-weight: bold; color: #34A8DB; }
  h1    { font-size: 12pt; font-weight: bold; color: #34A8DB; text-align: center; }
  /* A table's own heading, where a file carries several of them. */
  .sect { font-size: 10pt; font-weight: bold; color: #1F3D2B; }
  .unit { font-size: 8.5pt; color: #606874; text-align: center; }
  .ref  { text-align: center; font-size: 8pt; color: #606874; }
  th    { background-color: #f2f4f7; font-weight: bold; color: #606874; }
  .sn   { text-align: center; color: #606874; }
  .fld  { color: #606874; }
  .foot { font-size: 6.5pt; color: #606874; text-align: center; }
</style>

<div class="crest">
  @if($letterhead)
    <img src="{{ $letterhead }}" width="520">
  @elseif($mark)
    <img src="{{ $mark }}" width="56">
  @endif
</div>
<div class="org">REPUBLIC OF RWANDA</div>
<div class="city">CITY OF KIGALI</div>
<div class="unit">Inspection Unit</div>

<h1>{{ $title }}</h1>

@if($note !== '')
  <div class="ref">{{ $note }}</div>
@endif

{{-- One table, or several each under its own heading: the Summary is
     five of them and no two share a set of columns, so they cannot be
     stacked into one. A single-table export arrives here as one
     section with no heading, which is why there is one loop and not
     two paths. See TableExport::buildSections(). --}}
@foreach($sections as $section)
  @php
    $cols   = $section['cols'];
    $rows   = $section['rows'];
    $shares = $section['shares'];
  @endphp

  @if($section['heading'])
    <h2 class="sect">{{ $section['heading'] }}</h2>
  @endif

  @if(! count($rows))
    <div class="ref">This list is empty.</div>
  @else
  <table border="1" cellpadding="2">
    <tr>
      <th width="{{ $numbered }}%">S/N</th>
      @foreach($cols as $i => $col)
        <th width="{{ $width($shares, $i) }}%">{{ $col }}</th>
      @endforeach
    </tr>

    @foreach($rows as $n => $row)
      <tr>
        <td width="{{ $numbered }}%" class="sn">{{ $n + 1 }}</td>
        {{-- Padded to the header's width rather than trusted to match
             it: a short row would otherwise shift every cell after it
             one column to the left. --}}
        @foreach(array_pad(array_slice($row, 0, count($cols)), count($cols), ['lines' => []]) as $i => $cell)
          @php
            $lines = $cell['lines'] ?: [['text' => '', 'tone' => null]];
            $fill  = count($lines) === 1 && isset($tones[$lines[0]['tone'] ?? ''])
                         ? $tones[$lines[0]['tone']]['fill']
                         : null;
          @endphp

          <td width="{{ $width($shares, $i) }}%"@if($fill) bgcolor="#{{ $fill }}"@endif>
            @foreach($lines as $line)
              @php $tone = $tones[$line['tone'] ?? ''] ?? null; @endphp

              @if($tone)
                {{-- TCPDF's own tag for coloured text; it honours this
                     where it ignores most of a CSS colour rule.

                     A heading is emphasised and the criteria under it
                     are not, exactly as on screen - bolding every line
                     of a cell holding seven of them makes a block
                     nobody reads. --}}
                <font color="#{{ $tone['ink'] }}">
                  @if(($line['kind'] ?? 'item') !== 'item' || count($lines) === 1)
                    <b>{{ $line['text'] }}</b>
                  @else
                    {{ $line['text'] }}
                  @endif
                </font>
              @elseif(($line['kind'] ?? 'item') === 'field')
                {{-- A label line - "UPI: 1/02/03/04/777" - a shade down
                     and in grey, so the cell that names the premises
                     reads as a record card rather than as six
                     sentences. --}}
                <span class="fld">{{ $line['text'] }}</span>
              @elseif(($line['kind'] ?? 'item') === 'caption')
                <b>{{ $line['text'] }}</b>
              @else
                {{ $line['text'] }}
              @endif

              @if(! $loop->last)<br>@endif
            @endforeach
          </td>
        @endforeach
      </tr>
    @endforeach
  </table>
  @endif
@endforeach

<br>

<div class="foot">
  City of Kigali Inspection Data Management System &middot;
  {{-- Built as one string rather than with a conditional after the
       word "time". Blade only recognises a directive where a word
       does not run straight into it; glued to the end of a word it is
       left as plain text, and the directive that would have closed it
       then arrives with nothing to close. BladeTemplatesCompileTest
       guards the whole of resources/views against it. --}}
  printed {{ $printedAt->format('j F Y, H:i') }} Kigali time{{ $officer ? ' by ' . $officer : '' }}
</div>
