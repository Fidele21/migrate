<?php

namespace App\Http\Controllers;

use App\Models\Entity;
use App\Models\Fine;
use App\Models\Document;
use App\Models\DocumentTransition;
use App\Models\Inspection;
use App\Models\LetterAmendment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * The registry — the Secretary's stage.
 *
 * Once the Chief Inspector has approved it, the letter comes here to be
 * printed, given its reference number, signed by hand and stamped,
 * scanned back in, and dispatched to the premises owner - each step
 * gating the next, in that order: assignReference() refuses a letter
 * that is not yet printed, and uploadScan() is offered only once it
 * carries a reference.
 *
 * The reference is assigned after printing rather than at drafting, so
 * a letter that is abandoned never consumes a number from the registry,
 * and the number recorded is the one that actually went on the page.
 */
class SecretaryController extends Controller
{
    /**
     * The registry's stages. Defined on the Document, which is where the
     * stage a letter stands at belongs and where the Secretary's
     * dashboard reads it from too - see Document::REGISTRY_STAGES.
     *
     * The desk shows one at a time, and the keys appear in the address
     * bar, so they are part of this screen's contract: a Secretary
     * working the dispatch queue can bookmark ?stage=dispatch and come
     * back to it.
     */
    public const STAGES = Document::REGISTRY_STAGES;

    /**
     * Does this desk keep the whole city's registry, or one district's?
     *
     * Asked of the permission rather than of the account's district_id,
     * which is the same rule the fine register already applies - see
     * FineImportController::scoped() and FineController::index().
     * inspection.view.all is exactly what the City of Kigali's Secretary
     * holds and a District Secretary does not, so that one line is the
     * whole difference between the two offices, here as everywhere else.
     *
     * Deliberately not isCityWide(): a district_id left on a city
     * Secretary's account by the version of the accounts form that
     * bound neither secretary role would empty the registry desk of the
     * very office that keeps all of it, and an office losing its queue
     * is a worse failure than an office seeing too much of one.
     */
    private function keepsWholeRegistry(): bool
    {
        return auth()->user()->can('inspection.view.all');
    }

    /**
     * May this account work this desk, and this letter on it?
     *
     * The permission every one of these actions already asked for, plus
     * the one question a permission cannot answer: whose district the
     * letter is in. A district secretary confirming and dispatching
     * their own district's letters must not reach another district's
     * through a bookmarked URL - the desk narrows the list, and this
     * narrows the act.
     *
     * Where a letter carries no district of its own - rows that predate
     * documents.district_id being set from the inspection - the
     * inspection it belongs to is asked instead, so such a letter stays
     * on exactly one district's desk rather than falling off all three.
     */
    private function atThisDesk(string $permission, ?Document $letter = null): void
    {
        $user = auth()->user();

        abort_unless($user->can($permission), 403);

        if ($letter === null || $this->keepsWholeRegistry()) {
            return;
        }

        $district = $letter->district_id ?? $letter->inspection?->district_id;

        abort_unless($user->coversDistrict($district), 403,
            'That letter is kept in another district\'s registry.');
    }

    /** Narrow a registry query to the district this desk keeps. */
    private function ownRegistry($query)
    {
        if ($this->keepsWholeRegistry()) {
            return $query;
        }

        $district = auth()->user()->district_id;

        return $query->where(fn ($w) => $w
            ->where('district_id', $district)
            ->orWhere(fn ($legacy) => $legacy
                ->whereNull('district_id')
                ->whereHas('inspection', fn ($i) => $i->where('district_id', $district))));
    }

