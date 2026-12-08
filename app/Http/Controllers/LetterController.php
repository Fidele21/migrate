<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Inspection;
use App\Services\LetterFile;
use App\Services\LetterTemplates;
use App\Services\LetterText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Enforcement correspondence.
 *
 * A letter is drafted from a completed inspection, carries the findings
 * forward as the requirements to be corrected, and then travels the
 * approval chain: Director, Senior Inspector, Chief Inspector. Only the
 * Chief signs. The Secretary then assigns the reference number, prints,
 * stamps, uploads the scan and dispatches it to the owner.
 */
class LetterController extends Controller
{
    /** Draft a letter from an inspection. */
    public function create(Inspection $inspection)
    {
        $this->assertMayDraft($inspection);

        $inspection->load(['entity.upis', 'answers.item', 'template']);

        $failed = $inspection->answers->where('status', 'no')
            ->map(fn ($a) => $a->item?->label)->filter()->values();

        return view('letter.form', $this->formData($inspection, null, $failed, route('letter.store', $inspection)));
    }

    public function store(Request $request, Inspection $inspection)
    {
        $this->assertMayDraft($inspection);

        $data = $this->validated($request);

        $letter = DB::transaction(function () use ($data, $inspection) {
            return Document::create([
                'type'            => 'letter',
                'letter_type'     => $data['letter_type'],
                'inspection_id'   => $inspection->id,
                'status'          => Document::DRAFT,
                'district_id'     => $inspection->district_id,
                'title'           => $inspection->entity->name,
                'subject'         => $data['subject'],
                'salutation'      => $data['salutation'],
                'deadline_days'   => $data['deadline_days'] ?? null,
                'deadline_date'   => isset($data['deadline_days'])
                                        ? now()->addDays((int) $data['deadline_days'])->toDateString()
                                        : null,
                'prior_reference' => $data['prior_reference'] ?? null,
                'prior_date'      => $data['prior_date'] ?? null,
                'reply_date'      => $data['reply_date'] ?? null,
                'fine_amount_words' => $data['fine_amount_words'] ?? null,
                'created_by'      => auth()->id(),
                'current_holder_id' => auth()->id(),
            ]);
        });

        return redirect()->route('letter.show', $letter)
            ->with('status', 'Letter drafted for ' . $inspection->entity->name . '.');
    }

