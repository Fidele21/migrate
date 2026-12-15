<?php

namespace App\Http\Controllers;

use App\Models\CombinedReport;
use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\DocumentTransition;
use App\Models\Inspection;
use App\Services\CertificateSigner;
use App\Services\CombinedReportPdf;
use App\Services\ReportSealer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reports covering many premises over a period.
 *
 * Two rules about authority run through this controller, and they are the
 * reason it exists separately from the single-report one:
 *
 *   an officer may draw up a combined report only where they inspected at
 *   least one of the premises in it. A report about work you had no part in
 *   is somebody else's report.
 *
 *   the Director may not seal it until every inspector whose work it covers
 *   has signed. The document speaks for all of them at once, so none should
 *   find their findings published under an approval they never gave.
 *
 * Everything else - certificate signing, the frozen PDF, the verification
 * page - is the machinery a single report already uses.
 */
class CombinedReportController extends Controller
{
    public const INSPECTOR = 'inspector';
    public const DIRECTOR  = 'director';

    public function index(Request $request)
    {
        $user = $request->user();

        return view('combined.index', [
            'reports' => CombinedReport::with(['creator', 'signatures'])
                ->withCount('inspections')
                ->latest()
                ->paginate(20),
            'user' => $user,
        ]);
    }

    /**
     * Choose what the report covers.
     *
     * The inspections offered are the ones this officer took part in: they
     * may only report on their own work, so there is no point showing them
     * anything else. Colleagues' inspections at the same premises come along
     * once a period is chosen, because the report is about premises, not
     * about who visited them - but at least one must be the officer's own.
     */
    public function create(Request $request)
    {
        $user = $request->user();

        $from = $request->date('from') ?: now()->startOfMonth();
        $to   = $request->date('to')   ?: now()->endOfMonth();
        $type = $request->query('type_code');

        $mine = Inspection::query()
            ->with(['entity', 'team'])
            ->where('status', 'completed')
            ->whereBetween('inspection_date', [$from->toDateString(), $to->toDateString()])
            ->when($type, fn ($q) => $q->where('type_code', $type))
            ->get()
            ->filter(fn ($i) => $i->conductedBy($user))
            ->values();

        return view('combined.create', [
            'inspections' => $mine,
            'from'        => $from,
            'to'          => $to,
            'typeCode'    => $type,
            'types'       => Inspection::query()->select('type_code')->distinct()
                                ->orderBy('type_code')->pluck('type_code'),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'title'          => ['nullable', 'string', 'max:200'],
            'period_from'    => ['required', 'date'],
            'period_to'      => ['required', 'date', 'after_or_equal:period_from'],
            'type_code'      => ['required', 'string', 'max:40'],
            'inspections'    => ['required', 'array', 'min:1'],
            'inspections.*'  => ['integer'],
        ], [
            'inspections.required' => 'Choose at least one inspection for the report to cover.',
        ]);

        $inspections = Inspection::with('team')->whereIn('id', $data['inspections'])->get();

        /* Every inspection must be of the type the report is about: a report
           mixing petrol stations with construction sites compares findings
           that are not comparable. */
        if ($inspections->contains(fn ($i) => $i->type_code !== $data['type_code'])) {
            throw ValidationException::withMessages([
                'inspections' => 'All the inspections in one report must be of the same type.',
            ]);
        }

        /* The rule about who may draw one up. */
        if (! $inspections->contains(fn ($i) => $i->conductedBy($user))) {
            throw ValidationException::withMessages([
                'inspections' => 'You can only draw up a report covering premises you inspected. '
                               . 'At least one of these has to be your own work.',
            ]);
        }

        $report = DB::transaction(function () use ($data, $inspections, $user) {
            $report = CombinedReport::create([
                'type'              => CombinedReport::TYPE,
                'title'             => $data['title'] ?: 'Combined inspection report',
                'period_from'       => $data['period_from'],
                'period_to'         => $data['period_to'],
                'subject_type_code' => $data['type_code'],
                'district_id'       => $user->district_id,
                'created_by'        => $user->id,
                'status'            => Document::DRAFT,
            ]);

            foreach ($inspections->values() as $position => $inspection) {
                $report->inspections()->attach($inspection->id, ['position' => $position]);
            }

            $this->note($report, 'drafted',
                'Combined report drawn up over ' . $inspections->count() . ' inspections.');

            return $report;
        });

        return redirect()->route('combined.show', $report)
            ->with('status', 'Report created. Submit it for signature when it reads correctly.');
    }

    public function show(CombinedReport $combined)
    {
        $combined->load(['inspections.entity', 'inspections.team', 'inspections.photos',
                         'signatures.signer', 'creator']);

        return view('combined.show', [
            'report'      => $combined,
            'inspectors'  => $combined->inspectors(),
            'outstanding' => $combined->outstandingInspectors(),
            'stage'       => $this->stageFor($combined, request()->user()),
        ]);
    }

