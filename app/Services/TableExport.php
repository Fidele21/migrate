<?php

namespace App\Services;

use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Style\Language;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use PhpOffice\PhpWord\Style\Table as TableStyle;

/**
 * One table, as a spreadsheet, a PDF or a Word document.
 *
 * The dashboard's panels are read on screen and then taken away: to a
 * meeting, into a letter, round a unit. Until now the only way out was
 * a CSV built in the browser, which Excel opens and nothing else does -
 * a Director who wanted the list in a report had to paste it in by
 * hand and lose the columns.
 *
 * The rows come from the panel as it stands, filters and all, rather
 * than from a fresh query: what leaves is what was being read. That is
 * also why this takes plain headers and plain cells and knows nothing
 * about inspections - every panel exports through it, and a service
 * that understood one of them would have to be taught the next.
 *
 * A cell is a list of lines, each with an optional tone, so a file can
 * carry the same green and red the screen does - "put right" and "now
 * failing" are the whole point of the follow-up lists, and a column
 * that loses the distinction on the way out loses the finding. CSV has
 * no idea of colour and never will; the PDF and the Word document
 * carry it.
 *
 * Nothing here is signed or sealed. These are working lists, not
 * findings that have to prove themselves years later; a sealed report
 * is ReportSealer's business and goes nowhere near this.
 */