    /**
     * Who may start a letter from this inspection, and when.
     *
     * Three rules, asked in one place because create() and store() were
     * asking two of them separately and could have drifted apart.
     *
     * The inspection must be completed, and not found compliant - a
     * compliant finding requires nothing of the owner, so there is no
     * letter to draft and its report seals alone.
     *
     * Its report must carry the signatures of the officers who conducted
     * the visit. It used to have to be sealed, which put the Director's
     * signature before the letter and so made every letter wait on it;
     * the letter is now written on the team's own signatures and goes to
     * the Director alongside the report, which cannot seal without it.
     *
     * The officers who conducted it may write it - which is the ordinary
     * case - and so may the Director of Inspection for their district.
     * The Director could not before: they hold the right to draft but
     * were refused for not having been on the visit, so a letter nobody
     * on the team got round to writing could not be written at all.
     *
     * And no second letter stands against the same inspection. What was
     * served was served, and a letter still being drafted or reviewed is
     * still the one answer this inspection has; the next step in an
     * enforcement ladder rests on the next visit, which is its own
     * inspection with its own findings. Before this, a second letter could
     * be raised alongside the first and would have gone out citing the
     * same visit twice. Discarding the one in the way - open to the
     * drafting officer while it is still a draft, or has been returned to
     * them - clears this and lets a fresh one be started.
     */
    private function assertMayDraft(Inspection $inspection): void
    {
        $user = auth()->user();

        /* The rule itself lives on the model, because the inspection page
           has to ask the same question to decide whether to offer the
           button at all - and when the two were written separately the
           button was stricter than the check behind it. */
        if ($inspection->letterMayBeDraftedBy($user)) {
            return;
        }

        /* Refused. What follows only works out which refusal to say. */
        abort_unless($user->can('document.draft'), 403);

        abort_unless($inspection->status === Inspection::COMPLETED, 422,
            'A letter can only be drafted from a completed inspection.');

        if ($inspection->letterNeverApplies()) {
            abort(422, $inspection->type_code === 'construction'
                ? 'A substructure-stage inspection is answered by its report alone. '
                . 'Foundation work is buried and finished before superstructure begins, '
                . 'so there is nothing left for a letter to require of anyone - no letter '
                . 'is drafted from one, whatever the decision.'
                : 'A desk review is answered by its report, which states the outcome and '
                . 'what the applicant must do. No letter is drafted from one.');
        }

        /* Said as the team's own decision rather than borrowed from the
           compliant refusal below it. The premises was found short of
           what is required and telling the officer it was compliant
           would be plainly wrong - and it would hide the one thing they
           can act on, which is that the answer can be changed on the
           inspection itself. See Inspection::letterIsOptional(). */
        abort_if($inspection->letterWaived(), 422,
            'The inspection team decided this premises does not have to be written to, '
            . 'so no letter is drafted from it: the report goes to the Director of '
            . 'Inspection on the officers\' signatures alone. If a letter is needed '
            . 'after all, change that answer on the inspection first.');

        abort_if(! $inspection->letterIsRequired(), 422,
            'This inspection was found compliant, so there is nothing to require of '
            . 'the owner and no letter to write. Its report is sealed on its own.');

        abort_unless($inspection->reportSignedByTeam(), 422,
            'A letter states findings and the report is what evidences them, so every '
            . 'officer who conducted this inspection has to sign the report first. The '
            . "Director's signature is not needed to start the letter - the letter goes "
            . 'up with the report, and the report cannot be sealed without it.');

        if ($served = $inspection->servedLetter()) {
            abort(422, 'A ' . LetterTemplates::typeName((string) $served->letter_type)
                . ' for this inspection was already served'
                . ($served->dispatched_at ? ' on ' . $served->dispatched_at->format('j F Y') : '')
                . '. No further letter is drafted from an inspection that has been '
                . 'answered - a further step rests on a follow-up inspection.');
        }

        if ($active = $inspection->activeLetter()) {
            abort(422, 'A ' . LetterTemplates::typeName((string) $active->letter_type)
                . ' is already in progress for this inspection (' . Str::headline($active->status) . '). '
                . 'Discard it first if a different letter is needed.');
        }

        abort(403, 'A letter may be drafted by an officer who conducted this '
            . 'inspection, or by the Director of Inspection for its district.');
    }

    /**
     * May this letter be discarded, clearing the way for a fresh one?
     *
     * The same authority as editing it, and nothing wider: the officers
     * who conducted the inspection, while the letter is still a draft or
     * has been returned to them. Not the reviewer currently holding it -
     * their move is to act on it or return it, not to make it disappear
     * from under the inspector who wrote it.
     */
    private function assertMayDiscard(Document $letter): void
    {
        abort_unless($letter->isEditable() && auth()->user()->can('update', $letter), 403,
            'This letter may be discarded by an officer who conducted the inspection, '
            . 'while it is still a draft or has been returned to them.');
    }

    /**
     * Discard a letter that never went anywhere, freeing its inspection to
     * start a fresh one.
     */
    public function destroy(Document $letter)
    {
        $this->assertMayDiscard($letter);

        $inspectionId = $letter->inspection_id;

        $letter->delete();

        return redirect()->route('inspection.show', $inspectionId)
            ->with('status', 'Letter discarded. A new one can be drafted for this inspection.');
    }

