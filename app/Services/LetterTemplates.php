<?php

namespace App\Services;

use App\Http\Controllers\InspectionTypeController;
use App\Models\Document;

/**
 * Which letters the unit can actually write, for which inspections.
 *
 * Every inspection type needs its own form of each letter: a notice to a
 * petrol station and a notice to a wastewater plant cite different
 * instruments and carry different obligations, so one .docx per letter
 * type was never enough - the form has to be chosen by the inspection it
 * arises from as well.
 *
 * Where no approved form exists, that is said plainly: on the templates
 * page, on the drafting form, and in the refusal if a download is
 * attempted anyway. Nothing falls back to another premises' wording,
 * because a letter carrying the wrong citation is worse than no letter.
 */
final class LetterTemplates
{
    /** Relative to storage/app. */
    public const DIR = 'templates/';

    /** An approved form exists and the file is on disk. */
    public const READY = 'ready';

    /** The form is named in config but the file is not there. */
    public const FILE_MISSING = 'file_missing';

    /** No approved form has been provided for this combination yet. */
    public const NOT_PROVIDED = 'not_provided';

    /**
     * The platform sets this letter out itself, from the clauses in
     * config/letters.php, rather than filling an approved .docx.
     *
     * Not a lesser state than READY. The unit's Ongoing.docx carries the
     * wording for an ongoing-construction fine but not the markers a
     * TemplateProcessor fills - its placeholders are {plain} braces - so
     * filling it would serve a letter reading "{Owner}". The wording is
     * transcribed into the clauses and rendered, which also means the
     * letter read on screen and the letter that prints are the same
     * assembly rather than two kept in step by hand.
     */
    public const RENDERED = 'rendered';

    /** The four letters every inspection type is expected to have. */
    public static function requiredTypes(): array
    {
        return config('letters.required_types', []);
    }

    /** Every letter type the unit defines, required or not. */
    public static function allTypes(): array
    {
        return array_keys(config('letters.types', []));
    }

    public static function typeName(string $letterType): string
    {
        return config("letters.types.{$letterType}.name", $letterType);
    }

    /* ==============================================================
       Resolving one letter
       ============================================================== */

    /** The file named for this inspection type and letter type, if any. */
    public static function fileFor(?string $typeCode, ?string $letterType): ?string
    {
        if ($typeCode === null || $letterType === null) {
            return null;
        }

        $file = config("letters.templates.{$typeCode}.{$letterType}");

        return filled($file) ? (string) $file : null;
    }

    /** Does the platform set this letter out from its own clauses? */
    public static function isRendered(?string $typeCode, ?string $letterType): bool
    {
        if ($typeCode === null || $letterType === null) {
            return false;
        }

        return in_array(
            $letterType,
            config('letters.rendered.' . $typeCode, []),
            true
        );
    }

    /** Where that file should be, whether or not it is there. */
    public static function expectedPath(?string $typeCode, ?string $letterType): ?string
    {
        $file = self::fileFor($typeCode, $letterType);

        return $file === null ? null : storage_path('app/' . self::DIR . $file);
    }

    /** The file itself, or null if there is nothing to open. */
    public static function pathFor(?string $typeCode, ?string $letterType): ?string
    {
        $path = self::expectedPath($typeCode, $letterType);

        return ($path !== null && is_file($path)) ? $path : null;
    }

    public static function stateFor(?string $typeCode, ?string $letterType): string
    {
        if (self::fileFor($typeCode, $letterType) === null) {
            return self::isRendered($typeCode, $letterType)
                ? self::RENDERED
                : self::NOT_PROVIDED;
        }

        return self::pathFor($typeCode, $letterType) === null
            ? self::FILE_MISSING
            : self::READY;
    }

    /** Is there an approved .docx to fill? */
    public static function has(?string $typeCode, ?string $letterType): bool
    {
        return self::stateFor($typeCode, $letterType) === self::READY;
    }

    /**
     * Can this letter be produced at all, by either route?
     *
     * What the drafting form and the templates page ask. Whether it comes
     * from the City's own .docx or from the clauses is a matter of how it
     * is laid out, not of whether an officer may write it.
     */
    public static function producible(?string $typeCode, ?string $letterType): bool
    {
        return in_array(
            self::stateFor($typeCode, $letterType),
            [self::READY, self::RENDERED],
            true
        );
    }

    /**
     * Is this letter awaiting wording the unit has not supplied?
     *
     * The opposite of producible, and said as its own question because it
     * is what the screens now show. A letter with no approved form used to
     * be written out from the standard clauses so that an officer was
     * never left with nothing - which meant the platform served letters
     * whose wording the Chief Inspector had never approved, for inspection
     * types the unit had not yet written a letter for at all.
     *
     * Such a letter is now pending: the screen says so, and the export
     * refuses. Writing one from wording nobody approved is worse than
     * saying there is not one yet.
     *
     * The ongoing-construction fine notice is not pending - it is RENDERED,
     * from the unit's own wording transcribed clause by clause, which is a
     * different thing from the general clauses standing in for a letter
     * nobody has written.
     */
    public static function isPending(?string $typeCode, ?string $letterType): bool
    {
        return ! self::producible($typeCode, $letterType);
    }

