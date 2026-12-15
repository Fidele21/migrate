<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\DocumentTransition;
use App\Models\User;
use App\Services\CertificateSigner;
use App\Services\LetterNeededNotifier;
use App\Services\ProposedFine;
use App\Services\ReportRenderer;
use App\Services\ReportReturnedNotifier;
use App\Services\ReportSealer;
use App\Services\SignatureNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signing a report, and removing one that should not exist.
 *
 * The officers who attended sign first. The Director of Inspection signs
 * last, and only once every one of them has — certifying findings the
 * officers have not yet stood behind would make the signature
 * meaningless.
 *
 * The Director's signature seals the report: a hash of its content is
 * stored, editing stops, and the only remaining actions are download and
 * transmission. The document transmitted is therefore demonstrably the
 * document that was signed.
 *
 * And it is given on two documents at once. Where the inspection was not
 * found compliant, the letter that states what the owner must do has to
 * have reached the Director before the report can seal - so the findings
 * and the requirement raised on them are adopted together, rather than
 * the letter being written days later against a report already closed.
 *
 * Unless there is nobody to require anything of. A compliant finding
 * owes no letter, and neither does a desk review, whatever it decided:
 * it reads an application, so there is no premises to serve and no
 * corrective action to demand. Both exceptions are reached through
 * Inspection::sealRefusal(), which is the one place this rule lives.
 *
 * A desk review's report is the one exception to "the Director's
 * signature seals it," above. There, the Director's signature verifies
 * rather than seals, and a third signature - the Senior Inspector's -
 * stands above it and is what actually seals the report. The Senior
 * Inspector rather than the Chief Inspector: this office already
 * verifies at the CoK office and already decides a review sent back
 * for one, and the seal follows the same hand. See
 * Document::isDeskReviewReport() and ::sealingStages(), and
 * Document::deskReviewSignatureOwedBy(), which is this chain's own
 * answer to "whose turn is it", kept apart from the two-stage rule
 * every other report answers to.
 *
 * And there is a way back off the chain, short of the seal: any report
 * awaiting signature can be returned to the team to be corrected, with
 * a reason, by an officer who conducted the inspection or by an office
 * that signs its report. The signatures already given are set aside -
 * they cover content about to change - and the report becomes editable
 * again. See returnForCorrection() below, and Document::returnableBy().
 */
class ReportSignatureController extends Controller
{
    /* The stage names are Document's, so this class and the document it
       writes to cannot disagree about what a signature is called. */
    public const INSPECTOR = Document::STAGE_INSPECTOR;
    public const DIRECTOR  = Document::STAGE_DIRECTOR;
    public const BOTH      = Document::STAGE_BOTH;

    /** The seal on a desk review's report, above the Director's own. */
    public const SENIOR = Document::STAGE_SENIOR;

    /* ==============================================================
       Open for signature
       ============================================================== */
    public function open(Document $report)
    {
        abort_unless($report->type === 'report', 404);

        $inspection = $report->inspection;

        abort_unless($inspection && $inspection->conductedBy(auth()->user()), 403,
            'Only an officer who attended may submit this report for signature.');

        abort_if($report->sealed_at, 422, 'This report has already been sealed.');

        abort_if($inspection->status !== 'completed', 422,
            'Complete the inspection before submitting its report.');

        $report->forceFill([
            'signature_stage'      => 'pending_signatures',
            'signatures_opened_at' => now(),
        ])->save();

        $this->note($report, 'opened_for_signature',
            'Report opened for signature by the inspection team.');

        return back()->with('status', 'The report is open for signature. '
            . ($inspection->type_code === 'desk_review'
                ? 'Each officer who attended must sign, then the Director of Inspection to verify it, '
                  . 'then the Senior Inspector to seal it.'
                : 'Each officer who attended must sign, then the Director.'));
    }

