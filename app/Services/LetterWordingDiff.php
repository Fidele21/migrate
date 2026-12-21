<?php

namespace App\Services;

use App\Models\Document;

/**
 * What the officer changed, set against the wording the unit approved.
 *
 * A letter carrying its own wording is flagged to the reviewer - that is
 * what partials/letter-cautions says - but only that it was changed, never
 * what the change was. So a reviewer reading a closure notice could see
 * that the paragraphs were the officer's and still have no way to tell
 * that the thirty days the approved form gives had become fifteen, short
 * of holding the two letters side by side and reading both. The one thing
 * a reviewer is there to catch was the one thing the screen would not show
 * them.
 *
 * The comparison is made where LetterController::bodyFrom() makes its own:
 * against LetterText::startingDraft(), unresolved, before any fact is
 * substituted in. That is the same question asked the same way - "does
 * this differ from the wording that would otherwise stand" - so a letter
 * this reports no change on is exactly a letter bodyFrom() would not have
 * stored, and the two can never disagree about whether a letter was
 * edited at all.
 *
 * Paragraphs first, words inside a paragraph second. A letter is read as
 * paragraphs and returned for revision by section, so that is the unit a
 * reviewer thinks in; the word marks inside one are what make "fifteen"
 * findable without reading the sentence twice.
 */
final class LetterWordingDiff
{
    /** A paragraph both carry unchanged. */
    public const SAME = 'same';

    /** A paragraph the officer wrote that the approved wording has not. */
    public const ADDED = 'added';

    /** A paragraph of the approved wording the officer dropped. */
    public const REMOVED = 'removed';

    /** One paragraph rewritten into another. */
    public const CHANGED = 'changed';

    /**
     * How much of two paragraphs must be common words before a removal and
     * an addition are read as one paragraph rewritten rather than as two
     * unrelated acts.
     *
     * Without this, an officer who struck the second paragraph and wrote a
     * new closing one would be shown as having rewritten the second into
     * the closing - a word diff between two sentences that have nothing to
     * do with each other, which is worse than no diff at all.
     */
    private const KINSHIP = 0.3;

    /**
     * The largest alignment table built outright, in cells.
     *
     * Generous for anything that is really a letter - a hundred paragraphs
     * against a hundred, or a six-hundred-word paragraph against a
     * four-hundred-word one - and short of the point where the table
     * itself is the problem. See align().
     */
    private const CELLS = 250000;

    /**
     * Worked out once per letter per request.
     *
     * A review screen asks three times - is there a diff, how big is it,
     * and what is it - and each answer otherwise re-reads the approved
     * form and rebuilds both alignment tables. Keyed on the wording
     * itself, so a letter edited mid-request is not answered from the
     * reading taken before the edit.
     *
     * @var array<string, ?array>
     */
    private static array $memo = [];

    /**
     * The letter against its approved wording, paragraph by paragraph.
     *
     * Null where the question does not arise: an imported file is not a
     * departure from the approved wording but a letter written outside it
     * altogether, with nothing to set it against, and a letter still
     * following the form or the clauses has not departed from anything.
     *
     * @return array<int, array{
     *   state: string, approved: ?string, letter: ?string,
     *   words: ?array<int, array{state: string, text: string}>
     * }>|null
     */
    public static function for(Document $letter): ?array
    {
        $key = $letter->id . ':' . md5((string) $letter->letter_body);

        return self::$memo[$key] ??= (
            LetterFile::isImported($letter) || ! LetterText::isEdited($letter)
                ? null
                : self::between(
                    LetterText::split(LetterText::startingDraft($letter)),
                    LetterText::split((string) $letter->letter_body)
                )
        );
    }

    /** Whether anything at all differs - for a screen deciding to offer the diff. */
    public static function changed(Document $letter): bool
    {
        return collect(self::for($letter) ?? [])
            ->contains(fn ($block) => $block['state'] !== self::SAME);
    }

    /**
     * How many paragraphs the officer touched, for a one-line summary.
     *
     * @return array{changed: int, added: int, removed: int}
     */
    public static function tally(Document $letter): array
    {
        $blocks = collect(self::for($letter) ?? []);

        return [
            'changed' => $blocks->where('state', self::CHANGED)->count(),
            'added'   => $blocks->where('state', self::ADDED)->count(),
            'removed' => $blocks->where('state', self::REMOVED)->count(),
        ];
    }

    /**
     * @param  array<int, string>  $approved
     * @param  array<int, string>  $letter
     * @return array<int, array{state: string, approved: ?string, letter: ?string, words: ?array}>
     */
    private static function between(array $approved, array $letter): array
    {
        $out = [];

        /* Runs of removals and additions are held back rather than emitted
           as they are met: a paragraph rewritten arrives as a removal
           followed by an addition, and the two are only one change. They
           are paired once the run ends and the alignment is back on
           common ground. */
        $dropped = [];
        $written = [];

        $flush = function () use (&$out, &$dropped, &$written) {
            $out = array_merge($out, self::pair($dropped, $written));
            $dropped = $written = [];
        };

        foreach (self::align($approved, $letter) as [$old, $new]) {
            if ($old !== null && $new !== null) {
                $flush();
                $out[] = self::block(self::SAME, $old, $new);

                continue;
            }

            if ($old !== null) {
                $dropped[] = $old;
            } else {
                $written[] = $new;
            }
        }

        $flush();

        return $out;
    }