    /** The registry desk: one stage of the queue at a time. */
    public function desk(Request $request)
    {
        $this->atThisDesk('letter.reference');

        $filters = [
            'q'        => trim((string) $request->query('q', '')),
            'district' => $request->query('district'),
        ];

        /* A closure rather than one shared builder: every stage's count
           and the single list actually rendered all start from the same
           filtered set, and a builder reused across them would carry one
           stage's constraints into the next. */
        $registry = fn () => $this->ownRegistry(Document::inTheRegistry())
            ->when($filters['district'], fn ($q, $v) => $q->whereHas(
                'inspection.entity', fn ($e) => $e->where('district', $v)
            ))
            ->when($filters['q'], fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('reference_number', 'like', "%{$v}%")
                ->orWhere('title', 'like', "%{$v}%")
                ->orWhereHas('inspection.entity', fn ($e) => $e
                    ->where('owner', 'like', "%{$v}%")
                    ->orWhere('upi', 'like', "%{$v}%"))));

        $counts = collect(self::STAGES)
            ->map(fn ($label, $stage) => $registry()->atRegistryStage($stage)->count());

        $stage = (string) $request->query('stage', '');

        /* An unrecognised stage is a first visit rather than an error:
           open on the first queue that has work in it, so the desk lands
           on something to do instead of an empty panel, and settle on
           Issued only once every queue is clear. */
        if (! array_key_exists($stage, self::STAGES)) {
            $stage = $counts->filter()->keys()->first() ?? 'issued';
        }

        $letters = $registry()->atRegistryStage($stage)
            /* inspection.fines so the reference stage can show the fine
               each letter is about to confirm without a query per row;
               amendments so an entry that has been corrected says so
               wherever it is read, not only on the letter's own page. */
            ->with(['inspection.entity', 'inspection.fines', 'amendments.actor'])
            /* Newest first, and for the issued queue "newest" is the day
               the letter went out - dispatched_at where this desk sent
               it, issued_at where the reviewer recorded it as issued
               instead. See Document::wentOutAt(). Ordered on
               dispatched_at alone, every letter issued the second way
               carried a null and sorted to the very bottom of the
               queue, which on a register of hundreds is the same as
               not being there. */
            ->orderByRaw($stage === 'issued'
                ? 'COALESCE(dispatched_at, issued_at) DESC'
                : 'approved_at DESC')
            ->paginate(25)
            ->withQueryString();