    /* ==============================================================
       Sign
       ============================================================== */
    public function sign(Request $request, Document $report)
    {
        abort_unless($report->type === 'report', 404);
        abort_if($report->sealed_at, 422, 'This report has already been sealed.');

        abort_unless($report->signature_stage === 'pending_signatures', 422,
            'This report has not been opened for signature.');

        $user  = auth()->user();
        $stage = $this->stageFor($report, $user);

        if (! $stage) {
            abort($this->refusalStatus($report, $user), $this->refusal($report, $user));
        }

        /* No report is sealed without the letter that answers it. Asked
           before the password is, so a Director is told what is
           outstanding rather than refused after opening their
           certificate - and asked of the inspection, which the signing
           screen asks too, so the button and the rule agree. A compliant
           finding owes no letter, and nor does a desk review; both pass
           straight through. See Inspection::sealRefusal(). */
        if ($this->seals($report, $stage) && ($refusal = $report->inspection?->sealRefusal())) {
            abort(422, $refusal);
        }

        abort_unless($user->signature_path, 422,
            'Register your signature under My Account before signing.');

        /* Checked here as well as inside the signer, so an officer is told
           what is missing before they are asked for a password they cannot
           use. The signer refuses independently - this is the courteous
           version of the same rule, not the rule itself. */
        abort_unless($user->canSignWithCertificate(), 422,
            'You need a digital certificate to sign. Register yours under My Account. '
            . 'A signature must be something the person receiving the document can verify, '
            . 'and an account password is not.');

        $validated = $request->validate([
            'remark'   => ['nullable', 'string', 'max:500'],
            /* A signature must be an act, not a click. Asking for the
               password here means a signature cannot be produced by
               somebody who merely found the screen unlocked. */
            'password' => ['required', 'string'],
        ], [
            'password.required' => 'Enter your password to sign.',
        ]);

        $seal = $this->sealFor($report, $user, $request->input('password'));

        DB::transaction(function () use ($report, $user, $stage, $validated, $request, $seal) {
            DocumentSignature::create([
                'document_id'         => $report->id,
                'signer_id'           => $user->id,
                'certificate_id'      => $seal['certificate_id'],
                /* Names the borrowed office as well as the officer's own,
                   where a report is being closed by somebody standing in
                   for an absent Director. A signature has to say whose
                   authority produced it, and "Inspector" alone would not:
                   an Inspector cannot approve a report. See
                   User::roleForRecord(). */
                'signer_role'         => $user->roleForRecord(match (true) {
                                            $stage === self::SENIOR        => 'report.approve.senior',
                                            in_array($stage, Document::APPROVAL_STAGES, true)
                                                                            => 'report.approve',
                                            default                        => 'document.sign.inspector',
                                         }),
                'signer_name'         => $user->name,
                'stage'               => $stage,
                'remark'              => $validated['remark'] ?? null,
                'content_hash'        => $report->computeHash(),
                'signature_method'    => $seal['method'],
                'signature_path'      => $user->signature_path,
                'signature_value'     => $seal['value'],
                'signature_algorithm' => $seal['algorithm'],
                'ip_address'          => $request->ip(),
                'signed_at'           => now(),
            ]);

            $acting = $user->actingOffice()
                ? ', standing in for the ' . $user->actingOffice()
                : '';

            $this->note($report, 'signed', match ($stage) {
                self::BOTH => 'Signature by ' . $user->name . $acting
                    . ', as Director of Inspection and as a member of the inspection team.',
                self::DIRECTOR => 'Director signature by ' . $user->name . $acting . '.',
                /* Verification, on a desk review's report - not the seal.
                   See self::SENIOR below for the signature that is. */
                self::SENIOR   => 'Senior Inspector signature by ' . $user->name . $acting . '.',
                default        => 'Inspector signature by ' . $user->name . '.',
            });

            /* The Director's signature closes the report - whether given
               as the approval alone, or as the one signature of an officer
               who was also on the visit. A desk review's report is the one
               exception: there, this is the Senior Inspector's signature
               alone - see Document::sealingStages(). */
            if ($this->seals($report, $stage)) {
                $frozen = [];

                /* Freeze the document itself, and sign those bytes.
                   Inside this transaction on purpose: a report must never be
                   marked sealed without its file, and a file must never be
                   left behind by a signature that rolled back. */
                if ($report->inspection) {
                    $frozen = app(ReportSealer::class)->seal(
                        $report, $user, $request->input('password')
                    );
                }

                $report->forceFill($frozen + [
                    'signature_stage' => 'signed',
                    'status'          => Document::APPROVED,
                    'sealed_at'       => now(),
                    'sealed_hash'     => $report->computeHash(),
                    'approved_at'     => now(),
                ])->save();

                $this->note($report, 'sealed',
                    'Report sealed. The document was frozen and signed over its own bytes'
                    . ($frozen['sealed_signature'] ?? null
                        ? ', and can be verified by anyone against the certificate.'
                        : '. No certificate was registered, so only its hash is published.'));

                /* And the fine the faults carry becomes a proposal.
                   A completed inspection is one officer's account of what
                   they saw; this report is the City's, and the sanction
                   follows it. Nothing is owed until the Secretary confirms
                   the proposal against the letter that issued. */
                if ($report->inspection) {
                    app(ProposedFine::class)->sync($report->inspection->fresh());
                }
            }
        });

        /* Told after the transaction, never inside it: a mail server that is
           slow or down must not roll back a signature that was properly
           given. */
        if ($this->seals($report, $stage)) {
            return back()->with('status',
                'Report signed and sealed. It can be downloaded and transmitted, but not altered.');
        }

        $report->refresh();

        $outstanding = $this->outstandingAccounts($report);
        $inspection  = $report->inspection;

        /* The team has finished and a letter is still owed. The Director
           is not told yet, because they cannot seal until the letter
           reaches them - and a message somebody cannot act on teaches
           them to ignore the next one. The officers who were there are
           told instead: writing the letter is now theirs to do. */
        $askedLetter = $outstanding->isEmpty()
            && $inspection
            && $inspection->letterIsRequired()
            && ! $inspection->letterHasReachedDirector();

        $told = $askedLetter
            ? app(LetterNeededNotifier::class)->notify($report)
            : app(SignatureNotifier::class)->afterSigning(
                $report, $user, $outstanding, $this->approvers($report)
            );

        return back()->with('status', 'Your signature has been recorded.'
            . ($askedLetter
                ? ' Every officer has now signed, so the letter this report must travel with'
                  . ' can be drafted.'
                : '')
            . ($told > 0
                ? ' ' . $told . ' ' . \Illuminate\Support\Str::plural('officer', $told)
                  . ' ' . ($told === 1 ? 'has' : 'have') . ' been '
                  . ($askedLetter ? 'told.' : 'asked to sign.')
                : ''));
    }