    /**
     * The same question of a letter already drafted - which can answer
     * it from its own wording rather than from its type's.
     *
     * A letter whose wording is on the row is not awaiting wording. The
     * type-level question above asks whether the unit has supplied a
     * form or a set of clauses for letters of this kind; once a human
     * has written this one, that is no longer what decides whether
     * there is anything to serve.
     *
     * Every appeal response is in exactly that case from the moment it
     * is started: it has no approved form and no standard clauses by
     * design - see config('letters.appeal_bodies'), which the Director
     * is given as a draft and writes over - so asked of its type alone
     * it read as pending for ever, and the screens hid the Word export
     * of a letter the export itself would have produced quite happily.
     * LetterController::word() has always tested it this way; this is
     * the same test, so the button and the route agree.
     */
    public static function isPendingFor(Document $letter): bool
    {
        if (LetterText::isEdited($letter)) {
            return false;
        }

        return self::isPending(self::typeCodeOf($letter), $letter->letter_type);
    }

    /* ==============================================================
       Resolving for a letter already drafted
       ============================================================== */

    /**
     * The inspection type a letter belongs to.
     *
     * A letter is always drafted from an inspection, so the type comes
     * from there. Null for the handful of imported letters that carry no
     * inspection - those are records of correspondence already sent, not
     * documents this platform produces.
     */
    public static function typeCodeOf(Document $letter): ?string
    {
        return $letter->inspection?->type_code;
    }

    public static function pathForLetter(Document $letter): ?string
    {
        return self::pathFor(self::typeCodeOf($letter), $letter->letter_type);
    }

    /**
     * The approved form named for this letter, by its path under
     * storage/app/templates - which is what a letter records as the form
     * it was born from, so a reviewer can be told which one that was.
     */
    public static function fileForLetter(Document $letter): ?string
    {
        return self::fileFor(self::typeCodeOf($letter), $letter->letter_type);
    }

    public static function stateForLetter(Document $letter): string
    {
        return self::stateFor(self::typeCodeOf($letter), $letter->letter_type);
    }

    public static function hasFor(Document $letter): bool
    {
        return self::stateForLetter($letter) === self::READY;
    }

    /**
     * Why a letter cannot be exported, in words an officer can act on.
     * Null when it can.
     */
    public static function refusalFor(Document $letter): ?string
    {
        $typeCode  = self::typeCodeOf($letter);
        $inspection = self::inspectionTypeName($typeCode);
        $letterName = self::typeName((string) $letter->letter_type);

        return match (self::stateForLetter($letter)) {
            self::READY, self::RENDERED => null,

            self::FILE_MISSING => "The approved form for the {$letterName} on {$inspection} "
                . 'is recorded, but the file itself is not on this server. '
                . 'Please ask the administrator to restore it.',

            default => "There is no approved form yet for the {$letterName} on "
                . "{$inspection}, so this letter cannot be printed on City "
                . 'stationery. It can still be drafted, read and exported as a plain '
                . 'Word document.',
        };
    }

    /* ==============================================================
       What can be written for a given inspection
       ============================================================== */

    /** Letter types that can be produced for this inspection type. */
    public static function availableFor(?string $typeCode): array
    {
        return array_values(array_filter(
            self::allTypes(),
            fn ($t) => self::producible($typeCode, $t)
        ));
    }

    /** Required letters this inspection type still has no wording for. */
    public static function outstandingFor(?string $typeCode): array
    {
        return array_values(array_filter(
            self::requiredTypes(),
            fn ($t) => ! self::producible($typeCode, $t)
        ));
    }

    /* ==============================================================
       The whole picture, for the templates page
       ============================================================== */

    /**
     * Every live inspection type against the four required letters.
     *
     * Rows carry the inspection type's own name and group so the page
     * reads as the unit's work rather than as configuration keys.
     *
     * @return array<int, array{code: string, name: string, group: string,
     *                          letters: array<string, array{state: string, file: ?string, name: string}>,
     *                          ready: int, outstanding: array<int, string>}>
     */
    public static function coverage(bool $liveOnly = true): array
    {
        $rows = [];

        foreach (config('inspection_types.groups', []) as $group) {
            foreach ($group['types'] ?? [] as $code => $type) {
                if ($liveOnly && ! ($type['live'] ?? false)) {
                    continue;
                }

                /* Fines are an enforcement ledger rather than an inspection
                   anybody writes a letter from, so it is not held to the
                   four-letter standard. */
                if ($code === 'fines') {
                    continue;
                }

                $letters = [];

                foreach (self::requiredTypes() as $letterType) {
                    $letters[$letterType] = [
                        'state' => self::stateFor($code, $letterType),
                        'file'  => self::fileFor($code, $letterType),
                        'name'  => self::typeName($letterType),
                    ];
                }

                $rows[] = [
                    'code'        => $code,
                    'name'        => $type['name'] ?? $code,
                    'group'       => $group['label'] ?? '',
                    'letters'     => $letters,
                    'ready'       => count(array_filter(
                        $letters,
                        fn ($l) => in_array($l['state'], [self::READY, self::RENDERED], true)
                    )),
                    'outstanding' => self::outstandingFor($code),
                ];
            }
        }

        return $rows;
    }

    /** Inspection types with no complete set of letters, by name. */
    public static function inspectionTypesWithGaps(): array
    {
        return array_values(array_map(
            fn ($row) => $row['name'],
            array_filter(self::coverage(), fn ($row) => $row['outstanding'] !== [])
        ));
    }

    public static function inspectionTypeName(?string $typeCode): string
    {
        if ($typeCode === null) {
            return 'this inspection';
        }

        try {
            return InspectionTypeController::resolve($typeCode)['name'] ?? $typeCode;
        } catch (\Throwable) {
            return $typeCode;
        }
    }
}