        return view('secretary.desk', [
            'filters'    => $filters,
            'active'     => collect($filters)->filter()->count(),
            'districts'  => Entity::whereNotNull('district')
                ->distinct()->orderBy('district')->pluck('district'),
            'stages'     => self::STAGES,
            'stage'      => $stage,
            'counts'     => $counts,
            'letters'    => $letters,
            'lastSerial' => $this->previewReference(),
        ]);
    }

    /**
     * The register of entities - every premises with a letter actually
     * on file, scanned and stamped, so the Secretary can find an owner
     * by name, a premises by its UPI, or everything in a district or
     * sector. A premises inspected but never issued a signed, scanned
     * letter has nothing here to show for it yet; it belongs on the
     * Letter Registry's own steps until it does, not in a register
     * that is meant to point at proof already in hand.
     */
    public function entities(Request $request)
    {
        $this->atThisDesk('letter.reference');

        $filters = [
            'district' => $request->query('district'),
            'sector'   => trim((string) $request->query('sector', '')),
            'cell'     => trim((string) $request->query('cell', '')),
            'owner'    => trim((string) $request->query('owner', '')),
            'upi'      => trim((string) $request->query('upi', '')),
            /* The premises' own name - a "project name" on a construction
               visit, a "premises name" everywhere else, the same column
               either way (Entity::name). */
            'name'     => trim((string) $request->query('name', '')),
            'type'     => $request->query('type'),
            'fine'     => $request->query('fine'),
            'from'     => $request->query('from'),
            'to'       => $request->query('to'),
        ];

        $entities = Entity::query()
            /* One district's premises for a district secretary, on the
               premises' own district_id - the register is a list of
               premises rather than of letters, so it narrows where the
               premises is and not where a letter was filed. */
            ->when(! $this->keepsWholeRegistry(),
                fn ($q) => $q->where('district_id', auth()->user()->district_id))
            ->whereHas('inspections.documents', fn ($q) => $q
                ->where('type', 'letter')->whereNotNull('scan_path'))
            ->with(['inspections.documents' => fn ($q) => $q
                ->where('type', 'letter')->whereNotNull('scan_path')->latest('id')])
            ->when($filters['district'], fn ($q, $v) => $q->where('district', $v))
            ->when($filters['sector'], fn ($q, $v) => $q->where('sector', 'like', "%{$v}%"))
            ->when($filters['cell'], fn ($q, $v) => $q->where('cell', 'like', "%{$v}%"))
            ->when($filters['owner'], fn ($q, $v) => $q->where('owner', 'like', "%{$v}%"))
            ->when($filters['upi'], fn ($q, $v) => $q->where('upi', 'like', "%{$v}%"))
            ->when($filters['name'], fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
            ->when($filters['type'], fn ($q, $v) => $q->whereHas('inspections',
                fn ($i) => $i->where('type_code', $v)))
            ->when($filters['fine'], fn ($q, $v) => $this->filterByFine($q, $v))
            ->when($filters['from'], fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['to'], fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->orderByDesc('created_at')
            ->paginate(30)
            ->withQueryString();

        /* The one letter this row is actually about - the reference
           shown and the scan opened are this letter's, not some other
           one the entity happens to carry. */
        $entities->getCollection()->transform(function (Entity $e) {
            $e->scanned_letter = $e->inspections->flatMap(fn ($i) => $i->documents)->first();

            return $e;
        });

        return view('secretary.entities', [
            'entities'  => $entities,
            'filters'   => $filters,
            'active'    => collect($filters)->filter()->count(),
            'districts' => Entity::whereNotNull('district')
                ->distinct()->orderBy('district')->pluck('district'),
            /* Live inspection types only - a planned one has never
               actually been carried out, so it could never narrow this
               register to anything. */
            'types' => collect(config('inspection_types.groups'))
                ->flatMap(fn ($group) => $group['types'])
                ->filter(fn ($t) => $t['live'] ?? false),
        ]);
    }

    /** Narrow to entities whose fines are in the state the Secretary asked for. */
    private function filterByFine($query, string $state)
    {
        return match ($state) {
            'with'    => $query->whereHas('fines'),
            'without' => $query->whereDoesntHave('fines'),
            'unpaid'  => $query->whereHas('fines',
                fn ($f) => $f->whereIn('status', [Fine::CONFIRMED, Fine::PART_PAID])),
            'overdue' => $query->whereHas('fines',
                fn ($f) => $f->whereIn('status', [Fine::CONFIRMED, Fine::PART_PAID])
                    ->whereNotNull('due_date')->where('due_date', '<', now())),
            'paid'    => $query->whereHas('fines', fn ($f) => $f->where('status', Fine::PAID)),
            default   => $query,
        };
    }

    /**
     * Record the reference number taken from the registry.
     *
     * The registry book is kept outside this platform and is shared
     * across the City, so the serial cannot be generated here. The
     * Secretary types the number they have been given; the registry code
     * and the year are fixed.
     */
    public function assignReference(Request $request, Document $letter)
    {
        $this->atThisDesk('letter.reference', $letter);

        abort_unless(in_array($letter->status, [Document::APPROVED, Document::ISSUED], true), 422,
            'A reference is recorded only after the Chief Inspector has signed.');

        abort_unless($letter->printed_at, 422, 'Print the letter before recording its reference.');

        abort_if($letter->reference_number, 422, 'This letter already carries a reference.');

        $year = now()->format('y');

        $data = $request->validate([
            'serial' => [
                'required', 'integer', 'min:1', 'max:999999',
                function ($attribute, $value, $fail) use ($year) {
                    $exists = Document::where('serial', $value)
                        ->whereYear('issued_at', now()->year)
                        ->exists();
                    if ($exists) {
                        $fail('Number ' . $value . ' has already been used this year.');
                    }
                },
            ],
        ], [
            'serial.required' => 'Enter the number from the registry.',
            'serial.integer'  => 'The registry number must be a whole number.',
        ]);

        DB::transaction(function () use ($letter, $data, $year) {

            $serial    = (int) $data['serial'];
            $reference = $serial . '/' . config('letters.reference.registry_code') . '/' . $year;

            $inspection = \App\Models\Inspection::find($letter->inspection_id);
            $case = $inspection?->case_reference ?: $reference;

            $letter->forceFill([
                'serial'           => $serial,
                'reference_number' => $reference,
                'case_reference'   => $case,
                'referenced_at'    => now(),
                'referenced_by'    => auth()->id(),
                'issued_at'        => $letter->issued_at ?? now(),
            ])->save();
            
                    /* The fine follows the letter. Confirming it here rather than on
           a separate screen: the Secretary is attesting that what went
           out carries this figure, which is exactly what a confirmation
           means, and a step that can be forgotten is a fine that never
           becomes payable. */
           $this->confirmFineFor($letter);

           if ($inspection && blank($inspection->case_reference)) {
                $inspection->forceFill(['case_reference' => $case])->save();
            }

            if ($inspection) {
                \App\Models\Fine::where('inspection_id', $inspection->id)
                    ->whereNull('case_reference')
                    ->update(['case_reference' => $case]);
            }

            $this->log($letter, 'reference.assigned',
                'Reference ' . $reference . ' recorded from the registry'
                . ($case !== $reference ? ' on case ' . $case : ' — case opened') . '.');
        });

       /* return back()->with('status', 'Reference ' . $letter->reference_number . ' recorded.');*/
        
        
                $fine = \App\Models\Fine::where('inspection_id', $letter->inspection_id)
            ->where('status', \App\Models\Fine::CONFIRMED)
            ->latest('confirmed_at')->first();

        return redirect()->route('secretary.desk')->with('status',
            'Reference ' . $letter->reference_number . ' recorded.'
            . ($fine && $fine->confirmed_at->isToday()
                ? ' The fine of FRW ' . number_format((float) $fine->amount, 0)
                  . ' is confirmed and now payable.'
                : ''));
        
    }
    /**
     * Record that the approved letter has been printed.
     *
     * The first physical step, now that nothing further happens to it
     * on screen until a reference is recorded - the registry number
     * goes on the printed page itself, not before it exists.
     */
    public function markPrinted(Document $letter)
    {
        $this->atThisDesk('letter.print', $letter);
        abort_if($letter->printed_at, 422, 'This letter is already recorded as printed.');

        $letter->forceFill(['printed_at' => now()])->save();
        $this->log($letter, 'letter.printed', 'Printed.');

        return back()->with('status', 'Recorded as printed. Record its reference next.');
    }

    /** Upload the signed and stamped copy. */
    public function uploadScan(Request $request, Document $letter)
    {
        $this->atThisDesk('letter.upload_scan', $letter);
        abort_unless($letter->reference_number, 422, 'Record the reference before uploading the signed copy.');

        $request->validate([
            'scan' => ['required', 'file', 'mimes:pdf,jpeg,jpg,png', 'max:15360'],
        ], [
            'scan.required' => 'Choose the scanned copy to upload.',
            'scan.mimes'    => 'The scan must be a PDF or an image.',
            'scan.max'      => 'The file must be no larger than 15 MB.',
        ]);

        /* Wherever the previous scan actually is - the public disk, for a
           letter scanned before this moved to the private one. */
        if ($letter->scan_path && ($disk = $letter->scanDisk())) {
            Storage::disk($disk)->delete($letter->scan_path);
        }

        $path = $request->file('scan')->store('letters/' . $letter->id, 'local');

        $letter->forceFill(['scan_path' => $path])->save();
        $this->log($letter, 'letter.scanned', 'Signed and stamped copy uploaded.');

        return back()->with('status', 'Scanned copy uploaded.');
    }

    /** Send to the owner and record the dispatch. */
    public function dispatch(Request $request, Document $letter)
    {
        $this->atThisDesk('letter.dispatch', $letter);
        abort_unless($letter->reference_number, 422, 'Record the registry reference before dispatching.');
        abort_unless($letter->scan_path, 422, 'Upload the signed copy before dispatching.');
        abort_unless($letter->reference_number, 422,
            'Record the registry reference before dispatching.');

        $data = $request->validate([
            'to'     => ['required', 'email', 'max:180'],
            'cc'     => ['nullable', 'string', 'max:400'],
            'method' => ['required', 'in:email,hand,post,both'],
            'note'   => ['nullable', 'string', 'max:500'],
        ]);

        $sent = false;

        if (in_array($data['method'], ['email', 'both'], true)) {
            $sent = $this->send($letter, $data);
        }

        DB::transaction(function () use ($letter, $data, $sent) {
            $letter->forceFill([
                'status'         => Document::ISSUED,
                'dispatched_at'  => now(),
                'dispatched_to'  => $data['to'],
                'issued_at'      => $letter->issued_at ?? now(),
            ])->save();

            $this->log($letter, 'letter.dispatched',
                match ($data['method']) {
                    'email' => 'Sent by email to ' . $data['to'] . ($sent ? '' : ' (delivery not confirmed)'),
                    'hand'  => 'Delivered by hand to ' . $data['to'],
                    'post'  => 'Sent by post to ' . $data['to'],
                    'both'  => 'Sent by email and delivered by hand to ' . $data['to'],
                } . ($data['note'] ? ' — ' . $data['note'] : ''),
                Document::ISSUED
            );
        });

        return redirect()->route('secretary.desk')
            ->with('status', 'Letter ' . $letter->reference_number . ' dispatched to ' . $data['to'] . '.');
    }

    /* ==============================================================
       Correcting an entry that is already standing

       The registry's ordinary steps each run once and then close:
       assignReference() refuses a letter that already carries a
       reference, and uploadScan() is only reached while there is no
       signed copy on file. That is the right shape for the normal
       case and leaves no remedy for the abnormal one. The reference is
       typed by hand off a paper book kept outside this platform, so a
       mistyped number is ordinary; so is a scan that turns out to be
       the wrong page or unreadable, which is usually noticed after the
       letter has gone out. Previously the only way to fix either was to
       have the whole letter redrafted and re-approved, so wrong numbers
       were left standing instead.

       These two methods are that remedy, and they are deliberately not
       cheap. Each takes letter.amend - a grant of its own, held by the
       Secretary, and not implied by any of the four permissions that
       drive the ordinary steps. Each takes a written
       reason. Each writes an insert-only row to letter_amendments
       alongside the usual document_transitions entry, so the registry
       can always say what the entry said before, who changed it, from
       which address, and why. And replaceScan() never destroys the file
       it displaces.

       What they do not do is reopen the approval chain: the letter's
       wording, its signatures and its approval are untouched. Only the
       registry's own record of it changes.
       ============================================================== */

    /**
     * Correct a reference already recorded.
     *
     * The corrected number faces the same rule a first recording does -
     * no two letters may carry one reference - so a correction cannot be
     * a way round the only rule the registry has. It is also refused if
     * it is the number the letter already carries, so a resubmitted form
     * cannot manufacture a correction that changed nothing but sits in
     * the trail as though it had.
     */
    public function amendReference(Request $request, Document $letter)
    {
        $this->atThisDesk('letter.amend', $letter);
        abort_unless(in_array($letter->type, ['letter', 'appeal_response'], true), 404);

        abort_unless(filled($letter->reference_number), 422,
            'This letter carries no reference yet. Record one first.');

        /* The year the number was taken out of the registry book, not
           today's. A letter referenced in December and corrected in
           January keeps December's series - moving it into the new
           year's would put on it a number that book never issued. */
        $taken = $letter->referenced_at ?? $letter->issued_at ?? $letter->created_at;
        $code  = config('letters.reference.registry_code');
        $year  = $taken->format('y');

        /* A bag of this letter's own, so a page listing twenty-five
           letters shows the failure against the one it belongs to
           rather than in a banner at the top that names no row. */
        $data = $request->validateWithBag('letter' . $letter->id, [
            'serial' => [
                'required', 'integer', 'min:1', 'max:999999',
                function ($attribute, $value, $fail) use ($letter, $code, $year) {
                    if ((int) $value === (int) $letter->serial) {
                        $fail('That is the number already recorded on this letter.');

                        return;
                    }

                    /* Checked against the composed reference rather than
                       the serial and the year separately, because that is
                       the column the registry is actually unique on. A
                       serial-and-year test reads the same for most rows
                       and misses the one case that matters: a letter
                       holding the same serial with no issued_at to be
                       found by, which passes the check and then fails on
                       the index. */
                    $taken = Document::where('reference_number',
                            $value . '/' . $code . '/' . $year)
                        ->whereKeyNot($letter->getKey())
                        ->exists();

                    if ($taken) {
                        $fail('Number ' . $value . ' is already recorded against another letter.');
                    }
                },
            ],
            /* Long enough to be a reason rather than a keystroke. What
               goes in here is what a reader two years from now has to
               understand the change from. */
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'serial.required' => 'Enter the corrected number from the registry.',
            'serial.integer'  => 'The registry number must be a whole number.',
            'reason.required' => 'State why the reference is being corrected.',
            'reason.min'      => 'Give a fuller reason - at least ten characters.',
        ]);

        $old    = $letter->reference_number;
        $serial = (int) $data['serial'];
        $new    = $serial . '/' . $code . '/' . $year;

        DB::transaction(function () use ($letter, $old, $new, $serial, $data, $code, $year) {
            $letter->forceFill([
                'serial'           => $serial,
                'reference_number' => $new,
                /* Only where this letter is what opened the case. A case
                   reference carried over from earlier correspondence is
                   not this letter's to rewrite. */
                'case_reference'   => $letter->case_reference === $old
                    ? $new
                    : $letter->case_reference,
            ])->save();

            $this->cascadeReference($letter, $old, $new, $code, $year);

            $this->record($letter, LetterAmendment::REFERENCE, $old, $new, $data['reason']);

            $this->log($letter, 'reference.amended',
                'Reference corrected from ' . $old . ' to ' . $new . ' — ' . $data['reason']);
        });

        return back()->with('status',
            'Reference corrected from ' . $old . ' to ' . $new . '. The change is on the record.');
    }

    /**
     * Replace the signed and stamped copy on file.
     *
     * The copy being replaced is kept. uploadScan() deletes what it
     * overwrites, which is right for a first upload corrected seconds
     * later and wrong here: the file on record when the letter was
     * dispatched is what was served on the owner, and destroying it
     * would destroy the only evidence of what that was. It is displaced
     * onto the amendment instead, and still served - through
     * supersededScan(), behind the same gate as the current one.
     */
    public function replaceScan(Request $request, Document $letter)
    {
        $this->atThisDesk('letter.amend', $letter);
        abort_unless(in_array($letter->type, ['letter', 'appeal_response'], true), 404);

        abort_unless(filled($letter->scan_path), 422,
            'This letter carries no signed copy yet. Upload one first.');

        $data = $request->validateWithBag('letter' . $letter->id, [
            'scan'   => ['required', 'file', 'mimes:pdf,jpeg,jpg,png', 'max:15360'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'scan.required' => 'Choose the replacement copy to upload.',
            'scan.mimes'    => 'The scan must be a PDF or an image.',
            'scan.max'      => 'The file must be no larger than 15 MB.',
            'reason.required' => 'State why the signed copy is being replaced.',
            'reason.min'      => 'Give a fuller reason - at least ten characters.',
        ]);

        $superseded = $letter->scan_path;

        /* Stored under a name of the framework's choosing, in the
           letter's own folder, so the new file can never land on top of
           the one it is replacing. */
        $path = $request->file('scan')->store('letters/' . $letter->id, 'local');

        DB::transaction(function () use ($letter, $path, $superseded, $data) {
            $letter->forceFill(['scan_path' => $path])->save();

            $this->record($letter, LetterAmendment::SCAN,
                basename($superseded), basename($path), $data['reason'], $superseded);

            $this->log($letter, 'letter.scan.replaced',
                'Signed copy replaced — ' . $data['reason']);
        });

        return back()->with('status',
            'The signed copy has been replaced. The copy it replaced is kept on the record.');
    }

    /**
     * Serve a scan that has since been replaced.
     *
     * Behind DocumentPolicy::view(), which is the gate
     * LetterController::scan() asks for the current copy, and for the
     * same reason: a superseded copy still names a person and what they
     * were accused of. It is if anything the more sensitive of the two,
     * since it is the document that was actually served.
     */
    public function supersededScan(LetterAmendment $amendment)
    {
        $letter = $amendment->document;

        abort_unless($letter, 404);
        abort_unless(auth()->user()->can('view', $letter), 403);

        $disk = $amendment->supersededDisk();

        abort_unless($disk, 404, 'The copy this correction replaced is no longer on file.');

        return Storage::disk($disk)->response(
            $amendment->superseded_path,
            basename($amendment->superseded_path),
            [
                /* The officer's own browser and nothing in between, as
                   for the current copy. */
                'Cache-Control' => 'private, max-age=3600, no-transform',
            ]
        );
    }

    /* ============================================================== */

    /**
     * Carry a corrected reference through to whatever took its value.
     *
     * assignReference() opens a case on the letter's own reference where
     * the inspection had none, and stamps that case on every fine the
     * inspection raised; a fine also takes the letter's reference as the
     * stem of its own. Correcting the letter and leaving those behind
     * would leave the fine register pointing at a number that exists
     * nowhere - so everything that was given the old value follows it,
     * and anything whose value came from elsewhere is left alone.
     */
    private function cascadeReference(Document $letter, string $old, string $new,
                                      string $code, string $year): void
    {
        $inspection = Inspection::find($letter->inspection_id);

        if ($inspection && $inspection->case_reference === $old) {
            $inspection->forceFill(['case_reference' => $new])->save();
        }

        Fine::where('inspection_id', $letter->inspection_id)
            ->where('case_reference', $old)
            ->update(['case_reference' => $new]);

        /* A fine's own reference is composed from the letter's - see
           fineReferenceFor() - so the stem that came from the letter is
           replaced and the -F2, -F3 tail distinguishing a second fine on
           the same inspection is kept. A fine whose reference does not
           begin with the old stem took it from somewhere else and is
           not touched. */
        $oldStem = $old . '/' . $code . '/' . $year;
        $newStem = $new . '/' . $code . '/' . $year;

        Fine::where('inspection_id', $letter->inspection_id)
            ->where('reference', 'like', $oldStem . '%')
            ->get()
            ->each(fn (Fine $fine) => $fine->forceFill([
                'reference' => $newStem . \Illuminate\Support\Str::after($fine->reference, $oldStem),
            ])->save());
    }

    /** Keep a correction, with its reason, in the registry's own trail. */
    private function record(Document $letter, string $field, ?string $old, ?string $new,
                            string $reason, ?string $supersededPath = null): void
    {
        LetterAmendment::create([
            'document_id'     => $letter->id,
            'field'           => $field,
            'old_value'       => $old,
            'new_value'       => $new,
            'superseded_path' => $supersededPath,
            'reason'          => $reason,
            'actor_id'        => auth()->id(),
            'actor_role'      => auth()->user()->roles->pluck('name')->first() ?? 'Secretary',
            'ip_address'      => request()->ip(),
        ]);
    }

    /**
     * Attempt delivery. A failure is recorded rather than thrown — the
     * letter has still been issued, and the registry should show that
     * the email did not go through rather than losing the dispatch.
     */
    private function send(Document $letter, array $data): bool
    {
        try {
            $cc = collect(explode(',', (string) ($data['cc'] ?? '')))
                ->map(fn ($e) => trim($e))->filter()->all();

            $path = Storage::disk($letter->scanDisk() ?? 'local')->path($letter->scan_path);

            Mail::raw($this->emailBody(), function ($m) use ($letter, $data, $cc, $path) {
                $m->to($data['to'])
                  ->subject('City of Kigali — Ref ' . $letter->reference_number . ' — ' . $letter->subject);
                if ($cc) {
                    $m->cc($cc);
                }
                if (is_readable($path)) {
                    $m->attach($path);
                }
            });

            return true;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }
    
        /**
     * Confirm the proposed fine on the inspection this letter belongs to.
     *
     * Silent where there is nothing to confirm — many letters carry no
     * fine, and an enforcement notice for a premises that owes nothing is
     * a normal thing.
     */
    private function confirmFineFor(Document $letter): void
    {
        $fine = \App\Models\Fine::where('inspection_id', $letter->inspection_id)
            ->where('status', \App\Models\Fine::PROPOSED)
            ->first();

        if (! $fine) {
            return;
        }

        $fine->forceFill([
            'status'         => \App\Models\Fine::CONFIRMED,
            'document_id'    => $letter->id,
            'confirmed_by'   => auth()->id(),
            'confirmed_at'   => now(),
            'confirm_note'   => 'Confirmed on assigning reference '
                                . $letter->reference_number . ' to the letter.',
            'reference'      => $fine->reference ?: $this->fineReferenceFor($fine, $letter),
            'case_reference' => $fine->case_reference ?: $letter->case_reference,

            /* Where nothing set a date, thirty days from the letter. A
               fine with no due date can never be overdue, and would sit
               in the register indefinitely without anyone noticing. */
            'due_date'       => $fine->due_date ?: now()->addDays(30),
        ])->save();
    }

    /** A fine takes the letter's reference, so the two can be matched. */
    private function fineReferenceFor(\App\Models\Fine $fine, Document $letter): string
    {
        $base = $letter->reference_number
            . '/' . config('letters.reference.registry_code')
            . '/' . now()->format('y');

        $n = \App\Models\Fine::where('inspection_id', $fine->inspection_id)
            ->whereNotNull('reference')->count() + 1;

        return $n > 1 ? $base . '-F' . $n : $base;
    }

    private function emailBody(): string
    {
        return implode("\n\n", [
            'Bwana/Madamu,',
            'Umujyi wa Kigali urabamenyesha ko ku mu mugereka w\'iyi imeri hariho ibaruwa '
                . 'bitewe n\'ubugenzuzi bwakorewe inyubako yanyu.',
            'Turabasaba gusoma neza ibikubiye muri iyi baruwa no kubahiriza ibyo mwasabwe '
                . 'byose biyikubiyemo mu gihe cyagenwe.',
            'Ku bindi bisobanuro, mwakoresha amakuru y\'itumanaho agaragara muri iyi baruwa.',
            'Mugire amahoro.',
            "Umujyi wa Kigali\nUbugenzuzi (Inspection Unit)",
        ]);
    }

    private function log(Document $letter, string $action, string $comment, ?string $to = null): void
    {
        DocumentTransition::create([
            'document_id' => $letter->id,
            'from_status' => $letter->getOriginal('status') ?? $letter->status,
            'to_status'   => $to ?? $letter->status,
            'actor_id'    => auth()->id(),
            'actor_role'  => auth()->user()->roles->pluck('name')->first() ?? 'Secretary',
            'comment'     => $comment,
            'ip_address'  => request()->ip(),
        ]);
    }

    /** The last number used, offered as a hint only. */
    private function previewReference(): ?int
    {
        return Document::whereYear('issued_at', now()->year)->max('serial');
    }
}
