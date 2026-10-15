<?php

namespace App\Services;

use App\Http\Controllers\LetterTemplateController;
use App\Models\Document;
use Illuminate\Support\Facades\Cache;

/**
 * The body of one letter, and where it comes from.
 *
 * One rule, so that a letter has exactly one body however it was made:
 *
 *   a body stored on the letter is the letter - it was read, edited and
 *   approved as it stands, and nothing recomputes it afterwards
 *
 *   otherwise, where the inspection type has an approved .docx, the body
 *   is the wording in that form - read out of the file itself rather than
 *   transcribed, so the screen cannot drift from the print
 *
 *   otherwise the body is assembled from the clauses in config/letters.php,
 *   which is how a type with no approved form yet gets a letter at all
 *
 * The first time an officer edits, whichever default applied is frozen into
 * the letter and becomes the stored body. From then on there is nothing to
 * drift against: the screen, the print view, the reviewer's copy and the
 * Word export all render these same paragraphs.
 *
 * Markers are written as the unit's own forms write them - ${premises} -
 * and the clause convention :premises is accepted too, because a body
 * seeded from the clauses arrives carrying them.
 */
final class LetterText
{
    /** A body paragraph whose only content is the inspector's own list. */
    public const LIST_MARKER = '${recommendations}';

    /** What the forms write where wording is still awaiting approval. */
    private const PENDING = '/\[\s*UMWANDIKO NTIWEMEJWE.*?\]\s*/u';

    /**
     * Said of a body whose wording the Chief Inspector has not approved.
     *
     * Not a clause key like the ones config/letters.php uses, because a
     * letter with its own wording has no clauses - so the cautions partial
     * names it from this instead.
     */
    public const UNAPPROVED = 'body';

    /* ==============================================================
       The body
       ============================================================== */

    /**
     * The letter's body, resolved.
     *
     * @return array{
     *   paragraphs: array<int, array{text?: string, list?: array, clause: string}>,
     *   omitted: array<string, array<int, string>>,
     *   incomplete: array<int, string>, unapproved: array<int, string>,
     *   has_list: bool, source: string, raw: array<int, string>
     * }
     */
    public static function resolve(Document $letter): array
    {
        $source = self::sourceOf($letter);
        $raw    = self::rawFor($letter, $source);
        $values = self::values($letter);

        /* The bracket is taken out of the wording but not out of the
           officer's view: it is the unit's note that the Chief Inspector
           has not approved this paragraph, and that still has to be said
           before the letter goes up the chain. Asked of the form as it
           reads, because $raw has already had it removed. */
        $pending = self::hasPendingWording($letter, $source);

        $paragraphs = [];
        $omitted    = [];
        $hasList    = false;

        foreach ($raw as $i => $text) {
            $key = 'body_' . ($i + 1);

            if (trim($text) === self::LIST_MARKER || trim($text) === ':recommendations') {
                $paragraphs[] = [
                    'list'   => LetterTemplateController::fields($letter)['recommendations'],
                    'clause' => 'recommendations',
                ];
                $hasList = true;
                continue;
            }

            /* A paragraph resting on a fact the letter does not carry is
               left out, and said so. A fine notice whose amount is unknown
               would otherwise be served reading "ihazabu ry'amafaranga y'u
               Rwanda  (RWF)" over the City's name. */
            if ($missing = self::missing($text, $values)) {
                $omitted[$key] = $missing;
                continue;
            }

            $filled = trim(strtr($text, $values));

            if ($filled === '') {
                continue;
            }

            $paragraphs[] = ['text' => $filled, 'clause' => $key];
        }

        return [
            'paragraphs' => $paragraphs,
            'omitted'    => $omitted,
            'incomplete' => self::incomplete($letter, $omitted),
            'unapproved' => $pending ? [self::UNAPPROVED] : [],
            'has_list'   => $hasList,
            'source'     => $source,
            'raw'        => $raw,
        ];
    }

    /* ==============================================================
       Where the body comes from
       ============================================================== */

    public const STORED = 'stored';
    public const FORM   = 'form';
    public const CLAUSE = 'clause';

    /** Which of the three the letter's body is taken from. */
    public static function sourceOf(Document $letter): string
    {
        if (filled($letter->letter_body)) {
            return self::STORED;
        }

        return LetterTemplates::hasFor($letter) ? self::FORM : self::CLAUSE;
    }

    /** Whether the officer's own wording stands on this letter. */
    public static function isEdited(Document $letter): bool
    {
        return self::sourceOf($letter) === self::STORED;
    }

    /**
     * The body as it is held, unresolved - the paragraphs an officer edits.
     *
     * @return array<int, string>
     */
    public static function rawFor(Document $letter, ?string $source = null): array
    {
        return match ($source ?? self::sourceOf($letter)) {
            self::STORED => self::split((string) $letter->letter_body),
            self::FORM   => self::clean(self::fromForm($letter)),
            default      => self::fromClauses($letter),
        };
    }

