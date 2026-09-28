<?php

namespace App\Services;

/**
 * Reads rows from a CSV or an .xlsx, whichever the file actually is.
 *
 * The unit works in Excel and exports to whatever the browser offers, so a
 * file named .csv is regularly an .xlsx and the other way round. The name is
 * therefore ignored and the first bytes are read instead: a ZIP signature
 * means a workbook.
 *
 * .xlsx is unzipped and parsed with SimpleXML rather than through a
 * spreadsheet library, because zip and simplexml are already present on
 * every machine this runs on and vendor/ is committed to the repository -
 * adding a dependency the size of PhpSpreadsheet to read thirteen columns
 * would be paid for on every deployment.
 *
 * Only what a register needs is supported: one sheet, cell values, shared
 * strings. Formulas are read as their last computed value, which is what a
 * spreadsheet shows and therefore what was worked from.
 */
class SpreadsheetReader
{
    private const XL_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /**
     * Every row as an array of strings, the first being the headings.
     *
     * @return iterable<int, array<int, string>>
     */
    public function rows(string $path): iterable
    {
        return $this->isZip($path) ? $this->xlsxRows($path) : $this->csvRows($path);
    }

    public function looksLikeSpreadsheet(string $path): bool
    {
        return $this->isZip($path);
    }

    /** A ZIP signature: every .xlsx is a zip archive. */
    private function isZip(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $magic = fread($handle, 2);
        fclose($handle);

        return $magic === 'PK';
    }

    private function csvRows(string $path): iterable
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }

        try {
            while (($row = fgetcsv($handle)) !== false) {
                /* A sheet saved from Google carries a byte order mark on the
                   first heading, which would stop it being recognised. */
                if (isset($row[0])) {
                    $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
                }

                yield array_map(fn ($c) => (string) $c, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    private function xlsxRows(string $path): iterable
    {
        $zip = new \ZipArchive();

        if ($zip->open($path) !== true) {
            throw new \RuntimeException("Cannot open {$path} as a workbook.");
        }

        try {
            $shared = $this->sharedStrings($zip);
            $sheet  = $this->firstSheet($zip);

            if ($sheet === null) {
                throw new \RuntimeException('That workbook holds no worksheet.');
            }

            $xml = new \SimpleXMLElement($sheet);
            $xml->registerXPathNamespace('x', self::XL_NS);

            foreach ($xml->sheetData->row as $row) {
                yield $this->cellsOf($row, $shared);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Cells placed at their real column, not in the order they appear.
     *
     * An empty cell is simply absent from the file, so reading them in
     * sequence would shift every later value one column left and silently
     * put a fine amount under the wrong heading.
     */
    private function cellsOf(\SimpleXMLElement $row, array $shared): array
    {
        $cells = [];
        $max   = -1;

        foreach ($row->c as $cell) {
            $reference = (string) $cell['r'];
            $index     = $reference !== '' ? $this->columnIndex($reference) : $max + 1;
            $type      = (string) $cell['t'];

            $value = match ($type) {
                's'         => $shared[(int) $cell->v] ?? '',
                'inlineStr' => $this->flattenText($cell->is),
                default     => isset($cell->v) ? (string) $cell->v : '',
            };

            $cells[$index] = $value;
            $max = max($max, $index);
        }

        /* Filled so the array is a plain list and a missing cell reads as
           an empty string rather than a missing key. */
        $out = [];

        for ($i = 0; $i <= $max; $i++) {
            $out[$i] = $cells[$i] ?? '';
        }

        return $out;
    }

    /** "C" from "C12", then C to 2. */
    private function columnIndex(string $reference): int
    {
        $letters = preg_replace('/\d+/', '', $reference) ?? '';
        $index   = 0;

        foreach (str_split(strtoupper($letters)) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }

    private function sharedStrings(\ZipArchive $zip): array
    {
        $raw = $zip->getFromName('xl/sharedStrings.xml');

        if ($raw === false) {
            return [];
        }

        $xml    = new \SimpleXMLElement($raw);
        $shared = [];

        foreach ($xml->si as $item) {
            $shared[] = $this->flattenText($item);
        }

        return $shared;
    }

    /** A string may be split across runs for formatting; joined back up. */
    private function flattenText(?\SimpleXMLElement $node): string
    {
        if ($node === null) {
            return '';
        }

        $text = '';

        foreach ($node->xpath('.//*[local-name()="t"]') ?: [] as $part) {
            $text .= (string) $part;
        }

        return $text !== '' ? $text : (string) $node;
    }

    private function firstSheet(\ZipArchive $zip): ?string
    {
        for ($i = 1; $i <= 20; $i++) {
            $raw = $zip->getFromName("xl/worksheets/sheet{$i}.xml");

            if ($raw !== false) {
                return $raw;
            }
        }

        return null;
    }
}