    /**
     * Who may change the wording, and when.
     *
     * Two kinds of person, asked in one place because edit() and update()
     * were asking separately.
     *
     * The officers who conducted the inspection, while the letter is
     * theirs - a draft, or one returned to them.
     *
     * And the reviewer the letter is currently waiting on. A Director who
     * found a wrong deadline previously had one move available: send the
     * whole letter back down the chain, wait for the inspector to retype
     * one line, and wait for it to climb again - for a correction they
     * were about to sign off anyway. They may correct it where it stands
     * now. Returning it is still there, and is still the right move where
     * the fault is the inspector's to answer for.
     *
     * An approved or issued letter is nobody's to change. A signature that
     * does not fix the content is not a signature.
     */
    private function assertMayEdit(Document $letter): void
    {
        $user = auth()->user();

        if ($letter->mayBeEditedBy($user)) {
            return;
        }

        abort_unless($letter->isEditable(), 422, 'This letter can no longer be edited.');

        /* can('update', $letter) is DocumentPolicy::update()'s own answer
           to exactly this question, for every kind of letter - the
           officers who conducted the inspection for an ordinary one, and
           the district's Director of Inspection alone for an appeal's
           response, who holds this by being the document's own creator
           rather than by having conducted an inspection at all. A second,
           narrower conductedBy()-only check used to stand here as well,
           and refused the Director a letter they had every right to edit. */
        abort_unless($user->can('update', $letter), 403,
            'This letter may be changed by an officer who conducted the inspection, '
            . 'or by the reviewer it is currently with.');
    }

    public function edit(Document $letter)
    {
        $this->assertMayEdit($letter);

        $inspection = Inspection::with(['entity.upis', 'answers.item'])->find($letter->inspection_id);

        $failed = $inspection?->answers->where('status', 'no')
            ->map(fn ($a) => $a->item?->label)->filter()->values() ?? collect();

        return view('letter.form', $this->formData($inspection, $letter, $failed, route('letter.update', $letter)));
    }

    public function update(Request $request, Document $letter)
    {
        $this->assertMayEdit($letter);

        $data = $this->validated($request);

        $letter->fill([
            'letter_type'     => $data['letter_type'],
            'subject'         => $data['subject'],
            'salutation'      => $data['salutation'],
            'deadline_days'   => $data['deadline_days'] ?? null,
            'deadline_date'   => isset($data['deadline_days'])
                                    ? now()->addDays((int) $data['deadline_days'])->toDateString()
                                    : null,
            'prior_reference' => $data['prior_reference'] ?? null,
            'prior_date'      => $data['prior_date'] ?? null,
            'reply_date'      => $data['reply_date'] ?? null,
            'fine_amount_words' => $data['fine_amount_words'] ?? null,
            'letter_body'     => $this->bodyFrom($request, $letter),
        ])->save();

        return redirect()->route('letter.show', $letter)
            ->with('status', 'Letter updated. What you have read here is what will print.');
    }

    /**
     * The wording to store, or null to go on following the form.
     *
     * Submitting the form unchanged must not freeze the letter: an officer
     * who only corrected the deadline should still get the approved wording
     * if the unit revises it. So the body is stored only once it differs
     * from whatever default was shown - and "Restore the approved wording"
     * clears it again.
     */
    private function bodyFrom(Request $request, Document $letter): ?string
    {
        if ($request->input('body_action') === 'restore') {
            return null;
        }

        $submitted = trim((string) $request->input('letter_body', ''));

        if ($submitted === '') {
            return null;
        }

        $normalise = fn (string $t) => LetterText::join(LetterText::split($t));

        return $normalise($submitted) === $normalise(LetterText::startingDraft($letter))
            ? null
            : $normalise($submitted);
    }

    public function show(Document $letter)
    {
        abort_unless(auth()->user()->can('view', $letter), 403);

        $inspection = Inspection::with(['entity.upis', 'answers.item'])->find($letter->inspection_id);

        return view('letter.show', [
            'letter'     => $letter->load(['transitionLog.actor', 'signatures.signer', 'creator']),
            'inspection' => $inspection,
            'canEdit'    => $letter->isEditable() && auth()->user()->can('update', $letter),
        ]);
    }