    /** Open it for signature. Editing stops here, as it does for a report. */
    public function open(Request $request, CombinedReport $combined)
    {
        abort_unless($combined->created_by === $request->user()->id
                     || $combined->wasInspectedBy($request->user()), 403);

        abort_unless($combined->signature_stage === null, 422,
            'This report has already been opened for signature.');

        $combined->forceFill([
            'signature_stage'      => 'pending_signatures',
            'signatures_opened_at' => now(),
            'status'               => Document::PENDING_DIRECTOR,
        ])->save();

        $this->note($combined, 'submitted', 'Opened for signature.');

        return back()->with('status', 'Opened for signature. It can no longer be changed.');
    }

    /**
     * Sign it.
     *
     * An inspector signs for their own work; the Director signs last and
     * seals. The Director is refused until every inspector has signed -
     * checked here rather than left to good practice, because the whole point
     * of a combined report is that it speaks for all of them.
     */
    public function sign(Request $request, CombinedReport $combined,
                         ReportSealer $sealer, CombinedReportPdf $pdf)
    {
        $user  = $request->user();
        $stage = $this->stageFor($combined, $user);

        abort_if($stage === null, 403, 'You have no signature to give on this report.');

        abort_unless($combined->signature_stage === 'pending_signatures', 422,
            'This report is not open for signature.');

        abort_if($combined->signatures()->where('signer_id', $user->id)->exists(), 422,
            'You have already signed this report.');

        if ($stage === self::DIRECTOR) {
            $waiting = $combined->outstandingInspectors();

            abort_if($waiting->isNotEmpty(), 422,
                'The Director signs last. Still to sign: '
                . $waiting->pluck('name')->implode(', ') . '.');
        }

        abort_unless($user->signature_path, 422,
            'Register your signature under My Account before signing.');

        abort_unless($user->canSignWithCertificate(), 422,
            'You need a digital certificate to sign. Register yours under My Account.');

        $validated = $request->validate([
            'remark'   => ['nullable', 'string', 'max:500'],
            'password' => ['required', 'string'],
        ], [
            'password.required' => 'Enter your certificate password to sign.',
        ]);

        $seal = app(CertificateSigner::class)
            ->seal($user, $validated['password'], $combined->computeHash());

        DB::transaction(function () use ($combined, $user, $stage, $validated, $request,
                                         $seal, $pdf, $sealer) {
            DocumentSignature::create([
                'document_id'         => $combined->id,
                'signer_id'           => $user->id,
                'certificate_id'      => $seal['certificate_id'],
                'signer_role'         => $user->position ?: $user->roles->pluck('name')->first(),
                'signer_name'         => $user->name,
                'stage'               => $stage,
                'remark'              => $validated['remark'] ?? null,
                'content_hash'        => $combined->computeHash(),
                'signature_method'    => $seal['method'],
                'signature_path'      => $user->signature_path,
                'signature_value'     => $seal['value'],
                'signature_algorithm' => $seal['algorithm'],
                'ip_address'          => $request->ip(),
                'signed_at'           => now(),
            ]);

            $this->note($combined, 'signed', ucfirst($stage) . ' signature by ' . $user->name . '.');

            if ($stage === self::DIRECTOR) {
                $frozen = $sealer->seal(
                    $combined, $user, $request->input('password'), null, null,
                    fn ($doc, $seal) => $pdf->build($doc->fresh(), $seal)
                );

                $combined->forceFill($frozen + [
                    'signature_stage' => 'signed',
                    'status'          => Document::APPROVED,
                    'sealed_hash'     => $combined->computeHash(),
                    'approved_at'     => now(),
                ])->save();

                $this->note($combined, 'sealed',
                    'Report sealed as a signed PDF covering '
                    . $combined->inspections()->count() . ' inspections.');
            }
        });

        /* Told after the transaction: a mail server that is slow or down must
           not roll back a signature that was properly given. */
        $told = 0;

        if ($stage !== self::DIRECTOR) {
            $combined->refresh();

            $told = app(\App\Services\SignatureNotifier::class)->afterSigning(
                $combined,
                $user,
                $combined->outstandingInspectors(),
                \App\Models\User::where('is_active', true)->get()
                    ->filter(fn ($u) => $u->can('report.approve')
                                        && $u->coversDistrict($combined->district_id))
                    ->values(),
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
     * Send it back to be corrected.
     *
     * The same way back a single report has - see
     * ReportSignatureController::returnForCorrection(), which carries
     * the reasoning - and it matters more here, not less: a combined
     * report covers thirty premises, and an error in one of them should
     * not cost the whole document. The signatures given so far are set
     * aside, the reason travels with it, and the inspectors it speaks
     * for can correct it and open it for signature again.
     *
     * The status goes back to draft, because opening one for signature
     * moved it to pending_director and the report is no longer with the
     * Director. A single report never moves its status, which is why
     * that line has no counterpart there.
     */
    public function returnForCorrection(Request $request, CombinedReport $combined)
    {
        abort_if($combined->sealed_at, 422,
            'This report is sealed. It is part of the record and cannot be sent back.');

        abort_unless($combined->signature_stage === 'pending_signatures', 422,
            'This report is not open for signature, so there is nothing to send back.');

        $user = $request->user();

        abort_unless($combined->returnableBy($user), 403,
            'Only an inspector whose work this report covers, or the Director who approves '
            . 'it, may send it back for correction.');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'reason.required' => 'Say what has to be corrected before sending the report back.',
            'reason.min'      => 'Please give the inspectors enough detail to act on.',
        ]);

        $hadSigned = $combined->signatures()->with('signer')->get()
            ->pluck('signer')->filter()->unique('id')->values();

        DB::transaction(function () use ($combined, $user, $validated, $hadSigned) {
            DocumentSignature::where('document_id', $combined->id)
                ->whereNull('voided_at')
                ->update(['voided_at' => now(), 'voided_by' => $user->id]);

            $combined->forceFill([
                'signature_stage'      => null,
                'signatures_opened_at' => null,
                'status'               => Document::DRAFT,
                'returned_at'          => now(),
                'returned_by'          => $user->id,
                'returned_reason'      => $validated['reason'],
            ])->save();

            $this->note($combined, 'returned_for_correction',
                'Returned to the inspectors by ' . $user->name . '. Reason: ' . $validated['reason']
                . ($hadSigned->isNotEmpty()
                    ? ' Signatures set aside: ' . $hadSigned->pluck('name')->implode(', ') . '.'
                    : ''));
        });

        /* Everybody whose work it covers, and anybody whose signature
           was set aside - told after the transaction, so a mail server
           cannot undo a return that was properly made. */
        $told = app(\App\Services\ReportReturnedNotifier::class)->notify(
            $combined->fresh(), $user, $validated['reason'],
            $combined->inspectors()
                ->merge($hadSigned)
                ->unique('id')
                ->reject(fn ($u) => $u->id === $user->id)
                ->values()
        );

        return redirect()->route('combined.show', $combined)->with('status',
            'The report has been sent back for correction. It can be edited again, and has to '
            . 'be opened for signature afresh.'
            . ($hadSigned->isNotEmpty()
                ? ' ' . $hadSigned->count() . ' '
                  . \Illuminate\Support\Str::plural('signature', $hadSigned->count())
                  . ' already given ' . ($hadSigned->count() === 1 ? 'was' : 'were') . ' set aside.'
                : '')
            . ($told > 0 ? ' ' . $told . ' told.' : ''));
    }

    /** The document itself: the sealed file once sealed, a preview before. */
    public function download(CombinedReport $combined, CombinedReportPdf $pdf, ReportSealer $sealer)
    {
        if ($combined->isSealedToFile() && ($bytes = $sealer->bytes($combined)) !== null) {
            $media = $combined->sealedMedia();

            return response($bytes, 200, [
                'Content-Type'        => $media['mime'],
                'Content-Disposition' => 'inline; filename="combined-report-'
                                         . $combined->id . '.' . $media['extension'] . '"',
            ]);
        }

        return response($pdf->build($combined), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="combined-report-'
                                     . $combined->id . '-draft.pdf"',
        ]);
    }