class TableExport
{
    /** Formats offered, and what each one actually produces. */
    public const FORMATS = [
        'excel' => ['label' => 'Excel', 'extension' => 'csv',
                    'mime'  => 'text/csv; charset=utf-8'],
        'pdf'   => ['label' => 'PDF',   'extension' => 'pdf',
                    'mime'  => 'application/pdf'],
        'word'  => ['label' => 'Word',  'extension' => 'docx',
                    'mime'  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    ];

    /**
     * The tones a cell may carry, and the colours they print in.
     *
     * The same values the dashboard's own pills use - .pill.good,
     * .pill.poor, .pill.flat and .chg-warn in the executive page's
     * style block. Stated here as well because a file and a screen
     * that disagreed about which green means "put right" would be two
     * documents, and they are meant to be one.
     */
    public const TONES = [
        'good' => ['fill' => 'E8F5E9', 'ink' => '2E7D32'],
        'bad'  => ['fill' => 'FDECEA', 'ink' => 'C62828'],
        'flat' => ['fill' => 'ECEFF1', 'ink' => '546E7A'],
        'warn' => ['fill' => 'FFF3E0', 'ink' => 'E65100'],
    ];

    /**
     * A4 landscape, and only ever that.
     *
     * These files are printed, filed and tabled at meetings, and A4 is
     * the paper the unit has. A3 fitted more columns and could not be
     * put in front of anybody - so the table is made to fit the paper
     * instead of the paper to fit the table: the type steps down as
     * columns are added, and the width each column gets is worked out
     * from what is actually in it.
     */
    private const PAGE = ['w' => 16838, 'h' => 11906];

    /** Margin on every side, in twips - about 8mm. */
    private const MARGIN = 480;

    /**
     * Type size by column count, in points.
     *
     * Read as "up to this many columns, at this size". Past the last
     * of them the smallest is used and the content-driven widths do
     * the rest.
     */
    private const SIZES = [6 => 9, 8 => 8, 10 => 7, 13 => 6, 16 => 5.5];

    /**
     * The timezone every printed time is stated in.
     *
     * The application stores and reckons in UTC; Kigali is two hours
     * ahead of it, and a report printed at four in the afternoon that
     * says two is a report somebody will argue with. Converted where
     * it is shown rather than by moving the whole application onto
     * another clock, which would change how every timestamp already in
     * the database is read.
     */
    public const ZONE = 'Africa/Kigali';

    /**
     * @param  list<string>  $cols
     * @param  list<list<array{lines: list<array{text: string, tone: ?string, kind: string}>}>>  $rows
     */
    public function build(string $format, string $title, string $note, array $cols, array $rows): string
    {
        return $this->buildSections($format, $title, $note, [
            ['heading' => null, 'cols' => $cols, 'rows' => $rows],
        ]);
    }

    /**
     * Several tables in one file, each under its own heading.
     *
     * The Summary is five tables, not one: ongoing construction, then
     * occupied buildings, then petrol stations, each with its own
     * columns. A reader taking it to a meeting wants the sheet they
     * were looking at, not five downloads to collate by hand — and the
     * tables cannot simply be stacked, because no two of them have the
     * same columns.
     *
     * So each section carries its own headers, and the writers set each
     * one as its own table. A single-table export is one section with no
     * heading, which is what build() above hands in — there is one path
     * through here, not two.
     *
     * @param  list<array{heading: ?string, cols: list<string>, rows: list<list<array{lines: list<array{text: string, tone: ?string, kind: string}>}>>}>  $sections
     */
    public function buildSections(string $format, string $title, string $note, array $sections): string
    {
        $sections = array_values(array_filter($sections, fn ($s) => ! empty($s['cols'])));

        if (! $sections) {
            $sections = [['heading' => null, 'cols' => ['—'], 'rows' => []]];
        }

        return match ($format) {
            'pdf'  => $this->pdf($title, $note, $sections),
            'word' => $this->word($title, $note, $sections),
            default => $this->csv($title, $note, $sections),
        };
    }

    /**
     * The widest a section gets, which is what decides the type size
     * for the whole file.
     *
     * One size throughout rather than one per table: five tables set at
     * five different sizes read as five documents stapled together.
     */
    private function widest(array $sections): int
    {
        return max(array_map(fn ($s) => count($s['cols']), $sections));
    }

    /**
     * The City's arms and the document's own title, at the top of the
     * page.
     *
     * The same four lines the PDF carries, in the same order, because
     * the two are the same document in two formats: a Director who
     * prints the PDF for a meeting and mails the Word file to a
     * colleague should be sending one thing, not two. A Word file
     * arriving with no arms on it reads as a working note rather than
     * as the City's own paper.
     *
     * Where the artwork is missing the text stands on its own; see
     * Branding, which answers null rather than handing back a path
     * nothing is at.
     */
    private function letterhead($section, string $title, string $note): void
    {
        $centre = ['alignment' => Jc::CENTER];

        if ($banner = Branding::letterheadPath()) {
            $section->addImage($banner, ['width' => 420, 'alignment' => Jc::CENTER]);
        } elseif ($mark = Branding::logoPath()) {
            $section->addImage($mark, ['width' => 52, 'alignment' => Jc::CENTER]);
        }

        $section->addText('REPUBLIC OF RWANDA',
            ['bold' => true, 'size' => 9, 'color' => '606874'], $centre);
        $section->addText('CITY OF KIGALI',
            ['bold' => true, 'size' => 15, 'color' => '34A8DB'], $centre);
        $section->addText('Inspection Unit',
            ['size' => 10, 'color' => '606874'], $centre + ['spaceAfter' => 160]);

        $section->addText($title,
            ['bold' => true, 'size' => 14, 'color' => '34A8DB'],
            $centre + ['spaceAfter' => $note === '' ? 160 : 40]);

        if ($note !== '') {
            $section->addText($note, ['size' => 9, 'color' => '606874'],
                $centre + ['spaceAfter' => 160]);
        }
    }

    /** Now, in Kigali - the only clock these documents are read on. */
    private function printedAt(): \Illuminate\Support\Carbon
    {
        return now()->setTimezone(self::ZONE);
    }

    /**
     * How wide each column should be, as a share of the printable
     * width.
     *
     * Equal shares put "UPI" and "Still to comply - 4 criteria, each a
     * full sentence" in columns of the same width, which wastes half
     * the page and makes the half that matters unreadable. So each
     * column asks for room in proportion to its longest line, within
     * bounds: nothing narrower than a date, nothing so wide that one
     * column takes the page.
     *
     * @param  list<string>  $cols
     * @return list<float>  shares summing to 100
     */
    private function shares(array $cols, array $rows): array
    {
        $want = [];

        foreach ($cols as $i => $col) {
            $longest = mb_strlen((string) $col);

            foreach ($rows as $row) {
                foreach (($row[$i]['lines'] ?? []) as $line) {
                    $longest = max($longest, mb_strlen((string) $line['text']));
                }
            }

            /* Clamped at both ends. The floor keeps a date or a
               percentage from being squeezed into a column it wraps
               in; the ceiling keeps one long sentence from claiming
               the page, since a sentence wraps and a column of four
               wrapped lines is still readable. */
            $want[] = min(46, max(8, $longest));
        }

        $total = array_sum($want) ?: 1;

        return array_map(fn ($w) => round(100 * $w / $total, 3), $want);
    }

    /**
     * Comma-separated, with the byte-order mark Excel needs.
     *
     * Without it Excel reads UTF-8 as the local codepage and every
     * Rwandan name with an accent in it arrives mangled.
     *
     * No colour: the format has no notion of it. A cell of several
     * lines keeps its line breaks, which every spreadsheet shows as a
     * wrapped cell, so nothing is run together into one unreadable
     * string.
     */
    private function csv(string $title, string $note, array $sections): string
    {
        $out = fopen('php://temp', 'r+');

        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, [$title, $note]);

        foreach ($sections as $section) {
            /* A blank line before each table, and its heading on a
               line of its own. Excel reads the result as one sheet of
               several blocks, which is how a reader works through it -
               rather than as one table whose columns change halfway
               down. */
            fputcsv($out, []);

            if ($section['heading']) {
                fputcsv($out, [$section['heading']]);
            }

            fputcsv($out, $section['cols']);

            foreach ($section['rows'] as $row) {
                fputcsv($out, array_map(
                    fn ($cell) => implode("\n", array_column($cell['lines'], 'text')),
                    $row
                ));
            }
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * A4 landscape, fitted to the paper rather than the other way
     * about.
     *
     * The scope line and the row count are deliberately not printed.
     * They told a reader what the screen had already told them and
     * cost two lines off the top of every page; the scope is kept in
     * the file's own properties, where it is there for anybody who
     * asks the file what it covers.
     */
    private function pdf(string $title, string $note, array $sections): string
    {
        $pdf = new \TCPDF('L', 'mm', 'A4', true, 'UTF-8');

        $pdf->SetCreator('City of Kigali IDMS (Inspection Data Management System)');
        $pdf->SetAuthor(auth()->user()->name ?? 'City of Kigali');
        $pdf->SetTitle($title);
        $pdf->SetSubject($note);

        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterData();
        $pdf->SetMargins(8, 8, 8);
        $pdf->SetAutoPageBreak(true, 10);
        $pdf->setCellHeightRatio(1.15);
        $pdf->SetFont('dejavusans', '', $this->size($this->widest($sections)));

        /* Each section keeps its own column widths - the shares are
           worked out from what is in that table, and a building table
           laid out to a construction table's proportions would waste
           half the page on a column holding three characters. */
        $sections = array_map(fn ($s) => $s + [
            'shares' => $this->shares($s['cols'], $s['rows']),
        ], $sections);

        $pdf->AddPage();
        $pdf->writeHTML(view('exports.table-pdf', [
            'title'     => $title,
            'note'      => $note,
            'sections'  => $sections,
            'tones'     => self::TONES,
            'printedAt' => $this->printedAt(),
            'officer'   => auth()->user()?->name,
        ])->render(), true, false, true, false, '');

        return $pdf->Output('table.pdf', 'S');
    }

    /** Type size for a table this wide. */
    private function size(int $columns): float
    {
        foreach (self::SIZES as $upTo => $size) {
            if ($columns <= $upTo) {
                return $size;
            }
        }

        return (float) end(self::SIZES);
    }

    /**
     * A landscape .docx, through the library the letters already use.
     *
     * Three things have to be said explicitly or Word refuses the file
     * outright, with nothing more helpful than "Word experienced an
     * error trying to open the file":
     *
     *  - Output escaping, which PhpWord leaves OFF. Text goes into the
     *    XML exactly as given, so one ampersand corrupts the document -
     *    and "Are trained Security managers & staff available?" is a
     *    checklist item the City actually uses. Turned on around this
     *    build and put back afterwards, since the setting is global
     *    and nothing else here owns it.
     *
     *  - The page size. PhpWord derives A4 from millimetres and leaves
     *    the result a float, so an oriented section is written as
     *    w:w="16837.79527559055". That attribute is a whole number of
     *    twips in the schema, and a fraction is not a value Word will
     *    read past. Set here as integers.
     *
     *  - The column widths. Without them PhpWord writes <w:gridCol/>
     *    with no width at all, which leaves the table with no grid to
     *    lay itself out against.
     */
    private function word(string $title, string $note, array $sections): string
    {
        $size = $this->size($this->widest($sections));

        $escaping = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(true);

        $usable = self::PAGE['w'] - 2 * self::MARGIN;

        $word = new PhpWord();
        $word->getSettings()->setThemeFontLang(new Language(Language::EN_GB));
        $word->setDefaultFontName('Calibri');
        $word->setDefaultFontSize($size);

        $section = $word->addSection([
            'orientation'  => 'landscape',
            'pageSizeW'    => self::PAGE['w'],
            'pageSizeH'    => self::PAGE['h'],
            'marginTop'    => self::MARGIN, 'marginBottom' => self::MARGIN,
            'marginLeft'   => self::MARGIN, 'marginRight'  => self::MARGIN,
        ]);

        $this->letterhead($section, $title, $note);

        foreach ($sections as $n => $block) {
            $cols = $block['cols'];
            $rows = $block['rows'];

            /* Each column as wide as what is in it, out of the
               printable width - the same shares the PDF uses, so the
               two documents lay the table out the same way. Integers,
               for the same reason the page size is: a width is a whole
               number of twips. Worked out per table, because five
               tables laid out to one set of proportions would waste
               half the page on whichever has the shortest cells. */
            $widths = array_map(
                fn ($share) => max(400, (int) round($usable * $share / 100)),
                $this->shares($cols, $rows)
            );

            if ($block['heading']) {
                /* Space above every heading but the first, which
                   already has the letterhead above it. */
                if ($n > 0) {
                    $section->addTextBreak();
                }

                $section->addText((string) $block['heading'],
                    ['bold' => true, 'size' => $size + 2, 'color' => '1F3D2B'],
                    ['spaceAfter' => 80]);
            }

            $table = $section->addTable([
                'borderSize' => 6, 'borderColor' => 'CCCCCC', 'cellMargin' => 40,
                'width'      => 5000, 'unit' => TblWidth::PERCENT,
                'layout'     => TableStyle::LAYOUT_FIXED,
            ]);

            /* The header row again at the top of every page: a table
               running to four pages whose columns are named only on the
               first is a table nobody can read past page one. */
            $table->addRow(null, ['tblHeader' => true]);

            foreach ($cols as $i => $col) {
                $table->addCell($widths[$i], ['bgColor' => 'EFEFEF'])
                    ->addText((string) $col, ['bold' => true, 'size' => $size]);
            }

            foreach ($rows as $row) {
                $table->addRow();

                /* Padded to the header's width rather than trusted to
                   match it: a short row would otherwise shift every cell
                   after it one column to the left. */
                $cells = array_pad(array_slice($row, 0, count($cols)), count($cols), ['lines' => []]);

                foreach ($cells as $i => $cell) {
                    $lines = $cell['lines'] ?: [['text' => '', 'tone' => null]];

                    /* A cell shaded only where the whole of it is one
                       toned line - a movement, a status. Where several
                       lines each carry their own tone, the shading would
                       have to pick one of them and would be saying
                       something the cell does not. */
                    $fill = count($lines) === 1 && isset(self::TONES[$lines[0]['tone'] ?? ''])
                        ? self::TONES[$lines[0]['tone']]['fill']
                        : null;

                    $target = $table->addCell($widths[$i], $fill ? ['bgColor' => $fill] : null);

                    foreach ($lines as $line) {
                        $tone = self::TONES[$line['tone'] ?? ''] ?? null;

                        /* A heading is emphasised and the criteria under it
                           are not, exactly as on screen. Bolding every line
                           of a cell holding seven of them makes a block
                           nobody reads. */
                        $kind = $line['kind'] ?? 'item';
                        $bold = $kind === 'caption' || count($lines) === 1;

                        /* A label line - "UPI: 1/02/03/04/777" - is set a
                           shade down and in grey, so the cell that names
                           the premises reads as a record card rather than
                           as six sentences. */
                        $target->addText((string) $line['text'], array_filter([
                            'size'  => $kind === 'field' ? $size - 0.5 : $size,
                            'color' => $tone['ink'] ?? ($kind === 'field' ? '555555' : null),
                            'bold'  => $bold,
                        ]), ['spaceAfter' => $kind === 'caption' ? 40 : 0]);
                    }
                }
            }
        }

        $section->addTextBreak();
        $section->addText(
            'City of Kigali Inspection Data Management System  -  printed '
                . $this->printedAt()->format('j F Y, H:i') . ' Kigali time'
                . (auth()->user() ? ' by ' . auth()->user()->name : ''),
            ['size' => 8, 'color' => '777777'],
            ['alignment' => Jc::CENTER]
        );

        $file = tempnam(sys_get_temp_dir(), 'cok-table-');

        try {
            IOFactory::createWriter($word, 'Word2007')->save($file);

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
            Settings::setOutputEscapingEnabled($escaping);
        }
    }
}