    /**
     * Download in the unit's letter format.
     *
     * Where the inspection type has an approved .docx, that file is served:
     * it is the City's own stationery and the paper form the unit has
     * agreed. So is a file the officer imported, which is the letter as it
     * stands. Where neither applies, the letter is written out as Word
     * from the same assembly the screen shows, so an officer is never left
     * with nothing - and never handed another premises' wording instead.
     *
     * Either way the file is now held rather than rebuilt and discarded on
     * each download: App\Services\LetterFile writes it, keeps it under
     * storage/app/private/letters, and writes it again whenever the letter
     * or the form behind it changes.
     */
    public function word(Document $letter)
    {
        abort_unless(auth()->user()->can('view', $letter), 403);

        if (LetterFile::isImported($letter) || LetterTemplates::hasFor($letter)) {
            return redirect()->route('letter.docx', $letter);
        }

        /* A letter the unit has supplied no wording for is pending, and
           nothing is written in its place. The platform could fall back on
           its standard clauses - it used to - but those are a fire-safety
           enforcement notice, and serving them as a road closure order
           would put wording on City stationery, over the Chief Inspector's
           name, that nobody at the unit has approved. The refusal names
           both the letter and the inspection type.
           Unless the officer's own wording already stands on the letter:
           refusalFor() answers "is there system-assembled content to
           serve", which is simply the wrong question once a human has
           written the letter themselves - the case every appeal response
           is in from the moment it is started, since it has no approved
           form or standard clauses to fall back on at all. */
        if (! LetterText::isEdited($letter) && ($refusal = LetterTemplates::refusalFor($letter))) {
            abort(422, $refusal);
        }

        $path = LetterFile::ensure($letter);

        /* Served inline, as it always has been: this file is Word's own
           HTML rather than a .docx, and it carries the letterhead and the
           signature image that a document assembled from parts would
           lose. Word opens it as a document. */
        return response(file_get_contents($path), 200, [
            'Content-Type'        => 'application/msword; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'
                                     . LetterFile::downloadName($letter) . '"',
        ]);
    }

    /**
     * The scanned, signed copy, to whoever may view this letter.
     *
     * It used to be a public file, linked straight off the public disk:
     * no sign-in, no district, no part in the case needed to open a
     * signed letter naming a business and what it was told to do. Asked
     * the same question every other route to a letter already asks.
     */
    public function scan(Document $letter)
    {
        abort_unless(auth()->user()->can('view', $letter), 403);
        abort_unless($letter->hasScan(), 404, 'No scanned copy has been uploaded for this letter.');

        return \Illuminate\Support\Facades\Storage::disk($letter->scanDisk())->response(
            $letter->scan_path,
            basename($letter->scan_path),
            [
                /* Cached by the officer's own browser and nothing in
                   between - a shared cache holding a signed letter would
                   undo the point of serving it privately. */
                'Cache-Control' => 'private, max-age=3600, no-transform',
            ]
        );
    }

    /* ==============================================================
       A letter the unit wrote in Word
       ============================================================== */

    /**
     * Take the officer's own file as this letter.
     *
     * The approved forms cover the letters the unit writes often. They do
     * not cover every letter it has to write, and an officer who had to
     * write one outside the platform previously had nowhere to put it:
     * the letter lived in Word, on a laptop, outside the approval chain
     * and outside the registry.
     *
     * So a file may be imported, and it then is the letter - nothing
     * regenerates it and nothing overwrites it. What it does not do is
     * shorten the chain: the letter still goes to the Director, the Senior
     * Inspector and the Chief, and the reviewers are told plainly that the
     * wording in front of them is the officer's rather than the unit's
     * approved form. That is what the reason is for, and why it is asked
     * for rather than offered.
     *
     * Open to whoever may edit this letter at all - DocumentPolicy::update()
     * is the one answer to that, for every kind of letter: the officers who
     * conducted the inspection for an ordinary one, and the district's
     * Director of Inspection alone for an appeal's response, who conducted
     * no inspection and holds this by being the document's own creator
     * instead. A second, narrower check used to ask for conductedBy()
     * specifically, read as "the same authority that lets them draft and
     * edit the letter at all" - true until an appeal response's own
     * authority stopped running through the inspection team at all. */
    public function import(Request $request, Document $letter)
    {
        abort_unless($letter->isEditable(), 422, 'This letter can no longer be changed.');
        abort_unless(auth()->user()->can('update', $letter), 403);

        $data = $request->validate([
            'letter_file'   => ['required', 'file', 'mimes:' . implode(',', LetterFile::ACCEPTS), 'max:20480'],
            'import_reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'letter_file.mimes'      => 'A letter must be imported as a Word document (.docx or .doc).',
            'import_reason.required' => 'Please say why this letter is being imported rather than '
                                        . 'drafted from the approved form. The reviewers read it.',
        ]);

        LetterFile::import($letter, $request->file('letter_file'), $data['import_reason']);

        return redirect()->route('letter.show', $letter)
            ->with('status', 'Imported. This file is now the letter, and it is what '
                           . 'the reviewers will read and what will print.');
    }

