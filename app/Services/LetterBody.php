<?php

namespace App\Services;

use App\Http\Controllers\LetterTemplateController;
use App\Models\Document;
use App\Models\User;

/**
 * The letter itself - one assembly, used everywhere it appears.
 *
 * Until now the letter's body was written into the Blade view, in one
 * fixed sequence of fire-safety paragraphs, while the Word export filled
 * an approved .docx chosen by letter type. The two did not say the same
 * thing: a closure notice read on screen as a request to put things right
 * within thirty days, because that is what the view printed regardless of
 * which letter it was. An officer therefore approved one document and
 * served another.
 *
 * So the body is assembled here instead, from the clause sequence each
 * letter type declares in config/letters.php, and the screen, the print
 * view and the Word export all read this one array. What is read is what
 * is signed, and what is signed is what is sent.
 */
final class LetterBody
{
    /**
     * @return array{
     *   ref: string, registry: string, year: string, place_date: string,
     *   addressee: array<int, string>, subject: string, salutation: string,
     *   paragraphs: array<int, string>, omitted: array<string, array<int, string>>,
     *   unapproved: array<int, string>, closing: string,
     *   signatory: array{name: string, title: string, signature_path: ?string, signed_at: ?\Illuminate\Support\Carbon},
     *   distribution: array<int, string>,
     *   annex: array{title: string, lines: array<int, string>},
     *   template: array{state: string, file: ?string, refusal: ?string, ready: bool},
     *   inspection_type: string, letter_type: string, letter_name: string
     * }
     */
    public static function for(Document $letter): array
    {
        $cfg        = config('letters');
        $fields     = LetterTemplateController::fields($letter);
        $inspection = $letter->inspection;
        $typeCode   = LetterTemplates::typeCodeOf($letter);

        $signature = $letter->signatures->firstWhere('stage', 'director')
                  ?? $letter->signatures->last();

        $assembled = self::assemble($letter, $fields, $typeCode);

        return [
            'ref'      => $fields['ref'],
            'registry' => data_get($cfg, 'reference.registry_code', '07.01.14'),
            'year'     => $fields['year'],

            'place_date' => 'Kigali, ku wa ' . $fields['date'],

            'addressee' => array_values(array_filter([
                'Bwana/Madamu ' . $fields['owner'],
                'Tel: ' . $fields['tel'],
                'KIGALI',
            ])),

            'subject'    => $fields['subject'],
            'salutation' => $fields['salutation'],

            'paragraphs' => $assembled['paragraphs'],

            /* Clauses left out for want of a fact, by clause key, and the
               facts each one wanted. */
            'omitted' => $assembled['omitted'],

            /* Clauses printed whose wording the Chief Inspector has not yet
               approved. Shown to the officer, never on the letter. */
            'unapproved' => $assembled['unapproved'],

            /* The clause that makes this the kind of letter it is, where it
               had to be left out. A fine notice with no fine recorded is
               not a fine notice, and must not be printed as one. */
            'incomplete' => $assembled['incomplete'],

            'closing' => data_get($cfg, 'closing', 'Mugire amahoro.'),

            'signatory' => self::signatory($letter, $fields, $signature),

            'distribution' => array_map(
                fn ($line) => strtr($line, [
                    ':district' => $fields['district'],
                    ':sector'   => $fields['sector'],
                ]),
                data_get($cfg, 'distribution', [])
            ),

            'annex' => [
                'title' => 'UMUGEREKA: IBISABWA / ANNEX: REQUIREMENTS',
                'lines' => $fields['recommendations'],
            ],

            'template' => [
                'state'   => LetterTemplates::stateForLetter($letter),
                'file'    => LetterTemplates::fileFor($typeCode, $letter->letter_type),
                'refusal' => LetterTemplates::refusalFor($letter),
                'ready'   => LetterTemplates::hasFor($letter),
            ],

            'inspection_type' => LetterTemplates::inspectionTypeName($typeCode),
            'letter_type'     => (string) $letter->letter_type,
            'letter_name'     => LetterTemplates::typeName((string) $letter->letter_type),

            /* Kept for the few screens that still want the raw figures. */
            'fields'     => $fields,
            'inspection' => $inspection,
        ];
    }

    /* ==============================================================
       The body
       ============================================================== */

