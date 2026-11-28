<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Fault;
use App\Models\Inspection;
use App\Services\LetterBody;
use App\Services\LetterFile;
use App\Services\LetterTemplates;
use App\Services\LetterText;

/**
 * Filling the City's own letter templates.
 *
 * The form is chosen by the inspection as well as by the letter: a notice
 * to a petrol station cites the RURA regulation and a notice to a
 * wastewater plant does not, so one .docx per letter type was never
 * enough. App\Services\LetterTemplates holds the register of which
 * approved file belongs to which pairing, and where none has been
 * provided yet the download refuses in words an officer can act on
 * rather than serving another premises' wording.
 */
class LetterTemplateController extends Controller
{
    public function download(Document $letter)
    {
        /* appeal_response is kept a distinct type from 'letter' so it
           never confuses Fine::letter()/Inspection::activeLetter() - a
           query concern, not a reason to refuse it a Word export. Every
           check below already reads type-agnostically through
           LetterText/LetterBody/LetterTemplates, so widening this guard
           is the whole fix: without it, LetterController::word()'s own
           redirect here for an imported appeal response 404'd outright. */
        abort_unless(in_array($letter->type, ['letter', 'appeal_response'], true), 404);

        /* This route had no check of its own, so any signed-in user could
           download any letter - another district's, another officer's -
           by its id. Every other route onto a letter asks the policy; so
           does this one now. */
        abort_unless(auth()->user()->can('view', $letter), 403);

        /* An imported letter is the file the officer supplied. There is no
           approved form behind it to refuse about and no paragraph of it
           the platform assembled, so the checks below - which are about
           filling a form - do not apply to it. It is served as it stands. */
        if (LetterFile::isImported($letter)) {
            return $this->serve($letter);
        }

        $type = config('letters.types.' . $letter->letter_type);

        abort_if(! $type, 500,
            "The letter type \"{$letter->letter_type}\" is not defined in config/letters.php.");

        $letter->loadMissing('inspection.entity');

        /* The refusal says which inspection type and which letter, and what
           would have to happen for it to work - an officer halfway through
           an enforcement action needs to know who to ask, not that
           something is missing. */
        if (! LetterText::isEdited($letter) && ($refusal = LetterTemplates::refusalFor($letter))) {
            abort(422, $refusal);
        }

        /* A letter whose defining paragraph had to be left out - a notice of
           fine with no fine recorded against the inspection - is not that
           letter yet. The approved .docx has no way to omit a paragraph, so
           it would print the gap the screen was careful to avoid, and the
           printed letter would stop matching the one that was read and
           approved. */
        if ($incomplete = LetterBody::incompleteReason($letter)) {
            abort(422, $incomplete);
        }

        return $this->serve($letter);
    }