    /**
     * Whether the wording still carries the unit's own note that the Chief
     * Inspector has not approved it.
     *
     * Asked of the form as it reads on disk. A body an officer has written
     * is not standard wording awaiting approval - it is that officer's, and
     * the reviewer reads it as such - so a stored body answers for itself.
     */
    private static function hasPendingWording(Document $letter, string $source): bool
    {
        $raw = match ($source) {
            self::STORED => self::split((string) $letter->letter_body),
            self::FORM   => self::fromForm($letter),
            default      => self::fromClauses($letter),
        };

        return (bool) preg_grep(self::PENDING, $raw);
    }

    /**
     * The starting draft for an officer who has not yet edited: whichever
     * default applies, ready to be stored as the letter's own.
     */
    public static function startingDraft(Document $letter): string
    {
        return self::join(self::rawFor($letter, match (true) {
            LetterTemplates::hasFor($letter) => self::FORM,
            default                          => self::CLAUSE,
        }));
    }

    /**
     * The wording in the approved form, as it reads.
     *
     * Cached against the file's own modification time: the form is read on
     * every view of every letter of that type, and it changes only when an
     * administrator replaces the file - at which point the key changes with
     * it and the new wording is picked up without anyone clearing a cache.
     */
    private static function fromForm(Document $letter): array
    {
        $path = LetterTemplates::pathForLetter($letter);

        if ($path === null) {
            return self::fromClauses($letter);
        }

        try {
            $paragraphs = Cache::remember(
                'letter-form:' . md5($path) . ':' . @filemtime($path),
                now()->addDay(),
                fn () => LetterDocx::bodyParagraphs($path)
            );
        } catch (\Throwable) {
            /* A form that cannot be read must not take the letter down with
               it - the clauses still produce a letter the officer can work
               with, and the export refuses separately and says why. */
            return self::fromClauses($letter);
        }

        /* The cache above holds the form's own words, which do not vary
           by letter - so this, which does, is asked of every letter
           after the cache rather than baked into what is cached. */
        return self::agreeFaultCount($paragraphs, $letter);
    }

    /**
     * "Ikosa" is one fault; construction/letter_fine.docx is written for
     * that ordinary case and says so twice. A visit that found more than
     * one still has to read correctly, so where it did, "ikosa" becomes
     * "amakosa" and the verb that agrees with it, "rihanishwa", becomes
     * "ahanishwa" - the same two words the form used before this one
     * fault at a time, and the same pair the general clauses still use
     * for letters with no approved form at all.
     *
     * Scoped to this one form, not asked of every letter read from a
     * file: building/letter_fine.docx happens to carry the same word
     * and was not asked for.
     */
    private static function agreeFaultCount(array $paragraphs, Document $letter): array
    {
        $typeCode = LetterTemplates::typeCodeOf($letter);

        if ($typeCode !== 'construction' || $letter->letter_type !== 'fine') {
            return $paragraphs;
        }

        if (($letter->inspection?->faults?->count() ?? 0) <= 1) {
            return $paragraphs;
        }

        return array_map(fn ($p) => strtr($p, [
            'ikosa'      => 'amakosa',
            'rihanishwa' => 'ahanishwa',
        ]), $paragraphs);
    }

    /**
     * The clause sequence this letter type declares, unresolved.
     *
     * The same sequence LetterBody assembles, taken as text so that it can
     * seed a stored body. Clause placeholders are left as they are; resolve()
     * accepts both conventions.
     */
    private static function fromClauses(Document $letter): array
    {
        $cfg      = config('letters');
        $typeCode = LetterTemplates::typeCodeOf($letter);

        $sequence = data_get($cfg, "bodies.{$typeCode}.{$letter->letter_type}")
            ?: data_get($cfg, "types.{$letter->letter_type}.body")
            ?: data_get($cfg, 'types.enforcement.body', []);

        $out = [];

        foreach ($sequence as $key) {
            if ($key === 'recommendations') {
                $out[] = self::LIST_MARKER;
                continue;
            }

            $clause = data_get($cfg, "clause_overrides.{$typeCode}.{$key}")
                ?: data_get($cfg, "clauses.{$key}");

            if (filled($clause)) {
                $out[] = (string) $clause;
            }
        }

        return $out;
    }

    /**
     * Wording the Chief Inspector has not approved is not printed.
     *
     * Two of the unit's forms carry "[UMWANDIKO NTIWEMEJWE - DRAFT PENDING
     * CHIEF INSPECTOR REVIEW]" inside the operative paragraph, so the fine
     * notice and the temporary closure have been going out to businesses
     * with that bracket in them. It is a note to the unit, not a sentence
     * addressed to the owner, so it is taken out of the wording - the
     * screen still warns the officer separately that the clause is not yet
     * approved.
     */
    private static function clean(array $paragraphs): array
    {
        return array_values(array_filter(array_map(
            fn ($p) => trim(preg_replace(self::PENDING, '', $p) ?? $p),
            $paragraphs
        ), fn ($p) => $p !== ''));
    }

