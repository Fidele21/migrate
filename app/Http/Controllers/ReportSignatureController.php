<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\DocumentTransition;
use App\Models\User;
use App\Services\CertificateSigner;
use App\Services\ReportRenderer;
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
 */
class ReportSignatureController extends Controller
{
    public const INSPECTOR = 'inspector';
    public const DIRECTOR  = 'director';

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

        return back()->with('status',
            'The report is open for signature. Each officer who attended must sign, then the Director.');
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

        abort_unless($stage, 403, 'You are not among those who must sign this report.');

        abort_if($report->signatures()->where('signer_id', $user->id)->exists(), 422,
            'You have already signed this report.');

        if ($stage === self::DIRECTOR) {
            $outstanding = $this->outstandingOfficers($report);

            abort_if($outstanding->isNotEmpty(), 422,
                'The Director signs last. Still to sign: ' . $outstanding->implode(', ') . '.');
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
                'signer_role'         => $user->position
                                            ?: $user->roles->pluck('name')->first(),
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

            $this->note($report, 'signed',
                ucfirst($stage) . ' signature by ' . $user->name . '.');

            /* The Director's signature closes the report. */
            if ($stage === self::DIRECTOR) {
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
            }
        });

        /* Told after the transaction, never inside it: a mail server that is
           slow or down must not roll back a signature that was properly
           given. */
        $told = 0;

        if ($stage !== self::DIRECTOR) {
            $report->refresh();

            $told = app(SignatureNotifier::class)->afterSigning(
                $report, $user, $this->outstandingAccounts($report), $this->approvers($report)
            );
        }

        return back()->with('status', $stage === self::DIRECTOR
            ? 'Report signed and sealed. It can be downloaded and transmitted, but not altered.'
            : 'Your signature has been recorded.'
              . ($told > 0
                  ? ' ' . $told . ' ' . \Illuminate\Support\Str::plural('officer', $told)
                    . ' ' . ($told === 1 ? 'has' : 'have') . ' been asked to sign.'
                  : ''));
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

        abort_if($report->signatures()->exists(), 422,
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

    /** Which signature, if any, this person owes on this report. */
    private function stageFor(Document $report, User $user): ?string
    {
        if ($report->inspection?->conductedBy($user)) {
            return self::INSPECTOR;
        }

        if ($user->can('document.verify.district')
            && $user->coversDistrict($report->district_id)) {
            return self::DIRECTOR;
        }

        return null;
    }

    /** Names of officers on the team who have not yet signed. */
    private function outstandingOfficers(Document $report)
    {
        return $this->outstandingAccounts($report)->pluck('name');
    }

    /**
     * The accounts of officers on the visit who have not yet signed.
     *
     * Resolved through the team's account link, which is why that link
     * matters: an unlinked row names somebody the platform cannot address,
     * so it can neither count them as outstanding nor ask them to sign.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function outstandingAccounts(Document $report): \Illuminate\Support\Collection
    {
        $inspection = $report->inspection;

        if (! $inspection) {
            return collect();
        }

        $signed = $report->signatures()->pluck('signer_id');

        $ids = $inspection->team()
            ->whereNotNull('user_id')
            ->whereNotIn('user_id', $signed)
            ->pluck('user_id');

        /* The lead inspector counts even where the team list forgot them. */
        if ($inspection->inspector_id && ! $signed->contains($inspection->inspector_id)) {
            $ids->push($inspection->inspector_id);
        }

        return User::whereIn('id', $ids->unique())->orderBy('name')->get();
    }

    /** Those who may approve this report once the officers have signed. */
    private function approvers(Document $report): \Illuminate\Support\Collection
    {
        return User::where('is_active', true)
            ->get()
            ->filter(fn (User $u) => $u->can('document.verify.district')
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