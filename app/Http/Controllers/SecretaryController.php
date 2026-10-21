<?php

namespace App\Http\Controllers;

use App\Models\Entity;
use App\Models\Fine;
use App\Models\Document;
use App\Models\DocumentTransition;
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
    /** The registry desk: everything awaiting handling. */
    public function desk(Request $request)
    {
        abort_unless(auth()->user()->can('letter.reference'), 403);

        $filters = [
            'q'        => trim((string) $request->query('q', '')),
            'district' => $request->query('district'),
        ];

        $letters = Document::with(['creator', 'signatures.signer', 'inspection.entity'])
            /* appeal_response is kept a distinct type from 'letter' so
               it never confuses Fine::letter()/Inspection::activeLetter()
               (see FineAppeal), but it still goes through the same
               reference/print/scan/dispatch registry as any other letter. */
            ->whereIn('type', ['letter', 'appeal_response'])
            ->whereIn('status', [Document::APPROVED, Document::ISSUED])
            ->when($filters['district'], fn ($q, $v) => $q->whereHas(
                'inspection.entity', fn ($e) => $e->where('district', $v)
            ))
            ->when($filters['q'], fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('reference_number', 'like', "%{$v}%")
                ->orWhere('title', 'like', "%{$v}%")
                ->orWhereHas('inspection.entity', fn ($e) => $e
                    ->where('owner', 'like', "%{$v}%")
                    ->orWhere('upi', 'like', "%{$v}%"))))
            ->orderByDesc('approved_at')
            ->get();

        return view('secretary.desk', [
            'filters' => $filters,
            'active'  => collect($filters)->filter()->count(),
            'districts' => Entity::whereNotNull('district')
                ->distinct()->orderBy('district')->pluck('district'),
            /* Print, then reference, then sign and stamp off-system, then
               scan the proof of both back in, then dispatch. Each step
               gates the next: a letter cannot be referenced before it is
               printed, and cannot be scanned in before it carries a
               reference - see assignReference() and markPrinted(). */
            'toPrint'    => $letters->filter(fn ($l) => blank($l->printed_at)),
            'awaiting'   => $letters->filter(fn ($l) => $l->printed_at && blank($l->reference_number)),
            'toScan'     => $letters->filter(fn ($l) => $l->reference_number && ! $l->scan_path),
            'toDispatch' => $letters->filter(fn ($l) => $l->scan_path && ! $l->dispatched_at),
            'issued'     => $letters->whereNotNull('dispatched_at'),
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
        abort_unless(auth()->user()->can('letter.reference'), 403);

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
        abort_unless(auth()->user()->can('letter.reference'), 403);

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
        abort_unless(auth()->user()->can('letter.print'), 403);
        abort_if($letter->printed_at, 422, 'This letter is already recorded as printed.');

        $letter->forceFill(['printed_at' => now()])->save();
        $this->log($letter, 'letter.printed', 'Printed.');

        return back()->with('status', 'Recorded as printed. Record its reference next.');
    }

    /** Upload the signed and stamped copy. */
    public function uploadScan(Request $request, Document $letter)
    {
        abort_unless(auth()->user()->can('letter.upload_scan'), 403);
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
        abort_unless(auth()->user()->can('letter.dispatch'), 403);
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

    /* ============================================================== */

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