    /**
     * The body, plus what was left out of it and why.
     *
     * Returns the paragraphs this letter type declares, in order, with
     * every placeholder filled; the clauses dropped for want of a fact,
     * keyed by clause with the facts each wanted; and the clauses printed
     * whose wording the Chief Inspector has not yet approved.
     *
     * A letter type with no clause sequence of its own falls back to the
     * enforcement sequence rather than printing nothing - an empty letter
     * would be served without anybody noticing.
     */
    private static function assemble(Document $letter, array $fields, ?string $typeCode): array
    {
        $cfg      = config('letters');
        $sequence = data_get($cfg, "types.{$letter->letter_type}.body")
            ?: data_get($cfg, 'types.enforcement.body', []);

        $substitutions = self::substitutions($letter, $fields, $typeCode);

        $paragraphs = [];
        $omitted    = [];
        $unapproved = [];

        foreach ($sequence as $key) {
            /* Wording the inspection type states differently. A wastewater
               inspection does not report missing extinguishers. */
            $clause = data_get($cfg, "clause_overrides.{$typeCode}.{$key}")
                ?: data_get($cfg, "clauses.{$key}");

            if (! filled($clause)) {
                continue;
            }

            /* A clause that depends on a fact the letter does not carry is
               left out, and said so - a prior reference on a letter that
               answers nothing, a fine amount with no fine recorded. The
               alternative is a sentence with a hole in it, served on a
               business over the City's name. */
            if ($missing = self::missingFacts($clause, $substitutions)) {
                $omitted[$key] = $missing;
                continue;
            }

            $text = trim(strtr($clause, $substitutions));

            if ($text === '') {
                continue;
            }

            if (in_array($key, data_get($cfg, 'unapproved', []), true)) {
                $unapproved[] = $key;
            }

            $paragraphs[] = $text;
        }

        $requires = data_get($cfg, "types.{$letter->letter_type}.requires", []);

        return [
            'paragraphs' => $paragraphs,
            'omitted'    => $omitted,
            'unapproved' => $unapproved,

            /* The clauses this letter cannot do without that were dropped. */
            'incomplete' => array_values(array_intersect($requires, array_keys($omitted))),
        ];
    }

    /**
     * Placeholders this clause needs that the letter cannot fill.
     *
     * Returns the placeholder names, so the screen can say which fact is
     * missing rather than leaving an officer to work out why a paragraph
     * they expected is not there.
     */
    private static function missingFacts(string $clause, array $substitutions): array
    {
        preg_match_all('/:[a-z_]{3,}/', $clause, $found);

        $missing = [];

        foreach ($found[0] ?? [] as $placeholder) {
            if (! array_key_exists($placeholder, $substitutions)
                || ! filled($substitutions[$placeholder])) {
                $missing[] = ltrim($placeholder, ':');
            }
        }

        return array_values(array_unique($missing));
    }

    private static function substitutions(Document $letter, array $fields, ?string $typeCode): array
    {
        $cfg = config('letters');

        /* The citation belongs to the inspection type: a petrol station
           letter cites the RURA regulation, a building letter does not. */
        $authority = data_get($cfg, "authority.{$typeCode}")
            ?: data_get($cfg, 'authority.default')
            ?: data_get($cfg, 'authority.building', '');

        return [
            ':authority'        => $authority,
            ':inspection_date'  => $fields['insp_date'],
            ':premises'         => $fields['premises'],
            ':sector'           => $fields['sector'],
            ':upi'              => $fields['upi'],
            ':district'         => $fields['district'],
            ':deadline'         => $fields['deadline'],
            ':prior_ref'        => $letter->prior_reference ?: '',
            ':prior_date'       => $letter->prior_date?->format('d/m/Y') ?: '',
            ':reply_date'       => $letter->reply_date?->format('d/m/Y') ?: '',
            ':fine_amount'      => $fields['fine_amount'],
            ':fine_legal_basis' => $fields['fine_legal_basis'],
            ':fine_due_date'    => $fields['fine_due_date'],
        ];
    }

    /* ==============================================================
       Who signs
       ============================================================== */

    /**
     * The post signs, not a person: whoever holds it at the time.
     *
     * A closure notice is the exception the Mayors carry - shutting a
     * premises for good is the Lord Mayor's signature and shutting it for
     * a season the Vice Mayor's - so the title printed under the
     * signature follows the letter, not a single configured role.
     */
    private static function signatory(Document $letter, array $fields, $signature): array
    {
        $role = self::signingRole($letter);

        $holder = User::whereHas('roles', fn ($q) => $q->where('name', $role))
            ->where('is_active', true)
            ->first();

        return [
            'role'  => $role,
            'name'  => $signature->signer_name ?? $holder?->name ?? $fields['signatory'],
            'title' => $role,

            /* The image recorded with the signature, not the one on the
               signer's profile today: a letter shows the mark that was
               made on it, and a later change of profile must not alter a
               document already signed. */
            'signature_path' => $signature?->signature_path,
            'signed_at'      => $signature?->signed_at,
        ];
    }

    /**
     * Why this letter cannot be printed on City stationery, in words an
     * officer can act on. Null when it can.
     *
     * The approved .docx has no way to leave a paragraph out, so a letter
     * whose defining clause was dropped would print the gap the screen was
     * careful to avoid - and the printed letter would stop matching the one
     * that was read and approved. Export refuses instead.
     */
    public static function incompleteReason(Document $letter): ?string
    {
        $body = self::for($letter);

        if ($body['incomplete'] === []) {
            return null;
        }

        $wants = collect($body['incomplete'])
            ->flatMap(fn ($clause) => $body['omitted'][$clause] ?? [])
            ->unique()
            ->map(fn ($fact) => str_replace('_', ' ', $fact))
            ->join(', ', ' and ');

        return 'This ' . $body['letter_name'] . ' is not complete: it still needs '
            . $wants . '. Record that against the inspection and the letter can '
            . 'be printed.';
    }

    /** The role whose signature this letter takes. */
    public static function signingRole(Document $letter): string
    {
        return match ($letter->letter_type) {
            'closure_permanent' => 'Lord Mayor',
            'closure_temporary' => 'Vice Mayor',
            default             => config('letters.signatory.role', 'Chief Inspector'),
        };
    }
}