    /**
     * The letter's own file, written if it is not there or has gone stale.
     *
     * The filling itself moved to App\Services\LetterFile, because the
     * file is now kept rather than built and thrown away on each
     * download: an officer can open it, and an imported one can take its
     * place. What the form supplies and what the letter supplies has not
     * changed - the stationery is the unit's, the wording is the letter's,
     * and it is the same assembly the screen shows and a reviewer
     * approves.
     */
    private function serve(Document $letter)
    {
        try {
            $path = LetterFile::ensure($letter);
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->download(
            $path,
            LetterFile::downloadName($letter),
            ['Content-Type' => LetterFile::mimeFor($letter)]
        );
    }

    /**
     * Whether this letter can be exported for this inspection type.
     *
     * $typeCode is the inspection type code. Omitted, the question is only
     * whether any inspection type has an approved form for this letter -
     * which is what the drafting form asks before an inspection is known.
     */
    public static function isExportable(string $letterType, ?string $typeCode = null): bool
    {
        if ($typeCode !== null) {
            return LetterTemplates::has($typeCode, $letterType);
        }

        foreach (array_keys(config('letters.templates', [])) as $code) {
            if (LetterTemplates::has($code, $letterType)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a letter is templated — meaning it is shown, reviewed, and
     * exported entirely from fields() below, and content_html (a leftover
     * from the old free editor, or genuinely imported correspondence) is
     * never consulted for it, however it may be populated on the record.
     *
     * Before this, a letter that had ever been opened in the general
     * editor carried a frozen content_html snapshot, and the review and
     * show screens would silently prefer that snapshot over the live
     * template — so a letter could look different on screen from what it
     * actually exported as, with no visible reason why. A templated
     * letter now always renders from fields(), full stop; content_html
     * is read only for letters with no approved template at all.
     */
    public static function isTemplated(Document $letter): bool
    {
        return $letter->type === 'letter' && LetterTemplates::hasFor($letter);
    }

    /**
     * The letter's live content, computed once, used everywhere a
     * templated letter is shown, reviewed, or exported.
     */
    public static function fields(Document $letter): array
    {
        $inspection = $letter->inspection;
        $entity     = $inspection?->entity;
        $cfg        = config('letters');

        $signature = $letter->signatures->firstWhere('stage', 'director')
                  ?? $letter->signatures->last();

        $fine = $letter->letter_type === 'fine'
            ? $letter->inspection?->fines()->latest()->first()
            : null;

        return [
            'ref'        => $letter->reference_number ?: str_repeat('.', 20),
            'year'       => ($letter->issued_at ?? $letter->created_at ?? now())->format('y'),
            'date'       => $letter->issued_at?->format('d/m/Y') ?: str_repeat('.', 14),

            'owner'      => $entity?->owner ?: '…………',
            'tel'        => $entity?->telephone ?: '…………',

            /* The salutation the drafting form actually offers — male,
               female, or company — mapped to its printed Kinyarwanda
               line. Previously the approved template had no marker for
               this at all: it always printed "Bwana;" regardless of what
               was chosen, because the field was never wired to the
               document. */
            'salutation' => data_get($cfg, 'salutation.' . ($letter->salutation ?? 'company'), 'Bwana/Madamu'),

            'subject'    => $letter->subject ?: data_get($cfg, "types.{$letter->letter_type}.subject", ''),

            'insp_date'  => $inspection?->inspection_date?->format('d/m/Y') ?: '../.../202.',
            /* Named with its unit where one is recorded. A UPI
               identifies a parcel, not a building, and one parcel may
               carry several buildings in separate occupancy - each
               served its own notice. Two notices citing the same parcel
               and the same name could not be told apart by the owner
               who received one, nor in the file afterwards. */
            'premises'   => $entity?->fullName() ?: '—',
            'sector'     => $entity?->sector ?: '……...',
            'upi'        => $entity?->upi ?: '—',
            'district'   => $entity?->district ?: '……...',
            /* An ongoing-construction letter locates the works down to
               the cell and the village, as the unit's template does. */
            'cell'       => $entity?->cell ?: '……...',
            'village'    => $entity?->village ?: '……...',

            'deadline'   => (string) ($letter->deadline_days
                ?: data_get($cfg, "types.{$letter->letter_type}.deadline", 30)),

            'signatory'  => $signature->signer_name
                ?? data_get($cfg, 'signatory.title', 'Chief Inspector'),

            'fine_amount'      => $fine ? number_format((float) $fine->amount, 0) : '',
            'fine_legal_basis' => $fine?->legal_basis ?: '',
            'fine_due_date'    => $fine?->due_date?->format('d/m/Y') ?: '',

            /* The amount in words, which the unit's building fine notice
               prints beside the figures as a legal instrument does. The
               officer writes it: rendering a number into Kinyarwanda is a
               question of grammar, and a platform that gets it slightly
               wrong mis-states a sum on a signed notice nobody would think
               to check. See the migration that records it. */
            'fine_amount_words' => $letter->fine_amount_words ?: '',

            /* The permit the works are carried out under.

               Dotted rather than empty where it is not recorded, as the
               reference, the date and every other locator in this letter
               already are. A paragraph resting on an empty fact is dropped
               whole - and this is the paragraph of the construction fine
               notice that identifies the works at all, citing the permit,
               the inspection report, the UPI, the district, the sector and
               the cell. Losing all six because the permit number had not
               been typed in left the letter with no statement of what it
               was about, which is worse than a line of dots an officer can
               see and fill in. */
            'permit_number' => $inspection?->permit_number ?: str_repeat('.', 14),
            'permit_date'   => $inspection?->permit_issued_on?->format('d/m/Y')
                                ?: '../.../202.',

            /* The faults, by number and by name, apart.

               A clause cites them as one run of text - ":faults" gives
               "9: Kubaka nta rwiyemezamirimo no 14: Kutubahiriza". The
               unit's own forms set them out in two places in the sentence
               - "ikosa no ${fault_number}: ${fault_name}" - so they are
               offered apart as well as together. An inspection may carry
               several of each; the letter names what was found rather than
               the one the sentence was written for. */
            'fault_number' => static::faultsOf($inspection, 'code'),

            /* English, at the unit's instruction - with the fault
               schedule's own Kinyarwanda title alongside it in brackets
               where the schedule has one, so a reader who works in
               Kinyarwanda is not left with only the Code's English
               term. */
            'fault_name' => static::faultsOf($inspection, 'name'),

            /* ${fault_detail} is the inspector's own typed observation
               from the visit (Inspection::observations) - what was
               actually seen on site, not a second mention of the
               fault's name. Falling back to the faults found where
               nothing was typed, since this sits in the same sentence
               as the permit and the site's location and that sentence
               must still print. */
            'fault_detail' => trim((string) $inspection?->observations)
                ?: static::faultsOf($inspection, 'name'),

            /* The category the building falls in, which decides the scale
               of the penalty the schedule sets. */
            'building_category' => $inspection?->building_category ?: '',

            /* Always the inspector's own recommendations, written during
               the visit — never a list of failed checklist items, and
               never content_html. One letter, one source. */
            'recommendations' => static::recommendationLines($inspection),
        ];
    }

    /**
     * The faults recorded, by number or by name.
     *
     * Joined the way the letter reads them - "9 no 14" - rather than as a
     * list, because they are being put into the middle of a Kinyarwanda
     * sentence the unit wrote.
     *
     * Named in English, at the unit's instruction, with the schedule's own
     * Kinyarwanda title alongside it in brackets where one is recorded -
     * "No building contractor (Kubaka nta rwiyemezamirimo)" - because a
     * fault is a legal classification out of the Building Code and the
     * unit cites it by the name the Code gives it first, but a reader
     * working in Kinyarwanda should not be left with only the English
     * term. Whatever this prints is still the officer's own text to
     * correct on screen before the letter is sent, same as any other
     * paragraph.
     */
    private static function faultsOf(?Inspection $inspection, string $part): string
    {
        $faults = $inspection?->faults;

        if (blank($faults)) {
            return '';
        }

        return $faults
            ->map(fn ($f) => match ($part) {
                'code' => trim((string) $f->fault?->code),
                default => static::faultName($f->fault),
            })
            ->filter()
            ->join(', ', ' no ');
    }

    /** A fault's English name, with its Kinyarwanda title in brackets where the schedule has one. */
    private static function faultName(?Fault $fault): string
    {
        $name = trim((string) $fault?->title);
        $rw   = trim((string) $fault?->title_rw);

        if ($name === '') {
            return '';
        }

        return ($rw === '' || $rw === $name) ? $name : "{$name} ({$rw})";
    }

    private static function recommendationLines(?Inspection $inspection): array
    {
        $text = trim((string) $inspection?->recommendations);

        if ($text === '') {
            return ['Nta byifuzo byanditswe muri ubu bugenzuzi.'];
        }

        $lines = preg_split('/\r\n|\r|\n/', $text);

        return array_values(array_filter(array_map('trim', $lines), fn ($l) => $l !== ''));
    }

}