    /**
     * Pair off a run of dropped paragraphs against a run of written ones.
     *
     * Paired in the order they stand, which is how an officer rewriting a
     * letter works through it; a pair too unlike each other to be one
     * rewrite (see KINSHIP) is left as the two separate acts it is.
     *
     * @param  array<int, string>  $dropped
     * @param  array<int, string>  $written
     * @return array<int, array{state: string, approved: ?string, letter: ?string, words: ?array}>
     */
    private static function pair(array $dropped, array $written): array
    {
        $out = [];

        while ($dropped !== [] && $written !== []) {
            $old = array_shift($dropped);
            $new = array_shift($written);

            if (self::kinship($old, $new) >= self::KINSHIP) {
                $out[] = self::block(self::CHANGED, $old, $new);

                continue;
            }

            /* Not a rewrite. Both halves get the plain treatment, and what
               follows is still offered to the pairing: a run may hold one
               paragraph genuinely rewritten and another merely struck, and
               refusing the first pairing says nothing about the rest. */
            $out[] = self::block(self::REMOVED, $old, null);
            $out[] = self::block(self::ADDED, null, $new);
        }

        foreach ($dropped as $old) {
            $out[] = self::block(self::REMOVED, $old, null);
        }

        foreach ($written as $new) {
            $out[] = self::block(self::ADDED, null, $new);
        }

        return $out;
    }

    /** @return array{state: string, approved: ?string, letter: ?string, words: ?array} */
    private static function block(string $state, ?string $approved, ?string $letter): array
    {
        return [
            'state'    => $state,
            'approved' => $approved,
            'letter'   => $letter,
            'words'    => $state === self::CHANGED
                ? self::words((string) $approved, (string) $letter)
                : null,
        ];
    }

    /**
     * The share of words two paragraphs hold in common, against the longer
     * of the two. Counted as a bag rather than a set, so a paragraph that
     * merely repeats a common word many times does not read as kin to one
     * that uses it once.
     */
    private static function kinship(string $old, string $new): float
    {
        $a = array_count_values(array_map('mb_strtolower', self::tokens($old)));
        $b = array_count_values(array_map('mb_strtolower', self::tokens($new)));

        $longer = max(array_sum($a), array_sum($b));

        if ($longer === 0) {
            return 0.0;
        }

        $common = 0;

        foreach ($a as $word => $count) {
            $common += min($count, $b[$word] ?? 0);
        }

        return $common / $longer;
    }

    /**
     * One paragraph against another, word by word.
     *
     * @return array<int, array{state: string, text: string}>
     */
    private static function words(string $approved, string $letter): array
    {
        $out = [];

        foreach (self::align(self::tokens($approved), self::tokens($letter)) as [$old, $new]) {
            [$state, $text] = match (true) {
                $old !== null && $new !== null => [self::SAME, $new],
                $old !== null                  => [self::REMOVED, $old],
                default                        => [self::ADDED, $new],
            };

            /* Neighbouring words of the same state are one run, so the
               screen marks "within fifteen days" once rather than marking
               each of its three words separately. */
            if ($out !== [] && end($out)['state'] === $state) {
                $out[array_key_last($out)]['text'] .= ' ' . $text;

                continue;
            }

            $out[] = ['state' => $state, 'text' => $text];
        }

        return $out;
    }

    /** A paragraph as its words, punctuation carried along with them. */
    private static function tokens(string $text): array
    {
        return preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Line two sequences up on what they have in common.
     *
     * A longest-common-subsequence walk, which is what gives "the officer
     * changed this paragraph" rather than "every paragraph from the second
     * one down is different" when a paragraph is inserted near the top.
     * The sequences here are a letter's paragraphs or a paragraph's words,
     * so the table is small and is built outright.
     *
     * @param  array<int, string>  $a
     * @param  array<int, string>  $b
     * @return array<int, array{0: ?string, 1: ?string}>  old and new, either
     *         side being null where the other has no counterpart
     */
    private static function align(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);

        /* The approved side is always small - a form or a clause sequence -
           but the officer's is bounded only by letter_body's 40,000
           characters, which as one unbroken paragraph is some six thousand
           words. A table that size would exhaust the request's memory
           rendering a review screen, so past the ceiling the two are
           reported as one wholly replaced by the other: coarse, but it is
           a letter nobody is reading paragraph by paragraph anyway, and
           the screen stays up. */
        if (($n + 1) * ($m + 1) > self::CELLS) {
            return array_merge(
                array_map(fn ($old) => [$old, null], $a),
                array_map(fn ($new) => [null, $new], $b)
            );
        }

        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j]
                    ? $lcs[$i + 1][$j + 1] + 1
                    : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $out = [];
        $i = $j = 0;

        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $out[] = [$a[$i], $b[$j]];
                $i++;
                $j++;
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $out[] = [$a[$i], null];
                $i++;
            } else {
                $out[] = [null, $b[$j]];
                $j++;
            }
        }

        while ($i < $n) {
            $out[] = [$a[$i], null];
            $i++;
        }

        while ($j < $m) {
            $out[] = [null, $b[$j]];
            $j++;
        }

        return $out;
    }
}