    /* ==============================================================
       Markers
       ============================================================== */

    /**
     * Every fact the body can draw on, under both conventions.
     *
     * @return array<string, string>
     */
    public static function values(Document $letter): array
    {
        $facts = self::withAliases(self::facts($letter));
        $out   = [];

        foreach ($facts as $name => $value) {
            $out['${' . $name . '}'] = (string) $value;
            $out[':' . $name]        = (string) $value;
        }

        return $out;
    }

    /**
     * The same facts again under the spellings the unit's forms use.
     *
     * The forms were written by hand over time and do not agree about what
     * a marker is called: one asks for ${permit_issue_date} and
     * ${inspection date}, another for ${inspectiondate}, for facts the
     * platform holds as permit_date and insp_date. config/letters.php
     * names each spelling against the fact it means.
     *
     * Kept out of facts() itself so the edit screen still lists the facts
     * an officer can use once each, by their own names, rather than listing
     * every spelling three of them happen to have.
     *
     * @param  array<string, string>  $facts
     * @return array<string, string>
     */
    public static function withAliases(array $facts): array
    {
        foreach (config('letters.marker_aliases', []) as $spelling => $fact) {
            if (! array_key_exists($spelling, $facts) && array_key_exists($fact, $facts)) {
                $facts[$spelling] = $facts[$fact];
            }
        }

        return $facts;
    }

    /**
     * The facts themselves, by bare name - what the Word export fills its
     * markers from, and what the edit screen lists for the officer.
     *
     * @return array<string, string>
     */
    public static function facts(Document $letter): array
    {
        $fields = LetterTemplateController::fields($letter);

        unset($fields['recommendations']);

        $extra = [];

        foreach (LetterBody::bodyFacts($letter, $fields) as $name => $value) {
            $extra[ltrim($name, ':')] = $value;
        }

        return array_map(fn ($v) => (string) $v, $extra + $fields);
    }

    /**
     * Markers this paragraph needs that the letter cannot fill.
     *
     * @return array<int, string>
     */
    private static function missing(string $text, array $values): array
    {
        /* Anything inside ${...} counts as a marker, not only a tidy name.
           The unit's forms do not write tidy names: one carries
           ${fault_number)} with a bracket typed by mistake and another
           ${inspection date} with a space in the middle. A pattern that
           insisted on [a-z_0-9]+ matched neither, so neither was ever
           reported missing - and a letter with no fault recorded printed
           "amakosa nomero: : ," with the gap left in rather than dropping
           the paragraph, which is the one thing this check exists to
           prevent. */
        preg_match_all('/\$\{([^}]{1,45})\}|:([a-z_]{3,})/i', $text, $found, PREG_SET_ORDER);

        $aliases = config('letters.marker_aliases', []);
        $missing = [];

        foreach ($found as $m) {
            $name  = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
            $token = $m[1] !== '' ? '${' . $name . '}' : ':' . $name;

            if (! array_key_exists($token, $values) || ! filled($values[$token])) {
                /* Reported by the fact's own name, not by whichever
                   spelling this form happened to use for it. An officer
                   told a letter "needs money_wordsi" has been told
                   nothing; and config/letters.php names the facts a
                   letter cannot do without by their real names, so the
                   two have to agree. */
                $missing[] = $aliases[$name] ?? $name;
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * Facts without which this is not the letter it claims to be.
     *
     * A notice of fine with no fine recorded is not a notice of fine. The
     * paragraph carrying the missing fact is dropped, and the export then
     * refuses rather than printing a letter whose point has gone.
     *
     * @return array<int, string>
     */
    private static function incomplete(Document $letter, array $omitted): array
    {
        $required = config('letters.requires_markers.' . $letter->letter_type, []);

        $gone = collect($omitted)->flatten()->unique()->all();

        return array_values(array_intersect($required, $gone));
    }

    /* ==============================================================
       Text in, text out
       ============================================================== */

    /** Paragraphs from stored text: a blank line starts a new one. */
    public static function split(string $text): array
    {
        $parts = preg_split('/\R\s*\R/u', str_replace("\r\n", "\n", trim($text))) ?: [];

        return array_values(array_filter(array_map(
            fn ($p) => trim(preg_replace('/\R/u', ' ', $p) ?? $p),
            $parts
        ), fn ($p) => $p !== ''));
    }

    /** And back again, for the edit screen and for storage. */
    public static function join(array $paragraphs): string
    {
        return implode("\n\n", $paragraphs);
    }
}
