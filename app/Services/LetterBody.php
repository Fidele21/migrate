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
     *   paragraphs: array<int, array{text?: string, list?: array, clause: string}>,
     *   text: string, omitted: array<string, array<int, string>>,
     *   unapproved: array<int, string>, closing: string,
     *   signatory: array{name: string, title: string, signature_path: ?string, signed_at: ?\Illuminate\Support\Carbon},
     *   distribution: array<int, string>,
     *   annex: ?array{title: string, lines: array<int, string>},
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

            /* The salutation the officer chose, not a fixed one. This
               read "Bwana/Madamu" on every letter however the drafting
               form was answered, so a notice addressed to a named woman
               was headed to "Bwana/Madamu" while the filled .docx beside
               it - which does fill ${salutation} - said "Madamu". The
               screen and the file now address the same person the same
               way. */
            'addressee' => array_values(array_filter([
                trim($fields['salutation'] . ' ' . $fields['owner']),
                'Tel: ' . $fields['tel'],
                'KIGALI',
            ])),

            'subject'    => $fields['subject'],
            'salutation' => $fields['salutation'],

            /* Blocks, not strings: a paragraph carries 'text', and the
               inspector's own list carries 'list'. */
            'paragraphs' => $assembled['paragraphs'],

            /* Every word of the body, for anything that wants to read the
               letter rather than lay it out. */
            'text' => collect($assembled['paragraphs'])->pluck('text')->filter()->join(' '),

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

            /* Facts this kind of letter must state, which the letter will
               not state - not because they are unknown, but because the
               approved form has nowhere to put them.
               'incomplete' above is the other half of the same question
               and cannot answer this one: it catches a paragraph dropped
               for want of a fact, and says nothing about a fact the form
               never mentions at all. */
            'unstated' => self::unstated($letter, $fields, $assembled),

            'closing' => data_get($cfg, 'closing', 'Mugire amahoro.'),

            'signatory' => self::signatory($letter, $fields, $signature),

            /* Who is copied. Ongoing construction copies the One Stop
               Centre and does not copy the Inspectorate, so an inspection
               type may replace the list. */
            'distribution' => array_map(
                fn ($line) => strtr($line, [
                    ':district' => $fields['district'],
                    ':sector'   => $fields['sector'],
                ]),
                data_get($cfg, "distribution_overrides.{$typeCode}")
                    ?: data_get($cfg, 'distribution', [])
            ),

            /* Only where the body does not already set them out. The
               ongoing-construction letter carries the inspector's list in
               the body itself, as the unit's template does, so an annex
               repeating it would be the same page twice. */
            'annex' => $assembled['has_list'] ? null : [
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
        $cfg = config('letters');

        /* The letter's own body, where it has one - stored on the letter
           because an officer edited it, or read out of the approved .docx
           for its inspection type. Either way it is the one body: the
           screen, the print view, the reviewer's copy and the Word export
           all render what comes back from here.

           The clause assembly below is what remains, and it is what an
           inspection type with no approved form still gets - construction,
           desk review, wastewater. It can also seed a stored body, so a
           clause letter becomes editable like any other. */
        if (LetterText::sourceOf($letter) !== LetterText::CLAUSE) {
            $resolved = LetterText::resolve($letter);

            return [
                'paragraphs' => $resolved['paragraphs'],
                'has_list'   => $resolved['has_list'],
                'omitted'    => $resolved['omitted'],

                /* Where the form itself says the wording is still awaiting
                   the Chief Inspector. The bracket saying so is taken out
                   of the letter - it was being served on businesses - but
                   the officer is still told. */
                'unapproved' => $resolved['unapproved'],
                'incomplete' => $resolved['incomplete'],
            ];
        }

        /* The sequence this letter takes. A letter type declares a default;
           an inspection type may replace it, because the fine letter for
           ongoing construction is a different document from the fine letter
           for an occupied building - it cites the building permit, names
           every fault found, and asks for payment within seven days. */
        $sequence = data_get($cfg, "bodies.{$typeCode}.{$letter->letter_type}")
            ?: data_get($cfg, "types.{$letter->letter_type}.body")
            ?: data_get($cfg, 'types.enforcement.body', []);

        $substitutions = self::substitutions($letter, $fields, $typeCode);

        $paragraphs = [];
        $omitted    = [];
        $unapproved = [];

        foreach ($sequence as $key) {
            /* Not a sentence but the inspector's own words, set out where
               the unit's template puts them. The ongoing-construction letter
               carries them in the body; the occupied-building letters point
               to an annex instead. */
            if ($key === 'recommendations') {
                $paragraphs[] = [
                    'list'  => $fields['recommendations'],
                    'clause' => 'recommendations',
                ];
                continue;
            }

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

            $paragraphs[] = ['text' => $text, 'clause' => $key];
        }

        /* The clause this letter cannot do without. An inspection type
           with a body of its own names its own, because the clause the
           general letter depends on may not appear in it at all. */
        $requires = data_get($cfg, "requires_overrides.{$typeCode}.{$letter->letter_type}")
            ?: data_get($cfg, "types.{$letter->letter_type}.requires", []);

        return [
            'paragraphs' => $paragraphs,

            /* Whether the inspector's list is in the body, so the annex is
               not a second copy of it. */
            'has_list' => (bool) collect($paragraphs)->firstWhere('clause', 'recommendations'),
            'omitted'    => $omitted,
            'unapproved' => $unapproved,

            /* The clauses this letter cannot do without that were dropped. */
            'incomplete' => array_values(array_intersect($requires, array_keys($omitted))),
        ];
    }

    /**
     * Every fault recorded against the inspection, as the letter cites them.
     *
     * Named in Kinyarwanda where the unit has given a translation, because
     * the letter is in Kinyarwanda. Empty where none was recorded, which
     * drops the clause that cites them - a fine letter naming no fault is
     * not a fine letter, and the export refuses it.
     */
    private static function faultList(Document $letter): string
    {
        $faults = $letter->inspection?->faults;

        if (blank($faults)) {
            return '';
        }

        return $faults
            ->map(fn ($f) => trim(($f->fault?->code ? $f->fault->code . ': ' : '')
                . ($f->fault?->nameInKinyarwanda() ?? '')))
            ->filter()
            ->join(', ', ' no ');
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

    /**
     * The facts a body can draw on beyond the form's own markers.
     *
     * Exposed for App\Services\LetterText, so a stored body and a clause
     * assembly resolve from one list rather than two that have to be kept
     * in step - which is the mistake this whole arrangement exists to undo.
     */
    public static function bodyFacts(Document $letter, array $fields): array
    {
        return self::substitutions($letter, $fields, LetterTemplates::typeCodeOf($letter));
    }

    private static function substitutions(Document $letter, array $fields, ?string $typeCode): array
    {
        $cfg = config('letters');

        /* The citation belongs to the inspection type: a petrol station
           letter cites the RURA regulation, a building letter does not. */
        $authority = data_get($cfg, "authority.{$typeCode}")
            ?: data_get($cfg, 'authority.default')
            ?: data_get($cfg, 'authority.building', '');

        $inspection = $letter->inspection;

        return [
            ':authority'        => $authority,
            ':inspection_date'  => $fields['insp_date'],

            /* The permit the works are being carried out under, and where
               they are. An ongoing-construction letter cites both.

               Taken from $fields rather than read off the inspection
               again. They were being resolved twice, here and in
               LetterTemplateController::fields(), and this copy won -
               which meant giving the permit a dotted fallback there had no
               effect and the paragraph citing the permit, the report, the
               UPI, the district, the sector and the cell went on being
               dropped whole whenever a permit number had not been typed
               in. One definition, so there is nothing to disagree with. */
            ':permit_number'    => $fields['permit_number'],
            ':permit_date'      => $fields['permit_date'],
            ':cell'             => $fields['cell'],
            ':village'          => $inspection?->entity?->village ?: '',

            /* Every fault recorded, by its number and its Kinyarwanda name:
               "9: Kubaka nta rwiyemezamirimo…, 14: Kutubahiriza…". The
               unit's template names three; a letter names what was found. */
            ':faults'           => self::faultList($letter),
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

        /* Who actually approved it, where no formal signature carries
           that name - approving a letter no longer asks for one, it
           being signed by hand once printed, so the transition that
           moved it to APPROVED is what the name is read off instead.
           Kept behind the signature for a letter approved before this,
           which still carries one. */
        $approver = $signature?->signer_name
            ?? $letter->transitionLog->firstWhere('to_status', Document::APPROVED)?->actor?->name;

        return [
            'role'  => $role,

            /* Whoever approved, or whoever holds the post - and nobody at
               all where neither is known, which leaves the line blank for
               a signature by hand. It used to fall back to the name of the
               post, so a permanent closure printed "Chief Inspector" where
               the person's name belongs and "Lord Mayor" underneath it. */
            'name'  => $approver ?? $holder?->name ?? '',
            'title' => $role,

            /* The image recorded with a signature, not the one on the
               signer's profile today - kept for a letter approved before
               this, which still carries one; a letter approved since has
               none, and is signed by hand once printed instead. */
            'signature_path' => $signature?->signature_path,
            'signed_at'      => $signature?->signed_at ?? $letter->approved_at,
        ];
    }

    /**
     * Facts the letter must state that it is not going to state.
     *
     * 'requires_markers' names what makes each letter the letter it claims
     * to be - a notice of fine, its amount. Until now that was enforced
     * one way only: the paragraph carrying the fact is dropped when the
     * fact is unknown, and the export refuses. That catches a letter whose
     * fine has not been recorded.
     *
     * It cannot catch a form with nowhere to print the fine. The
     * ongoing-construction fine notice is exactly that: the amount is
     * known, nothing is dropped, nothing refuses, and the letter goes out
     * imposing no fine - the quietest possible failure, on a document that
     * may be read in court.
     *
     * So the question is also asked the other way round: of each fact this
     * letter must state and does have, does the letter actually say it
     * anywhere? A fact the form marks, in the body or in the stationery,
     * counts as said. A fact nowhere in the form and nowhere in the body
     * the officer wrote does not.
     *
     * This is a caution and not a refusal. Which form a letter is written
     * on is the unit's decision, not the platform's; what the platform owes
     * them is that nobody signs it without being told.
     *
     * @return array<int, string>
     */
    private static function unstated(Document $letter, array $fields, array $assembled): array
    {
        /* 'must_state' and not 'requires_markers': the latter includes
           facts a form needs only because of how it words things - the
           building notice prints the amount in words as well as in
           figures - and a form stating the amount in figures alone is not
           hiding it. See the note in config/letters.php. */
        $required = config('letters.must_state.' . $letter->letter_type, []);

        if ($required === []) {
            return [];
        }

        $path    = LetterTemplates::pathForLetter($letter);
        $markers = $path === null ? [] : LetterDocx::markersOf($path);

        /* Everything the letter will say, the inspector's own list
           included.
           The list is where the amount goes on an ongoing-construction
           notice: that form has no fine paragraph, and the unit's practice
           is that the inspector writes the amount into the recommendations
           themselves. Reading only the sentences missed it and reported
           a letter as stating no fine when the inspector had just written
           it in - which is the way a caution stops being read. */
        $body = collect($assembled['paragraphs'])
            ->map(fn ($p) => $p['text'] ?? implode(' ', $p['list'] ?? []))
            ->filter()
            ->join(' ');

        $out = [];

        foreach ($required as $fact) {
            /* A form that marks the fact can print it, so whether it does
               is the other question's business: unknown, the paragraph is
               dropped and 'incomplete' refuses the export. Reporting it
               here as well would say the same thing twice. */
            if (in_array($fact, $markers, true)) {
                continue;
            }

            $value = trim((string) ($fields[$fact] ?? ''));

            /* The officer may have written it in themselves, which is the
               remedy this caution asks for - and on an ongoing-construction
               notice it is the unit's own practice rather than a remedy.
               Matched on the digits alone, so an amount written 7050000 or
               7.050.000 or "Frw 7,050,000" counts as stated: the question
               is whether the letter says the sum, not whether the officer
               punctuated it the way number_format does. */
            if ($value !== '' && self::saysTheSame($body, $value)) {
                continue;
            }

            /* Otherwise the letter will not say it - and this holds whether
               the fact is known or not. A form with nowhere to print the
               fine states no fine either way, and the unknown case is the
               worse of the two: nothing is dropped, so nothing refuses,
               and no other check in the platform can see it. */
            $out[] = $fact;
        }

        return $out;
    }

    /**
     * Does this text state that value, however it is written?
     *
     * Compared on the digits where the value carries any, so an amount the
     * platform holds as "7,050,000" is recognised in a sentence an officer
     * typed as "7050000 Frw" or "7.050.000". A caution that fires because
     * of a comma is a caution that gets ignored.
     *
     * Values with no digits in them - a name, a reference - are compared
     * as they stand.
     */
    private static function saysTheSame(string $text, string $value): bool
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if ($digits === '') {
            return str_contains($text, $value);
        }

        return str_contains(preg_replace('/\D+/', '', $text) ?? '', $digits);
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

        /* A clause letter names clauses here and looks up what each one
           wanted; a letter with its own wording names the facts directly,
           because its paragraphs are numbered rather than named. */
        $wants = collect($body['incomplete'])
            ->flatMap(fn ($key) => $body['omitted'][$key] ?? [$key])
            ->unique()
            ->map(fn ($fact) => str_replace('_', ' ', $fact))
            ->join(', ', ' and ');

        return 'This ' . $body['letter_name'] . ' is not complete: it still needs '
            . $wants . '. ' . self::howToComplete($letter, $body);
    }

    /**
     * What the officer should actually do about it.
     *
     * This used to say "Record that against the inspection" whatever the
     * missing fact was, which for a notice of fine is advice that cannot be
     * followed: there is no field anywhere that takes a fine amount. A fine
     * is raised by ProposedFine from the faults' own sanctions, and only
     * once the Director has sealed the report - until then the letter has
     * no figures to cite and nothing an officer types will give it any.
     *
     * An officer who read the old message did the one thing it suggested:
     * filled in "the fine, in words" on the letter's own form, which is a
     * different field for a different purpose, and came back to the same
     * refusal with no idea what else to try.
     *
     * So the fine case is answered on its own terms, and in terms of the
     * step that is actually outstanding. Everything else keeps the original
     * wording, which for a permit number or a reply date is right: those are
     * recorded against the inspection, by hand.
     */
    private static function howToComplete(Document $letter, array $body): string
    {
        $byHand = 'Record that against the inspection and the letter can be printed.';

        $missing = collect($body['incomplete'])
            ->flatMap(fn ($key) => $body['omitted'][$key] ?? [$key])
            ->unique();

        /* The figures, which no officer types, and the words, which only an
           officer can. They are missing for opposite reasons and the answer
           to each is different. */
        $figures = ['fine_amount', 'fine_legal_basis', 'fine_due_date'];
        $words   = 'fine_amount_words';

        /* Anything else missing is a second, unrelated thing to fix, and a
           letter also lacking its fault number should not be told the
           report's seal is all that stands in its way. */
        if ($missing->isEmpty() || $missing->diff([...$figures, $words])->isNotEmpty()) {
            return $byHand;
        }

        $inspection = $letter->inspection;

        /* The words are the officer's own, and they go on this letter's
           form - not against the inspection, which is where the old message
           sent them. */
        $forWords = $missing->contains($words)
            ? ' The amount in words is yours to write, in the letter\'s own '
              . '"The fine, in words" box.'
            : '';

        if ($missing->intersect($figures)->isEmpty()) {
            return trim($forWords) ?: $byHand;
        }

        if ($inspection === null) {
            return $byHand;
        }

        $priced = $inspection->faults()->where('amount', '>', 0)->exists();

        /* Faults priced but no fine raised: the seal is what is outstanding.
           This is the case an officer actually hits, and the one the old
           message sent looking for a field to type in. */
        if ($priced && ! $inspection->hasSealedReport()) {
            return 'The figures are not typed in anywhere: they are raised '
                 . 'from the faults\' own sanctions when the Director seals '
                 . 'the report, and appear here the moment it is. Have the '
                 . 'report signed and then print the letter.' . $forWords;
        }

        /* Nothing priced - so no notice of fine can be raised from this
           inspection at all, and waiting for a signature will not help. */
        if (! $priced) {
            return 'No fault recorded at this inspection carries a fine, so '
                 . 'there is no amount to state. Either a fault with a '
                 . 'sanction is missing from the report, or this should be '
                 . 'an enforcement notice rather than a notice of fine.';
        }

        return $byHand . $forWords;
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
