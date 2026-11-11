<?php

namespace Tests\Unit;

use App\Services\PdfHtml;
use PHPUnit\Framework\TestCase;

/**
 * A table row is drawn whole, or moved to the next page entire.
 *
 * What this guards against was reported from a sealed report: the
 * signature table met the bottom of a page and was cut where the page
 * ended. The officer's name and job position printed on one page and the
 * signature box on the next, each half wearing its share of the row's
 * borders, under a continuation that said nothing about what its columns
 * were.
 *
 * The second thing it guards is subtler and was found by trying it. TCPDF
 * holds one rollback point: starting a transaction commits whatever
 * transaction is already open. So a row that marks itself inside a
 * section already marked to travel as one silently commits the section's
 * rollback point - the heading and its lead are then stranded at the foot
 * of the page while the table alone moves over. Marking both is worse
 * than marking either.
 */
class PdfHtmlTest extends TestCase
{
    public function test_a_row_is_marked_to_stay_whole(): void
    {
        $this->assertSame(
            '<table><tr nobr="true"><td>one</td></tr></table>',
            PdfHtml::rowsStayWhole('<table><tr><td>one</td></tr></table>'),
        );
    }

    /** Whatever else the row carries is left where it was. */
    public function test_the_row_keeps_its_own_attributes(): void
    {
        $this->assertSame(
            '<table><tr nobr="true" class="k" bgcolor="#eee"><td>one</td></tr></table>',
            PdfHtml::rowsStayWhole('<table><tr class="k" bgcolor="#eee"><td>one</td></tr></table>'),
        );
    }

    /** A document that already says what it wants is not argued with. */
    public function test_a_row_that_already_says_so_is_untouched(): void
    {
        foreach (['<tr nobr="true">', '<tr nobr="false">'] as $row) {
            $this->assertSame($row . '</tr>', PdfHtml::rowsStayWhole($row . '</tr>'));
        }
    }

    /**
     * The one that matters: inside a block that travels as one, a row
     * marks nothing. A second transaction commits the first.
     */
    public function test_rows_inside_a_whole_block_are_left_alone(): void
    {
        $html = '<div nobr="true"><h2>Signatures</h2>'
              . '<table><tr><th>Name</th></tr><tr><td>Officer</td></tr></table>'
              . '</div>';

        $this->assertSame($html, PdfHtml::rowsStayWhole($html));
    }

    /** And a div inside a cell does not end the block early. */
    public function test_a_nested_div_does_not_end_the_block(): void
    {
        $html = '<div nobr="true"><table>'
              . '<tr><td><div class="small">ink</div></td></tr>'
              . '<tr><td>second</td></tr>'
              . '</table></div>'
              . '<table><tr><td>after</td></tr></table>';

        $this->assertSame(
            str_replace('<tr><td>after', '<tr nobr="true"><td>after', $html),
            PdfHtml::rowsStayWhole($html),
        );
    }

    /** The block ends where it ends, and ordinary rows resume. */
    public function test_rows_after_a_block_are_marked_again(): void
    {
        $out = PdfHtml::rowsStayWhole(
            '<div nobr="true"><table><tr><td>in</td></tr></table></div>'
            . '<table><tr><td>out</td></tr></table>'
        );

        $this->assertStringContainsString('<tr><td>in</td></tr>', $out);
        $this->assertStringContainsString('<tr nobr="true"><td>out</td></tr>', $out);
    }

    /** An ordinary div is just a div. */
    public function test_a_plain_div_does_not_shelter_its_rows(): void
    {
        $this->assertSame(
            '<div class="x"><table><tr nobr="true"><td>one</td></tr></table></div>',
            PdfHtml::rowsStayWhole('<div class="x"><table><tr><td>one</td></tr></table></div>'),
        );
    }

    /** Nothing else about the document changes. */
    public function test_the_rest_of_the_document_is_untouched(): void
    {
        $html = '<h1>INSPECTION REPORT</h1><p>Text with <b>markup</b> &amp; entities.</p>'
              . '<img src="data:image/png;base64,AAAA"><br><hr>';

        $this->assertSame($html, PdfHtml::rowsStayWhole($html));
    }
}