    /**
     * Give the imported file up and go back to the letter the platform
     * writes - the approved form where there is one, the clauses where
     * there is not.
     */
    public function discardImport(Document $letter)
    {
        abort_unless($letter->isEditable(), 422, 'This letter can no longer be changed.');
        abort_unless(auth()->user()->can('update', $letter), 403);

        LetterFile::discard($letter);

        return redirect()->route('letter.show', $letter)
            ->with('status', 'The imported file has been given up. This letter is '
                           . 'written from the approved wording again.');
    }

    /**
     * What the drafting form needs, including which letters this
     * inspection type can actually produce.
     *
     * An officer used to be offered all six letter types for any
     * inspection, choose one, and discover at the download that no
     * approved form existed for it - after the letter had been drafted,
     * reviewed and sent up the chain. The form now says so first.
     */
    private function formData(?Inspection $inspection, ?Document $letter, $failed, string $action): array
    {
        $typeCode = $inspection?->type_code;

        return [
            'inspection'  => $inspection,
            'letter'      => $letter,
            'failed'      => $failed,
            /* appeal_response may only be created from an open
               FineAppeal (AppealResponseController), never hand-picked
               here. */
            'types'       => \Illuminate\Support\Arr::except(config('letters.types'), ['appeal_response']),
            'typeCode'    => $typeCode,
            'typeName'    => LetterTemplates::inspectionTypeName($typeCode),
            'available'   => LetterTemplates::availableFor($typeCode),
            'outstanding' => LetterTemplates::outstandingFor($typeCode),
            'action'      => $action,

            /* The wording, for the screen that edits it. Only an existing
               letter has one: the body depends on which letter it is, and
               that is chosen on this same form. */
            'bodySource'  => $letter ? LetterText::sourceOf($letter) : null,
            'bodyText'    => $letter ? LetterText::join(LetterText::rawFor($letter)) : '',
            'bodyFacts'   => $letter ? LetterText::facts($letter) : [],
            'bodyFile'    => $letter
                ? LetterTemplates::fileFor($typeCode, $letter->letter_type)
                : null,
        ];
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'letter_type'     => ['required', 'string', 'in:' . implode(',', array_keys(config('letters.types')))],
            'subject'         => ['required', 'string', 'max:255'],
            'salutation'      => ['required', 'in:male,female,company'],
            'deadline_days'   => ['nullable', 'integer', 'min:1', 'max:365'],

            /* The fine written out in words, which the unit's building fine
               notice prints beside the figures. The officer writes it: the
               platform does not render numbers into Kinyarwanda, because
               getting the grammar slightly wrong would mis-state a sum on a
               signed notice nobody would think to check. */
            'fine_amount_words' => ['nullable', 'string', 'max:255'],
            'prior_reference' => ['nullable', 'string', 'max:60'],
            'prior_date'      => ['nullable', 'date'],
            'reply_date'      => ['nullable', 'date'],
            'letter_body'     => ['nullable', 'string', 'max:40000'],
            'body_action'     => ['nullable', 'in:restore'],
        ]);
    }
}