    /* ==============================================================
       Send it back to be corrected
       ============================================================== */

    /**
     * Return a report that is waiting to be sealed.
     *
     * Opening a report for signature stops the editing, and has to:
     * a signature that does not fix the content is not a signature. But
     * that left no way out of the chain except the seal itself, so an
     * officer who spotted a wrong UPI, a missing photograph or a figure
     * typed twice could only seal findings known to be wrong - deleting
     * the report being refused, correctly, the moment anybody has
     * signed. This is the way back: the report returns to the team, the
     * reason travels with it, and it can be corrected and submitted
     * again.
     *
     * Two things make it a return rather than a reset.
     *
     * A reason is required. The team has to know what to correct, and a
     * report pulled back without one is indistinguishable from a report
     * pulled back by accident. It is kept on the report, so the screen
     * they come back to says it, and in the transition log, which is
     * the record of every return this report has had.
     *
     * And the signatures already given are voided rather than deleted.
     * Each covers a hash of content that is about to change, so none of
     * them can stand - but each was given, and the record should show
     * that it was given and set aside rather than show nothing. Once
     * voided they are read past everywhere: the report asks every
     * officer for their signature again, which is the point. See
     * Document::signatures() and ::allSignatures().
     *
     * The letter is left exactly where it stands. A report going back
     * for a corrected photograph says nothing about the letter raised
     * on its findings, and the letter has its own way back if it needs
     * one - LetterWorkflowController::returnForRevision(). Where the
     * correction does change what the owner must do, the letter can be
     * returned on its own terms, by somebody who has read it.
     */
    public function returnForCorrection(Request $request, Document $report)
    {
        abort_unless($report->type === 'report', 404);

        abort_if($report->sealed_at, 422,
            'This report is sealed. It is part of the record and cannot be sent back.');

        abort_unless($report->signature_stage === 'pending_signatures', 422,
            'This report is not awaiting signature, so there is nothing to send back. '
            . 'It is with the inspection team and can be edited.');

        $user = auth()->user();

        abort_unless($report->returnableBy($user), 403,
            'Only an officer who conducted this inspection, or an office that signs its '
            . 'report, may send it back for correction.');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'reason.required' => 'Say what has to be corrected before sending the report back.',
            'reason.min'      => 'Please give the team enough detail to act on.',
        ]);

        /* Read before the signatures are voided, because that is what
           makes them outstanding again - and these are the officers who
           have to be told their signature was set aside. */
        $hadSigned = $report->signatures()->with('signer')->get()
            ->pluck('signer')->filter()->unique('id')->values();

        DB::transaction(function () use ($report, $user, $validated, $hadSigned) {
            /* Addressed through the table rather than the relation: that
               one is ordered and filtered for reading, and an update
               wants neither. A report with nothing signed updates
               nothing, which is the correct no-op. */
            DocumentSignature::where('document_id', $report->id)
                ->whereNull('voided_at')
                ->update(['voided_at' => now(), 'voided_by' => $user->id]);

            $report->forceFill([
                'signature_stage'      => null,
                'signatures_opened_at' => null,
                'returned_at'          => now(),
                'returned_by'          => $user->id,
                'returned_reason'      => $validated['reason'],
            ])->save();

            $this->note($report, 'returned_for_correction',
                'Report returned to the inspection team by ' . $user->name
                . ($user->actingOffice() ? ', standing in for the ' . $user->actingOffice() : '')
                . '. Reason: ' . $validated['reason']
                . ($hadSigned->isNotEmpty()
                    ? ' Signatures set aside: ' . $hadSigned->pluck('name')->implode(', ') . '.'
                    : ''));
        });

        /* Told after the transaction, for the same reason a signature's
           notice is: a mail server that is down must not undo a return
           that was properly made. */
        $told = app(ReportReturnedNotifier::class)->notify(
            $report->fresh(), $user, $validated['reason'],
            $this->toCorrect($report, $hadSigned, $user)
        );

        return back()->with('status',
            'The report has been sent back to the inspection team for correction. '
            . 'It can be edited again, and has to be submitted for signature afresh.'
            . ($hadSigned->isNotEmpty()
                ? ' ' . $hadSigned->count() . ' '
                  . Str::plural('signature', $hadSigned->count())
                  . ' already given ' . ($hadSigned->count() === 1 ? 'was' : 'were')
                  . ' set aside and must be given again.'
                : '')
            . ($told > 0
                ? ' ' . $told . ' ' . Str::plural('officer', $told) . ' '
                  . ($told === 1 ? 'has' : 'have') . ' been told.'
                : ''));
    }

    /**
     * Who has to hear that the report came back.
     *
     * The officers who conducted the visit, because correcting it is
     * theirs to do, and anybody whose signature was just set aside,
     * because they are being asked for it a second time and are owed
     * the reason. Not whoever sent it back: they know.
     *
     * @param  \Illuminate\Support\Collection<int, User>  $hadSigned
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function toCorrect(Document $report, $hadSigned, User $excluding): \Illuminate\Support\Collection
    {
        $inspection = $report->inspection;

        $ids = $inspection
            ? $inspection->team()->whereNotNull('user_id')->pluck('user_id')
            : collect();

        /* A record made before the team became a list of accounts still
           has an officer who recorded it - the same fallback the
           outstanding-signature rule uses. */
        if ($ids->isEmpty() && $inspection?->inspector_id) {
            $ids = collect([$inspection->inspector_id]);
        }

        return User::whereIn('id', $ids->merge($hadSigned->pluck('id'))->unique())
            ->where('id', '!=', $excluding->id)
            ->orderBy('name')
            ->get();
    }

    /**
     * The signature parts for this signing act.
     *
     * The hash is what gets signed, so a signature can be checked later
     * without keeping a copy of the document as it stood.
     *
     * @return array{certificate_id: ?int, method: string, value: ?string, algorithm: ?string}
     */
    private function sealFor(Document $report, User $user, string $password): array
    {
        return app(CertificateSigner::class)->seal($user, $password, $report->computeHash());
    }

    /* ==============================================================
       Delete a report that should not exist
       ============================================================== */
    public function destroy(Request $request, Document $report)
    {
        abort_unless($report->type === 'report', 404);

        abort_if($report->sealed_at, 422,
            'A sealed report cannot be deleted. It is part of the record.');

        /* Every signature ever given, voided ones included. A report
           sent back for correction is unsigned for the purpose of
           asking who must sign it next, and will never again be
           unsigned for the purpose of deleting it: somebody put their
           name to these findings, and that is the point of no return. */
        abort_if($report->allSignatures()->exists(), 422,
            'This report already carries a signature. Ask the Chief Inspector if it must be withdrawn.');

        $user       = auth()->user();
        $inspection = $report->inspection;

        $mayDelete = $report->created_by === $user->id
            || ($inspection && $inspection->conductedBy($user))
            || $user->can('document.approve');

        abort_unless($mayDelete, 403,
            'Only an officer who attended, or the Chief Inspector, may delete this report.');

        $request->validate([
            'confirm' => ['required', 'in:DELETE'],
            'reason'  => ['required', 'string', 'min:5', 'max:300'],
        ], [
            'confirm.in' => 'Type DELETE to confirm.',
            'reason.min' => 'Give a short reason, so the deletion is accounted for.',
        ]);

        $title = $report->title;

        /* The transition is written before the document goes, so the
           record shows something was created and removed rather than
           silently leaving a gap. */
        $this->note($report, 'deleted',
            'Report deleted by ' . $user->name . '. Reason: ' . $request->input('reason'));

        DB::transaction(function () use ($report) {
            if (method_exists($report, 'assets')) {
                $report->assets()->delete();
            }
            $report->forceDelete();
        });

        return redirect()
            ->route('inspection.show', $inspection?->id ?? 0)
            ->with('status', 'Deleted: ' . $title);
    }

    /* ==============================================================
       Helpers
       ============================================================== */

    /**
     * Which signature, if any, this person owes on this report.
     *
     * Deferred to the document, so this screen and the inbox that offers it
     * cannot answer differently. Both questions are asked there rather than
     * one before the other: testing for the team first meant a Director who
     * had been on the visit was only ever offered the team's signature, so
     * the approval could not be given by them - or, in a district with one
     * Director, by anybody at all.
     */
    private function stageFor(Document $report, User $user): ?string
    {
        return $report->signatureOwedBy($user);
    }

    /**
     * Why this person has no signature to give, in words they can act on.
     *
     * "You are not among those who must sign this report" is wrong for a
     * Director whose team has not finished: they are among them, it is
     * simply not their turn - and naming who is still outstanding is the
     * one thing that tells them when it will be.
     */
    private function refusal(Document $report, User $user): string
    {
        if ($report->signatures()->where('signer_id', $user->id)
                ->where('stage', self::SENIOR)->exists()) {
            return 'You have already sealed this report.';
        }

        if ($report->signatures()->where('signer_id', $user->id)
                ->whereIn('stage', Document::APPROVAL_STAGES)->exists()) {
            return $report->isDeskReviewReport()
                ? 'You have already verified this report.'
                : 'You have already approved this report.';
        }

        if ($user->can('report.approve') && $user->coversDistrict($report->district_id)) {
            $outstanding = $this->outstandingOfficers($report, $user);

            if ($outstanding->isNotEmpty()) {
                return ($report->isDeskReviewReport()
                        ? 'The Director verifies last. '
                        : 'The Director signs last. ')
                    . 'Still to sign: ' . $outstanding->implode(', ') . '.';
            }
        }

        /* The Senior Inspector's own turn, on a desk review's report -
           asked after the Director's, since a Senior Inspector who also
           happens to cover the district as an acting Director is told
           about that outstanding signature first. */
        if ($report->isDeskReviewReport() && $user->can('report.approve.senior')) {
            if (! $report->signatures()->whereIn('stage', Document::APPROVAL_STAGES)->exists()) {
                return 'The Director of Inspection verifies this report before the Senior Inspector seals it.';
            }
        }

        if ($report->signatures()->where('signer_id', $user->id)->exists()) {
            return 'You have already given your signature on this report.';
        }

        return 'You are not among those who must sign this report.';
    }

    /**
     * 422 where the officer is entitled but it is not yet their turn, 403
     * where the report is not theirs to sign at all.
     */
    private function refusalStatus(Document $report, User $user): int
    {
        $entitled = $report->inspection?->conductedBy($user)
            || ($user->can('report.approve') && $user->coversDistrict($report->district_id))
            || ($report->isDeskReviewReport() && $user->can('report.approve.senior'));

        return $entitled ? 422 : 403;
    }

    /** Does a signature at this stage close this report? */
    private function seals(Document $report, string $stage): bool
    {
        return in_array($stage, $report->sealingStages(), true);
    }

    /** Names of officers on the team who have not yet signed. */
    private function outstandingOfficers(Document $report, ?User $excluding = null)
    {
        return $this->outstandingAccounts($report, $excluding)->pluck('name');
    }

    /**
     * The accounts of officers on the visit who have not yet signed.
     *
     * Who they are is the document's own question - see
     * Document::outstandingSignerIds(), which the letter rule asks too.
     * Kept here only as the accounts themselves, in a fixed order,
     * because that is what this screen and the notifier want.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function outstandingAccounts(Document $report, ?User $excluding = null): \Illuminate\Support\Collection
    {
        $ids = $report->outstandingSignerIds($excluding);

        return $ids->isEmpty()
            ? collect()
            : User::whereIn('id', $ids)->orderBy('name')->get();
    }

    /**
     * Those who may approve this report once the officers have signed.
     *
     * On a desk review's report, once the Director has already verified
     * it, what is next outstanding is the Senior Inspector's seal rather
     * than another district Director's - see Document::sealingStages().
     */
    private function approvers(Document $report): \Illuminate\Support\Collection
    {
        if ($report->isDeskReviewReport()
            && $report->signatures()->whereIn('stage', Document::APPROVAL_STAGES)->exists()) {
            return User::where('is_active', true)
                ->get()
                ->filter(fn (User $u) => $u->can('report.approve.senior'))
                ->values();
        }

        return User::where('is_active', true)
            ->get()
            ->filter(fn (User $u) => $u->can('report.approve')
                                     && $u->coversDistrict($report->district_id))
            ->values();
    }

    /**
     * Record a movement.
     *
     * The table has no action column, so the action is carried at the
     * head of the comment. Transitions are insert-only: what happened is
     * recorded once and never revised.
     */
    private function note(Document $report, string $action, string $detail): void
    {
        DocumentTransition::create([
            'document_id' => $report->id,
            'actor_id'    => auth()->id(),
            'actor_role'  => auth()->user()->position
                                ?: auth()->user()->roles->pluck('name')->first(),
            'from_status' => $report->getOriginal('status'),
            'to_status'   => $report->status,
            'comment'     => Str::headline($action) . ' — ' . $detail,
            'ip_address'  => request()->ip(),
        ]);
    }
}