    /**
     * The working copy, in Word.
     *
     * A unit that must add a paragraph or correct a name before sending the
     * report on should not have to ask for it to be regenerated. Every
     * photograph appears here rather than one per premises: a working copy is
     * where the evidence is reviewed, and a photograph left out of it is a
     * photograph nobody looks at.
     *
     * Always generated, never the sealed file — the sealed PDF is the record,
     * and a Word document that claimed to be it would be editable evidence.
     */
    public function word(CombinedReport $combined)
    {
        $combined->load(['inspections.entity', 'inspections.photos', 'inspections.answers.item',
                         'inspections.faults.fault', 'inspections.team', 'signatures.signer',
                         'district']);

        $name = 'Combined-Report-'
              . preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($combined->title ?: 'report'))
              . '-' . ($combined->period_from?->format('Y-m') ?? 'period') . '.doc';

        return response(view('combined.report-word', ['report' => $combined])->render(), 200, [
            'Content-Type'        => 'application/msword; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }

    /**
     * Which signature, if any, this person owes.
     *
     * An officer who took part in the work signs as an inspector. Otherwise
     * a district Director signs to approve. Somebody who is both - a Director
     * who also inspected - signs as an inspector, because their own work
     * needs attesting before anybody approves it.
     */
    private function stageFor(CombinedReport $report, ?\App\Models\User $user): ?string
    {
        if (! $user) {
            return null;
        }

        if ($report->wasInspectedBy($user)) {
            return self::INSPECTOR;
        }

        if ($user->can('report.approve') && $user->coversDistrict($report->district_id)) {
            return self::DIRECTOR;
        }

        return null;
    }

    private function note(Document $report, string $action, string $detail): void
    {
        DocumentTransition::create([
            'document_id' => $report->id,
            'actor_id'    => auth()->id(),
            'actor_role'  => auth()->user()?->position
                                ?: auth()->user()?->roles->pluck('name')->first(),
            'from_status' => $report->getOriginal('status'),
            'to_status'   => $report->status,
            'comment'     => \Illuminate\Support\Str::headline($action) . ' — ' . $detail,
            'ip_address'  => request()->ip(),
        ]);
    }
}
