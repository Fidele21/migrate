<?php

namespace App\Services;

use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * The City's letter form, with the body put into it.
 *
 * The approved .docx carries the stationery - the reference block, the
 * address, the subject line, the closing, the signature block, who is
 * copied, the annex - and, until now, the body wording as well. That last
 * part was the trouble: the body was fixed in the file while the screen
 * assembled its own from config/letters.php, and the two drifted. A
 * permanent closure read on screen as a suspension until the requirements
 * were met and printed as a closure for good.
 *
 * So the body is taken out of the form at export time and the letter's own
 * body put in its place. Nothing on disk is altered: the approved files
 * are gitignored, deployed by hand, and the record of what the unit
 * approved. They are read, never written.
 *
 * The body slot is either an explicit ${body} marker, where a file has been
 * prepared with one, or the paragraphs between the standalone salutation
 * and the closing - which is where the body sits in all four of the unit's
 * forms. One locator, used both to read the wording out of a form as the
 * starting draft and to put a letter's body back in, so the two can never
 * disagree about which paragraphs are the body.
 */
final class LetterDocx
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** The marker a prepared form uses to say where the body goes. */
    public const SLOT = '${body}';

    /**
     * The body wording in an approved form, paragraph by paragraph.
     *
     * This is what seeds a letter's first draft, so the wording an officer
     * reads and edits starts as exactly the wording the unit approved -
     * rather than a transcription of it kept in step by hand.
     *
     * @return array<int, string>
     */
    public static function bodyParagraphs(string $path): array
    {
        [$doc, $xp] = self::read($path);

        return array_map(
            fn (\DOMNode $n) => self::textOf($n, $xp),
            self::slot($doc, $xp)
        );
    }

    /**
     * Fill a form: the scalar values, the body, and the annex.
     *
     * @param  array<string, string>  $values      markers without their braces
     * @param  array<int, string|array<int, string>>  $paragraphs  the body,
     *         already resolved; an array where the paragraph is the
     *         inspector's own list rather than a sentence
     * @param  array<int, string>     $annex       the inspector's own lines
     * @return string  path to a temporary .docx the caller must dispose of
     */
    public static function fill(
        string $path, array $values, array $paragraphs, array $annex = []
    ): string {
        /* The body is structural - paragraphs added and removed - so it is
           done on the XML, and the scalars are left to TemplateProcessor,
           which also repairs markers Word has split across runs.

           The paragraphs themselves are handed over, not merely counted,
           because the staging has to know which of them is the inspector's
           list: that one is set left while the prose is justified. */
        $staged = self::stage($path, $paragraphs);

        Settings::setOutputEscapingEnabled(false);

        $t = new TemplateProcessor($staged);

        foreach ($values as $key => $value) {
            $t->setValue($key, self::escape((string) $value));
        }

        /* A paragraph that is the inspector's list arrives as its lines and
           is broken as Word breaks them. It must not go through escape():
           lines() escapes each line itself and then joins them with the
           run break, so escaping the result again turns the break into
           visible text and the letter prints "TO STOP ACTIVITIES</w:t>
           <w:br/><w:t>TO SEARCH FOR PERMIT" to the premises.

           Only the ongoing-construction form showed this, because it is
           the only one that sets the list out in the body rather than in
           an annex - and the annex was always filled by the branch below,
           which does not double-escape. */
        foreach (array_values($paragraphs) as $i => $text) {
            $t->setValue(
                'body_' . ($i + 1),
                is_array($text) ? self::lines($text) : self::escape($text)
            );
        }

        $t->setValue('recommendations', self::lines($annex));

        $out = storage_path('app/' . uniqid('letter_', true) . '.docx');
        $t->saveAs($out);

        @unlink($staged);

        return $out;
    }

    /**
     * Every paragraph in a .docx, as text.
     *
     * Not the body slot but the whole document, because this is used to
     * read a letter the platform did not write - one an officer imported -
     * and such a file has no slot to find. A reviewer has to be able to
     * read an imported letter on the screen they approve it from; without
     * this they would be approving a file they had to open separately,
     * which is how a letter and the thing that prints come to disagree.
     *
     * Formatting is lost, which is said where this is shown. The wording
     * is not.
     *
     * @return array<int, string>
     */
    public static function paragraphsOf(string $path): array
    {
        [, $xp] = self::read($path);

        $out = [];

        foreach ($xp->query('/w:document/w:body//w:p') as $p) {
            $text = self::textOf($p, $xp);

            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * Every marker the form carries, anywhere in it.
     *
     * The whole file, not the body: a form may mark a fact in its
     * reference block, its distribution list or its annex, and that still
     * counts as the form stating it.
     *
     * Run splits are healed by concatenating the text nodes with nothing
     * between them, which is how Word's own reader sees them - a marker
     * typed as one word may be stored as "${perm" and "it_number}" in two
     * runs, and a scan that put a space between them would miss it and
     * report a form as silent about a fact it does state.
     *
     * @return array<int, string>  marker names, without their braces
     */
    public static function markersOf(string $path): array
    {
        $zip = new \ZipArchive();

        if ($zip->open($path) !== true) {
            return [];
        }

        $text = '';

        foreach (['word/document.xml', 'word/header1.xml', 'word/footer1.xml',
                  'word/footnotes.xml', 'word/endnotes.xml'] as $part) {
            $xml = $zip->getFromName($part);

            if ($xml === false) {
                continue;
            }

            $doc = new \DOMDocument();

            if (! @$doc->loadXML($xml)) {
                continue;
            }

            $xp = new \DOMXPath($doc);
            $xp->registerNamespace('w', self::W);

            foreach ($xp->query('//w:t') as $t) {
                $text .= $t->textContent;
            }
        }

        $zip->close();

        preg_match_all('/\$\{([^}]{1,45})\}|\{([A-Za-z_][A-Za-z_0-9]{1,40})\}/', $text, $found, PREG_SET_ORDER);

        $aliases = config('letters.marker_aliases', []);
        $out     = [];

        foreach ($found as $m) {
            $name  = trim($m[1] !== '' ? $m[1] : ($m[2] ?? ''));
            $out[] = $aliases[$name] ?? $name;
        }

        return array_values(array_unique($out));
    }

    /** Several lines inside one paragraph, as Word breaks them. */
    public static function lines(array $lines): string
    {
        return implode('</w:t><w:br/><w:t>', array_map(
            fn ($l) => self::escape((string) $l), $lines
        ));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /* ==============================================================
       Finding the body
       ============================================================== */

    /** @return array{0: \DOMDocument, 1: \DOMXPath} */
    private static function read(string $path): array
    {
        $zip = new \ZipArchive();

        if ($zip->open($path) !== true) {
            throw new \RuntimeException("Cannot open the letter form at {$path}.");
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if ($xml === false) {
            throw new \RuntimeException("The letter form at {$path} has no document in it.");
        }

        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        $doc->loadXML($xml);

        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('w', self::W);

        self::normalise($doc, $xp);

        return [$doc, $xp];
    }

    /**
     * The form as the platform reads it, which is not quite as it was typed.
     *
     * Two things the unit's forms do that stop them being filled, repaired
     * here in memory. Nothing is written back: the files on disk stay byte
     * for byte the ones the unit approved.
     *
     *   a marker written {in plain braces} fills nothing, because a
     *   TemplateProcessor fills ${marker} alone - so "Bwana/Madamu
     *   {ownername}" was served with the braces showing. The names
     *   config/letters.php lists are promoted
     *
     *   a salutation typed out - "Madam/Bwana," - rather than marked
     *   leaves the body impossible to find, because the body is what lies
     *   between the salutation and the closing. Such a line becomes the
     *   marker, which both finds the body and makes the salutation print
     *   as the one the officer chose rather than as whatever was typed
     *
     * Both are template defects and worth correcting in Word eventually.
     * Until then this is the difference between using the unit's own
     * letter and writing a different one from the clauses.
     */
    private static function normalise(\DOMDocument $doc, \DOMXPath $xp): void
    {
        foreach (config('letters.plain_brace_markers', []) as $name) {
            self::rewrite($xp, '{' . $name . '}', '${' . $name . '}');
        }

        $typed = array_map('trim', config('letters.salutation_lines', []));

        if ($typed === []) {
            return;
        }

        foreach ($xp->query('/w:document/w:body/w:p') as $p) {
            $text = trim(self::textOf($p, $xp));

            /* The salutation value already ends in its own punctuation -
               "Bwana/Madamu;" - so a form writing "${salutation};" on the
               line prints it twice over.

               Rewritten paragraph-wide rather than by text, because Word
               commonly splits exactly here, keeping "${salutation}" in one
               run and ";" in the next - in which case there is no single
               run holding the whole thing to replace. */
            if ($text !== '${salutation};' && ! in_array($text, $typed, true)) {
                continue;
            }

            /* The first run carries the marker and the rest are emptied, so
               a line Word split into several does not repeat it. */
            foreach (iterator_to_array($xp->query('.//w:t', $p)) as $k => $t) {
                $t->nodeValue = $k === 0 ? '${salutation}' : '';
            }

            return;
        }
    }

    /**
     * Replace a run of text wherever it appears whole in one run.
     *
     * Word may split a marker across runs, in which case it is left alone
     * and prints as it stands - which is what it did before. Nothing is
     * made worse by failing to find it.
     */
    private static function rewrite(\DOMXPath $xp, string $from, string $to): void
    {
        foreach ($xp->query('//w:t') as $t) {
            if (str_contains($t->textContent, $from)) {
                $t->nodeValue = str_replace($from, $to, $t->textContent);
            }
        }
    }

    /**
     * The paragraphs that are the body.
     *
     * A prepared form says so with ${body}. The unit's own forms do not, so
     * the body is read as what lies between the salutation standing on its
     * own line and the closing - "Mugire amahoro." - which is the shape all
     * four of them share.
     *
     * @return array<int, \DOMElement>
     */
    private static function slot(\DOMDocument $doc, \DOMXPath $xp): array
    {
        $paragraphs = iterator_to_array($xp->query('/w:document/w:body/w:p'));

        foreach ($paragraphs as $p) {
            if (trim(self::textOf($p, $xp)) === self::SLOT) {
                return [$p];
            }
        }

        $closing = trim((string) config('letters.closing', 'Mugire amahoro.'));

        $from = null;
        $to   = null;

        foreach ($paragraphs as $i => $p) {
            $text = trim(self::textOf($p, $xp));

            /* The salutation on its own line, not the one in the address
               block above it - that one carries the owner's name with it. */
            if ($from === null && in_array($text, ['${salutation}', '${salutation};'], true)) {
                $from = $i + 1;
                continue;
            }

            if ($from !== null && $text === $closing) {
                $to = $i - 1;
                break;
            }
        }

        if ($from === null || $to === null || $to < $from) {
            throw new \RuntimeException(
                'The body of this letter form cannot be located. It should hold '
                . 'the salutation on a line of its own, the body, then "' . $closing
                . '" - or a ${body} marker where the body belongs.'
            );
        }

        return array_slice($paragraphs, $from, $to - $from + 1);
    }

    private static function textOf(\DOMNode $node, \DOMXPath $xp): string
    {
        $text = '';

        foreach ($xp->query('.//w:t | .//w:br | .//w:tab', $node) as $n) {
            $text .= $n->localName === 't' ? $n->textContent : ' ';
        }

        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /* ==============================================================
       Putting the body back
       ============================================================== */

    /**
     * A copy of the form with the body slot opened out into one numbered
     * marker per paragraph, ready for TemplateProcessor to fill.
     *
     * Each new paragraph is a clone of the first body paragraph, so it
     * keeps the form's own justification, spacing and font: the letter
     * looks as the unit laid it out, whatever it now says.
     */
    private static function stage(string $path, array $paragraphs): string
    {
        [$doc, $xp] = self::read($path);

        $slot   = self::slot($doc, $xp);
        $anchor = $slot[0];
        $parent = $anchor->parentNode;

        /* The paragraph whose formatting the body is written in, which is
           not always the first one in the slot: building/letter_fine.docx
           opens its body with a blank line, and a blank paragraph carries
           no run to copy a face and a justification from. The first
           paragraph that has text is used instead, while the anchor stays
           where it is as the place the body is inserted. */
        $template = self::blankParagraph(self::written($slot, $xp) ?? $anchor, $xp);

        foreach (array_values($paragraphs) as $i => $block) {
            $p = $template->cloneNode(true);

            $xp2 = new \DOMXPath($p->ownerDocument);
            $xp2->registerNamespace('w', self::W);

            /* The clone carries one empty run; the marker goes in it. */
            $t = $xp2->query('.//w:t', $p)->item(0);
            $t->nodeValue = '${body_' . ($i + 1) . '}';

            self::layout($p, $xp2, is_array($block));

            $parent->insertBefore($p, $anchor);
        }

        foreach ($slot as $p) {
            $parent->removeChild($p);
        }

        self::stageSignatory($doc, $xp);

        $out = storage_path('app/' . uniqid('form_', true) . '.docx');

        if (! copy($path, $out)) {
            throw new \RuntimeException('Cannot stage the letter form for filling.');
        }

        $zip = new \ZipArchive();
        $zip->open($out);

        /* Read before writing: ZipArchive holds changes until close, and
           reading an entry back out of an archive being rewritten is not
           worth relying on. */
        $styles = $zip->getFromName('word/styles.xml');

        $zip->addFromString('word/document.xml', self::resized($doc));

        if ($styles !== false) {
            $zip->addFromString('word/styles.xml', self::restyled($styles));
        }

        $zip->close();

        return $out;
    }

    /* ==============================================================
       How it is laid out
       ============================================================== */

    /**
     * The order a paragraph's properties must appear in.
     *
     * Word's schema states w:pPr as a sequence, not a set, and a reader is
     * entitled to reject a document that puts w:jc before w:spacing. Only
     * the elements this class touches, and the ones it has to position
     * itself against, are listed.
     */
    private const P_ORDER = [
        'tabs', 'autoSpaceDE', 'autoSpaceDN', 'bidi', 'adjustRightInd',
        'snapToGrid', 'spacing', 'ind', 'contextualSpacing', 'jc',
        'textDirection', 'textAlignment', 'outlineLvl', 'divId', 'cnfStyle',
        'rPr', 'sectPr',
    ];

    /**
     * Spacing and alignment for one body paragraph.
     *
     * The form spaced its paragraphs by putting empty ones between them.
     * Those empty paragraphs are inside the body slot, so they are removed
     * along with the rest of it, and the clones that replace them carried
     * no spacing of their own - which is why every paragraph of an
     * exported letter ran straight into the next.
     *
     * Stated as real Word paragraph spacing instead, which reads the same
     * and survives an officer editing the letter afterwards: an empty
     * paragraph is something they have to maintain, a spacing rule is not.
     *
     * The inspector's list is set left. Justifying it would stretch three
     * words of a numbered line across the width of the page to meet a
     * right margin that is not there.
     */
    private static function layout(\DOMElement $p, \DOMXPath $xp, bool $isList): void
    {
        $cfg = config('letters.word', []);

        $pPr = $xp->query('./w:pPr', $p)->item(0);

        if ($pPr === null) {
            $pPr = $p->ownerDocument->createElementNS(self::W, 'w:pPr');
            $p->insertBefore($pPr, $p->firstChild);
        }

        self::setProperty($pPr, $xp, 'spacing', [
            'w:before'   => '0',
            'w:after'    => (string) (int) round(($cfg['space_after'] ?? 10) * 20),
            'w:line'     => (string) (int) round(($cfg['line_spacing'] ?? 1.15) * 240),
            'w:lineRule' => 'auto',
        ]);

        self::setProperty($pPr, $xp, 'jc', [
            'w:val' => $isList
                ? ($cfg['list_alignment'] ?? 'left')
                : ($cfg['text_alignment'] ?? 'both'),
        ]);
    }

    /**
     * Set one property of a paragraph, in the place the schema wants it.
     *
     * @param  array<string, string>  $attributes
     */
    private static function setProperty(
        \DOMElement $pPr, \DOMXPath $xp, string $name, array $attributes
    ): void {
        foreach (iterator_to_array($xp->query('./w:' . $name, $pPr)) as $old) {
            $pPr->removeChild($old);
        }

        $node = $pPr->ownerDocument->createElementNS(self::W, 'w:' . $name);

        foreach ($attributes as $attribute => $value) {
            $node->setAttribute($attribute, $value);
        }

        $at = array_search($name, self::P_ORDER, true);

        /* Before the first property that must follow this one. */
        foreach ($pPr->childNodes as $child) {
            $seen = $child instanceof \DOMElement
                ? array_search($child->localName, self::P_ORDER, true)
                : false;

            if ($seen !== false && $at !== false && $seen > $at) {
                $pPr->insertBefore($node, $child);

                return;
            }
        }

        $pPr->appendChild($node);
    }

    /**
     * The whole document at the size the unit asked for.
     *
     * Every run that states a size is set to it, and the document default
     * is set as well so that runs stating none follow too. Applied to the
     * whole letter rather than to the body alone: a body in one size
     * inside stationery in another reads as a document assembled from two
     * documents, which is what it is and what it should not look like.
     */
    private static function resized(\DOMDocument $doc): string
    {
        $half = self::halfPoints();

        if ($half === null) {
            return $doc->saveXML();
        }

        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('w', self::W);

        foreach ($xp->query('//w:sz | //w:szCs') as $sz) {
            $sz->setAttribute('w:val', (string) $half);
        }

        return $doc->saveXML();
    }

    /**
     * And the document's default run size, for runs that state none.
     *
     * styles.xml carries docDefaults. The forms set a face there and no
     * size, so a run without its own size falls back to Word's own 10pt
     * and the letter came out in two sizes.
     */
    private static function restyled(string $styles): string
    {
        $half = self::halfPoints();

        if ($half === null) {
            return $styles;
        }

        $doc = new \DOMDocument();

        if (! @$doc->loadXML($styles)) {
            return $styles;
        }

        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('w', self::W);

        foreach ($xp->query('//w:sz | //w:szCs') as $sz) {
            $sz->setAttribute('w:val', (string) $half);
        }

        $rPr = $xp->query('/w:styles/w:docDefaults/w:rPrDefault/w:rPr')->item(0);

        if ($rPr !== null) {
            foreach (['sz', 'szCs'] as $name) {
                if ($xp->query('./w:' . $name, $rPr)->length === 0) {
                    $node = $doc->createElementNS(self::W, 'w:' . $name);
                    $node->setAttribute('w:val', (string) $half);
                    $rPr->appendChild($node);
                }
            }
        }

        return $doc->saveXML();
    }

    /** The configured size in the half-points Word stores, or null. */
    private static function halfPoints(): ?int
    {
        $points = config('letters.word.font_size');

        return filled($points) ? (int) round(((float) $points) * 2) : null;
    }

    /**
     * The name above the signature becomes a marker too.
     *
     * All four of the unit's forms have a person's name typed above
     * ${signatory} - "BAGAMBIKI Hubert" - so the Word letter printed that
     * name whoever had actually signed, and printed it twice over, because
     * ${signatory} was being filled with the signer's name as well and
     * never with the post. A permanent closure is the Lord Mayor's
     * signature; it was going out over the Chief Inspector's name.
     *
     * The line is turned into ${signatory_name} so the post and the person
     * holding it both print correctly, and the screen and the file say the
     * same thing. Nothing is written to the approved form: this is the
     * staged copy. A form that does not carry such a line is left alone,
     * and the caller is told so by what it gets back.
     */
    private static function stageSignatory(\DOMDocument $doc, \DOMXPath $xp): bool
    {
        $paragraphs = iterator_to_array($xp->query('/w:document/w:body/w:p'));

        foreach ($paragraphs as $i => $p) {
            if (trim(self::textOf($p, $xp)) !== '${signatory}' || $i === 0) {
                continue;
            }

            $above = $paragraphs[$i - 1];
            $name  = trim(self::textOf($above, $xp));

            /* A name, not a marker and not the blank line a form might
               leave for a handwritten signature. */
            if ($name === '' || str_contains($name, '${')) {
                return false;
            }

            foreach (iterator_to_array($xp->query('.//w:t', $above)) as $k => $t) {
                $t->nodeValue = $k === 0 ? '${signatory_name}' : '';
            }

            return true;
        }

        return false;
    }

    /**
     * The first of these paragraphs that actually carries a run.
     *
     * @param  array<int, \DOMElement>  $paragraphs
     */
    private static function written(array $paragraphs, \DOMXPath $xp): ?\DOMElement
    {
        foreach ($paragraphs as $p) {
            if ($xp->query('./w:r', $p)->length > 0) {
                return $p;
            }
        }

        return null;
    }

    /**
     * One paragraph with the anchor's formatting and a single empty run.
     *
     * Built by cloning and then emptying rather than from scratch: a
     * paragraph assembled by hand would lose the pPr and rPr the unit set,
     * and the body would print in the wrong face.
     */
    private static function blankParagraph(\DOMElement $anchor, \DOMXPath $xp): \DOMElement
    {
        $p = $anchor->cloneNode(true);

        $xp2 = new \DOMXPath($p->ownerDocument);
        $xp2->registerNamespace('w', self::W);

        $runs = iterator_to_array($xp2->query('./w:r', $p));

        if ($runs === []) {
            throw new \RuntimeException('The body of this letter form carries no text to copy.');
        }

        /* Keep the first run, drop the rest: a paragraph Word has split
           into several runs would otherwise repeat the marker in each. */
        foreach (array_slice($runs, 1) as $r) {
            $p->removeChild($r);
        }

        $first = $runs[0];

        foreach (iterator_to_array($xp2->query('./w:t', $first)) as $t) {
            $first->removeChild($t);
        }

        $t = $p->ownerDocument->createElementNS(self::W, 'w:t');
        $t->setAttribute('xml:space', 'preserve');
        $first->appendChild($t);

        return $p;
    }
}
