<?php

namespace App\Services;

/**
 * Small corrections to the HTML a PDF is written from.
 *
 * TCPDF lays a document out as it writes it, one line at a time, and it
 * has no notion that the three cells of a table row belong together. When
 * a row meets the bottom of a page it is cut where the page ends: the
 * name and the job position print on one page and the signature box on
 * the next, with the row's borders drawn around both halves. On a
 * signature table that reads as a second, empty table under a headerless
 * grid - which is what a reader sees, because nothing on the next page
 * says what the columns are.
 *
 * The fix is TCPDF's own. Given nobr="true", it writes the element inside
 * a transaction, notices it crossed the page boundary, rolls the whole
 * thing back and starts it again at the top of the next page. It is drawn
 * once, whole, on one page or the other. (It gives up after one attempt,
 * so an element genuinely taller than a page still prints rather than
 * looping for ever.)
 *
 * Two companion pieces finish the job:
 *
 *   <thead> - a table long enough to span pages marks its header rows
 *   that way, and TCPDF repeats them at the top of each page the table
 *   continues onto, so a continued table is never a headerless grid
 *
 *   <div nobr="true"> - a short section whose heading, lead and table
 *   should not be separated says so, and travels as one
 *
 * The rows are marked here rather than by hand in each document because a
 * table added next year would otherwise be a table that splits again, and
 * nobody would connect the two.
 */
final class PdfHtml
{
    /**
     * Every table row drawn whole, or moved entire to the next page.
     *
     * Rows inside a section already marked to travel as one are left
     * alone, and this is not a nicety. TCPDF holds a single rollback
     * point: startTransaction() commits whatever transaction is already
     * open before beginning its own. So a row that starts its own
     * transaction inside a nobr section silently commits the section's -
     * the section loses its way back, and only the row moves. Marking
     * both is worse than marking either, which is the whole reason this
     * walks the document rather than running one expression over it.
     *
     * Rows that already carry a nobr of their own are left as they are,
     * and a row inside a <thead> needs nothing: TCPDF keeps a header
     * block whole by itself and strips the attribute from the copy it
     * repeats.
     *
     * Not free: each marked row costs a transaction, which clones the
     * writer's state. That is nothing across the hundred-odd rows of a
     * report and would be ruinous across the thousands of a spreadsheet
     * export, so this is applied to the documents people read and sign
     * rather than to every PDF the platform produces.
     */
    public static function rowsStayWhole(string $html): string
    {
        $out  = '';
        $at   = 0;
        $deep = 0;

        /* The depth of the <div nobr="true"> we are inside, or null. Only
           the outermost counts: once a section travels as one, everything
           within it travels with it. */
        $whole = null;

        preg_match_all('/<div\b[^>]*>|<\/div\s*>|<tr\b[^>]*>/i', $html, $tags, PREG_OFFSET_CAPTURE);

        foreach ($tags[0] as [$tag, $pos]) {
            $out .= substr($html, $at, $pos - $at);
            $at   = $pos + strlen($tag);

            if (stripos($tag, '</div') === 0) {
                if ($whole === $deep) {
                    $whole = null;
                }

                $deep = max(0, $deep - 1);
                $out .= $tag;

                continue;
            }

            if (stripos($tag, '<div') === 0) {
                ++$deep;

                if ($whole === null && preg_match('/\bnobr\s*=\s*["\']?true/i', $tag)) {
                    $whole = $deep;
                }

                $out .= $tag;

                continue;
            }

            $out .= ($whole !== null || preg_match('/\bnobr\s*=/i', $tag))
                ? $tag
                : preg_replace('/^<tr/i', '<tr nobr="true"', $tag, 1);
        }

        return $out . substr($html, $at);
    }
}
