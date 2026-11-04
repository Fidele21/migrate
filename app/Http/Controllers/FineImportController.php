<?php

namespace App\Http\Controllers;

use App\Models\Entity;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\FineImport;
use App\Services\FineImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Loading the paper fine register through the browser.
 *
 * An uploaded register becomes proposed fines at once. A proposal is owed by
 * nobody: FineController hides it from the Recovery Officer, and it appears
 * in no outstanding total until somebody confirms it. That is what makes it
 * safe to load seventeen hundred rows in one go and check them afterwards,
 * in the same table, against the sanction schedule.
 *
 * Confirming is the deliberate act, and it is the same one the Secretary and
 * the Senior Inspector already perform on a fine raised in the platform - so
 * the same permission governs it, in any district.
 */
class FineImportController extends Controller
{
    public function index()
    {
        $this->authorise();

        return view('fine.import.index', [
            'batches' => FineImport::with('user')
                ->withCount([
                    'fines',
                    'fines as proposed_count'  => fn ($q) => $q->where('status', Fine::PROPOSED),
                    'fines as confirmed_count' => fn ($q) => $q->whereNot('status', Fine::PROPOSED),
                ])
                ->latest()->get(),

            /* For the fault select on the "type one in" form, so a fine
               typed by hand rests on the schedule's own wording rather
               than whatever an officer happens to type. */
            'faults' => Fault::where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'title']),
        ]);
    }

    public function store(Request $request, FineImporter $importer)
    {
        $this->authorise();

        $request->validate([
            'file' => ['required', 'file', 'max:20480'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'file.max' => 'That file is larger than 20 MB. Split it and load the parts.',
        ]);

        $file      = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, ['csv', 'xlsx', 'xls', 'txt'], true)) {
            return back()->withErrors(['file' => 'Upload the register as a CSV or an Excel file.']);
        }

        if ($previous = FineImport::alreadyLoaded($file->getRealPath())) {
            return back()->withErrors([
                'file' => 'This exact file was already loaded on '
                        . $previous->created_at->format('j M Y') . ' as batch ' . $previous->id . '.',
            ]);
        }

        /* The uploaded file is moved somewhere durable first: the temporary
           upload is gone by the time anything wants to look at it again, and
           the register a figure came from is worth keeping. */
        $stored = $file->store('fine-registers', 'local');

        try {
            $batch = $importer->import(Storage::disk('local')->path($stored), $request->user(), [
                'note'   => $request->input('note'),
                'status' => Fine::PROPOSED,
            ]);
        } catch (\RuntimeException $e) {
            Storage::disk('local')->delete($stored);

            return back()->withErrors(['file' => $e->getMessage()]);
        }

        /* basename() of a stored path is not the name the officer recognises.
           The stored path is kept alongside it so the file can be deleted with
           the batch it created - it names owners and what they were accused of,
           and has no business outliving the rows it produced. */
        $batch->update([
            'filename'    => $file->getClientOriginalName(),
            'stored_path' => $stored,
        ]);

        return redirect()->route('fine.import.show', $batch)
            ->with('status', $batch->fines_created . ' fines proposed from '
                           . number_format($batch->rows_read) . ' rows. Nothing is owed until they '
                           . 'are confirmed.');
    }

    /**
     * Record one premises by typing, rather than uploading a register.
     *
     * For the fine that does not belong in a spreadsheet of its own: one
     * figure, served on one premises. It goes through the same checks a
     * row from a sheet gets - matched against the sanction schedule,
     * checked against the three districts - and is held as a batch of
     * its own so it stays traceable the same way. See
     * FineImporter::recordOne().
     *
     * Governed by the same permission as uploading a register: this is
     * the same act, typed instead of read from a file.
     */
    public function storeManual(Request $request, FineImporter $importer)
    {
        $this->authorise();

        $data = $request->validateWithBag('manual', [
            'district'          => ['required', 'string', 'max:40'],
            'sector'            => ['nullable', 'string', 'max:120'],
            'cell'              => ['nullable', 'string', 'max:120'],
            'upi'               => ['nullable', 'required_without:owner', 'string', 'max:60'],
            'owner'             => ['nullable', 'required_without:upi', 'string', 'max:160'],
            'telephone'         => ['nullable', 'string', 'max:40'],
            'building_category' => ['nullable', 'string', 'max:40'],
            /* Picked from the schedule rather than typed, so a fine always
               rests on a fault the platform can price - the whole reason
               "refer to the existing list of faults" was asked for. */
            'faults'            => ['required', 'array', 'min:1'],
            'faults.*'          => ['integer', 'exists:faults,id'],
            'amount'            => ['required', 'string', 'max:40'],
            'action'            => ['nullable', 'string', 'max:200'],
            'inspection_date'   => ['required', 'date'],
            'letter_reference'  => ['nullable', 'string', 'max:80'],
            'issued_date'       => ['nullable', 'date'],
            'paid'              => ['nullable', 'string', 'max:40'],
            'manual_note'       => ['nullable', 'string', 'max:500'],
            /* Optional here: an officer typing the premises may not have
               the scan to hand yet, and is not blocked for want of it -
               only confirming is. See Fine::hasLetter(). */
            'evidence'          => ['nullable', 'file', 'max:10240',
                                    'mimes:pdf,jpg,jpeg,png,tif,tiff'],
        ], [
            'upi.required_without'   => 'Enter the UPI or the owner\'s name, so the premises can be identified.',
            'owner.required_without' => 'Enter the owner\'s name or the UPI, so the premises can be identified.',
            'faults.required'        => 'Select at least one fault from the schedule.',
            'evidence.max'           => 'That scan is larger than 10 MB. Scan it at a lower resolution.',
            'evidence.mimes'         => 'Attach the letter as a PDF or a scanned image.',
        ]);

        /* The faults are selected by id; FineImporter::recordOne() matches
           them by title, the same way a sheet's own text cell is matched -
           so the exact titles of what was picked are what it is given. */
        $data['faults'] = Fault::whereIn('id', $data['faults'])->pluck('title')->implode(', ');

        try {
            $result = $importer->recordOne($data, $request->user(), [
                'note'   => $data['manual_note'] ?? null,
                'status' => Fine::PROPOSED,
            ]);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['manual' => $e->getMessage()], 'manual')->withInput();
        }

        $fine = $result['fine'];

        if ($request->hasFile('evidence')) {
            $this->attachEvidence($request, $fine);
            $fine->save();
        }

        $status = 'Fine proposed for ' . $fine->entity->name
                . '. Nothing is owed until it is confirmed.';

        if ($request->hasFile('evidence')) {
            $status .= ' The letter is attached.';
        }

        foreach ($result['warnings'] as $warning) {
            $status .= ' ' . $warning;
        }

        return redirect()->route('fine.show', $fine)->with('status', $status);
    }

    public function show(Request $request, FineImport $import)
    {
        $this->authorise();

        $status = $request->query('status', 'all');

        $fines = $import->fines()
            ->with('entity')
            ->when($status === Fine::PROPOSED, fn ($q) => $q->where('status', Fine::PROPOSED))
            ->when($status === 'confirmed', fn ($q) => $q->whereNot('status', Fine::PROPOSED))
            ->when($status === 'removals', fn ($q) => $q->where('removal_ordered', true))
            ->when($status === 'nil', fn ($q) => $q->where('amount', '<=', 0))
            ->when($status === 'unevidenced', fn ($q) => $q->whereNull('evidence_path'))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = trim((string) $request->query('q'));
                $q->where(fn ($w) => $w
                    ->where('case_reference', 'like', "%{$term}%")
                    ->orWhereHas('entity', fn ($e) => $e
                        ->where('name', 'like', "%{$term}%")
                        ->orWhere('owner', 'like', "%{$term}%")
                        ->orWhere('upi', 'like', "%{$term}%")));
            })
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        return view('fine.import.show', [
            'import' => $import->load('user'),
            'fines'  => $fines,
            'status' => $status,
            'totals' => [
                'all'       => $import->fines()->count(),
                'proposed'  => $import->fines()->where('status', Fine::PROPOSED)->count(),
                'confirmed' => $import->fines()->whereNot('status', Fine::PROPOSED)->count(),
                'removals'  => $import->fines()->where('removal_ordered', true)->count(),
                'nil'       => $import->fines()->where('amount', '<=', 0)->count(),
                /* What stands between this batch and being collectable. */
                'unevidenced' => $import->fines()->whereNull('evidence_path')->count(),
                'ready'       => $import->fines()->where('status', Fine::PROPOSED)
                                    ->whereNotNull('evidence_path')->count(),
                'owed'      => (float) $import->fines()->whereNot('status', Fine::PROPOSED)->sum('amount'),
                'paid'      => (float) $import->fines()->sum('amount_paid'),
            ],
            /* Null where the whole batch may still be deleted. The screen
               says which it is rather than offering a button that refuses:
               see FineImport::cannotBeDeletedBecause(). */
            'deleteBlocked' => $import->cannotBeDeletedBecause(),
        ]);
    }

    /**
     * Correct a proposed fine before it is confirmed.
     *
     * Only while proposed. Once confirmed the business has been told what it
     * owes, and changing the figure then is an adjustment with a reason -
     * which the register already handles elsewhere.
     */
    public function updateFine(Request $request, Fine $fine)
    {
        $this->authorise();

        abort_unless($fine->import_id !== null, 404);
        abort_unless($fine->status === Fine::PROPOSED, 422,
            'This fine has been confirmed. Adjust it from the fine itself, with a reason.');

        $data = $request->validate([
            'amount'            => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'amount_paid'       => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'issued_on'         => ['nullable', 'date'],
            'inspected_on'      => ['nullable', 'date'],
            'due_date'          => ['nullable', 'date'],
            'reason'            => ['nullable', 'string', 'max:2000'],
            'legal_basis'       => ['nullable', 'string', 'max:255'],
            'case_reference'    => ['nullable', 'string', 'max:60'],
            'building_category' => ['nullable', 'string', 'max:40'],
            'removal_ordered'   => ['nullable', 'boolean'],
            /* The scanned letter. Optional on a correction - an officer
               fixing a figure should not have to re-attach the scan - but
               required before the fine can be confirmed. */
            'evidence'          => ['nullable', 'file', 'max:10240',
                                    'mimes:pdf,jpg,jpeg,png,tif,tiff'],
        ], [
            'evidence.max'   => 'That scan is larger than 10 MB. Scan it at a lower resolution.',
            'evidence.mimes' => 'Attach the letter as a PDF or a scanned image.',
        ]);

        if ((float) $data['amount_paid'] > (float) $data['amount']) {
            throw ValidationException::withMessages([
                'amount_paid' => 'More cannot have been paid than was charged.',
            ]);
        }

        /* The upload is not a column. Left in, forceFill would try to store an
           UploadedFile object in the database. */
        unset($data['evidence']);

        $fine->forceFill($data + ['removal_ordered' => $request->boolean('removal_ordered')]);

        if ($request->hasFile('evidence')) {
            $this->attachEvidence($request, $fine);
        }

        /* A blank deadline is not "no deadline": it is the week the fine
           allows, counted from the day the letter went out. Correcting the
           issued date therefore corrects the deadline with it, which is the
           whole reason the two are edited on the same row. */
        if (! $request->filled('due_date')) {
            $fine->due_date = $fine->issued_on
                ? $fine->issued_on->copy()->addDays(FineImporter::PAYMENT_DAYS)
                : null;
        }

        $fine->save();

        return back()->with('status', 'Fine ' . ($fine->reference ?: $fine->id) . ' updated.');
    }

    /**
     * Confirm every proposal in the batch.
     *
     * Offered because a register of this size is not confirmed one click at a
     * time. Each fine still passes the same checks as a single confirmation:
     * it gets a reference, a due date and the name of whoever confirmed it.
     */
    public function confirmAll(Request $request, FineImport $import)
    {
        $this->authorise();

        $done    = 0;
        $waiting = 0;

        foreach ($import->fines()->where('status', Fine::PROPOSED)->get() as $fine) {
            /* Skipped rather than refused: a batch of a thousand should not be
               held up by the rows still waiting for a scan, and the ones that
               have their letter can be collected now. */
            if (! $fine->hasEvidence()) {
                $waiting++;

                continue;
            }

            $fine->forceFill([
                'status'       => $this->settledStatus($fine),
                'confirmed_by' => $request->user()->id,
                'confirmed_at' => now(),
                'confirm_note' => trim((string) $fine->confirm_note . ' Confirmed with the batch.'),
                'due_date'     => $this->dueDate($fine),
            ])->save();

            $done++;
        }

        $message = number_format($done) . ' '
                 . \Illuminate\Support\Str::plural('fine', $done)
                 . ' confirmed. The Recovery Officer can now see them.';

        if ($waiting > 0) {
            $message .= ' ' . number_format($waiting) . ' '
                      . ($waiting === 1 ? 'was' : 'were')
                      . ' left as proposed, with no scanned letter attached yet.';
        }

        return back()->with('status', $message);
    }

    /** Confirm one proposal. */
    public function confirmFine(Request $request, Fine $fine)
    {
        $this->authorise();

        abort_unless($fine->import_id !== null, 404);
        abort_unless($fine->status === Fine::PROPOSED, 422, 'This fine has already been decided.');

        /* Nothing becomes owed on a typed row alone. The signed letter is what
           shows the business was told, and it is what would be produced if the
           debt were ever disputed. */
        if (! $fine->hasEvidence()) {
            throw ValidationException::withMessages([
                'evidence' => 'Attach the scanned letter before confirming this fine. '
                            . 'Until it is attached there is nothing to show the business was served.',
            ]);
        }

        $fine->forceFill([
            'status'       => $this->settledStatus($fine),
            'confirmed_by' => $request->user()->id,
            'confirmed_at' => now(),
            'due_date'     => $this->dueDate($fine),
        ])->save();

        return back()->with('status', 'Fine ' . ($fine->reference ?: $fine->id)
            . ' confirmed. It is now owed.');
    }

    /**
     * Attach the letter to a fine that has none - confirmed or not.
     *
     * Separate from updateFine(), which locks the figures once a fine is
     * confirmed: a business already told what it owes should not have
     * that figure quietly edited. Attaching the proof that was missing is
     * not an adjustment to the penalty, though, and it has to stay
     * possible however the fine arrived - typed, loaded from a register,
     * or raised from an inspection - and however long ago it was
     * confirmed with nothing attached. Some of the register's seventeen
     * hundred rows arrived confirmed already, with no scan to show for
     * it; this is how one of those is finished.
     */
    public function attachLetter(Request $request, Fine $fine)
    {
        $this->authorise();

        $request->validate([
            'evidence' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,tif,tiff'],
        ], [
            'evidence.required' => 'Choose the scanned letter to attach.',
            'evidence.max'      => 'That scan is larger than 10 MB. Scan it at a lower resolution.',
            'evidence.mimes'    => 'Attach the letter as a PDF or a scanned image.',
        ]);

        $this->attachEvidence($request, $fine);
        $fine->save();

        return back()->with('status', 'Letter attached to '
            . ($fine->reference ?: 'fine ' . $fine->id) . '.');
    }

    /** Remove a proposal that should not have been loaded. */
    public function destroyFine(Request $request, Fine $fine)
    {
        $this->authorise();

        abort_unless($fine->import_id !== null, 404);
        abort_unless($fine->status === Fine::PROPOSED, 422,
            'A confirmed fine cannot be deleted from here.');

        /* The scan goes with it. Keeping the file for a row nobody can reach
           leaves a letter about a named person sitting in storage for good. */
        if ($fine->hasEvidence()) {
            Storage::disk('local')->delete($fine->evidence_path);
        }

        $fine->delete();

        return back()->with('status', 'Proposal removed.');
    }

    /**
     * Delete a whole register that should never have been loaded.
     *
     * The register was loaded twice - once with its Fines column empty, once
     * with the figures - and the wrong load has to go whole. Removing it row
     * by row is not a recovery plan, which is why the batch was recorded in
     * the first place: see create_fine_imports.
     *
     * What goes: every fine the load created, confirmed or not, with its
     * scanned letter; the premises the load invented, but only those it
     * invented and only while nothing else refers to them; and the uploaded
     * spreadsheet itself, which names owners and their parcels and should
     * not outlive the rows it produced.
     *
     * What does not: a batch anybody has paid against or appealed. Money
     * received and a case answered are not an import's to erase, so those
     * batches stay and the bad rows in them are cancelled one at a time.
     * See FineImport::cannotBeDeletedBecause().
     *
     * Typed to confirm, with a reason, the way an inspection is deleted:
     * seventeen hundred rows must not go on a mis-click.
     */
    public function destroy(Request $request, FineImport $import)
    {
        $this->authorise();

        $data = $request->validate([
            'reason'  => ['required', 'string', 'max:300'],
            'confirm' => ['required', 'in:DELETE'],
        ], [
            'reason.required' => 'Say why this register is being deleted.',
            'confirm.in'      => 'Type DELETE to confirm that the whole register should be removed.',
        ]);

        if ($blocked = $import->cannotBeDeletedBecause()) {
            return back()->withErrors(['reason' => $blocked]);
        }

        /* Trashed rows included: a proposal already removed one at a time is
           still this batch's, and leaving it behind would leave a fine whose
           batch is gone - and an entity that cannot be cleaned up, since the
           database still holds the reference. */
        $fines = $import->fines()->withTrashed()->get(['id', 'entity_id', 'evidence_path']);

        $letters = $fines->pluck('evidence_path')->filter()->unique()->all();
        $file    = $import->stored_path;

        $removedEntities = DB::transaction(function () use ($import, $fines) {
            Fine::withTrashed()->where('import_id', $import->id)->forceDelete();

            $removed = 0;

            /* Chunked because a register runs to hundreds of rows and this is
               a whereIn over the premises they named. */
            foreach ($fines->pluck('entity_id')->unique()->filter()->chunk(500) as $ids) {
                /* The premises this load invented, now holding nothing.
                   Created no earlier than the load itself, so a building the
                   city already knew about - inspected, fined before, entered
                   by an officer - is never swept up with the sheet that
                   mentioned it. A soft-deleted fine counts as a reference:
                   the row is still there and its foreign key still points
                   at the entity. */
                $orphans = Entity::whereIn('id', $ids)
                    ->where('created_at', '>=', $import->created_at)
                    ->whereDoesntHave('fines', fn ($q) => $q->withTrashed())
                    ->whereDoesntHave('inspections')
                    ->get();

                $orphans->each->delete();

                $removed += $orphans->count();
            }

            $import->delete();

            return $removed;
        });

        /* Files last: a deleted file cannot be rolled back, so nothing is
           removed from the disk until the rows are certainly gone. */
        foreach ($letters as $letter) {
            Storage::disk('local')->delete($letter);
        }

        if ($file) {
            Storage::disk('local')->delete($file);
        }

        $message = 'Register "' . $import->filename . '" deleted, with '
                 . number_format($fines->count()) . ' '
                 . \Illuminate\Support\Str::plural('fine', $fines->count()) . '.';

        if ($removedEntities > 0) {
            $message .= ' ' . number_format($removedEntities) . ' premises it had created '
                      . ($removedEntities === 1 ? 'was' : 'were') . ' removed with it.';
        }

        /* The reason cannot be recorded against the batch - the batch is what
           went. So it goes to the log, with who did it and what it cost, which
           is the only place left that outlives the rows. */
        Log::notice('Fine register deleted', [
            'batch'    => $import->id,
            'filename' => $import->filename,
            'fines'    => $fines->count(),
            'premises' => $removedEntities,
            'by'       => $request->user()->id,
            'reason'   => $data['reason'],
        ]);

        $message .= ' Your name and the reason are recorded in the log.';

        return redirect()->route('fine.import.index')->with('status', $message);
    }

    /** The premises ordered demolished, across every batch. */
    public function removals()
    {
        $this->authorise('fine.view');

        return view('fine.import.removals', [
            'fines' => Fine::with('entity')
                ->where('removal_ordered', true)
                ->orderByDesc('proposed_at')
                ->paginate(50),
        ]);
    }

    /**
     * Store the scanned letter, replacing any earlier one.
     *
     * The private disk, not the public one: an enforcement letter names a
     * person, their premises and what they were accused of, and a public
     * path is a public document. It is read back only through show() below,
     * which asks who is looking.
     */
    private function attachEvidence(Request $request, Fine $fine): void
    {
        $file = $request->file('evidence');

        $previous = $fine->evidence_path;

        $fine->forceFill([
            'evidence_path'        => $file->store('fine-evidence', 'local'),
            'evidence_name'        => $file->getClientOriginalName(),
            'evidence_uploaded_at' => now(),
            'evidence_uploaded_by' => $request->user()->id,
        ]);

        /* Deleted only once the replacement is safely stored, and only after
           the new path is on the model - a failed upload must not leave the
           fine pointing at a file that is gone. */
        if ($previous && $previous !== $fine->evidence_path) {
            Storage::disk('local')->delete($previous);
        }
    }

    /**
     * Show the scanned letter to somebody entitled to see it.
     *
     * Inline rather than as a download: the officer is checking that the scan
     * is the right letter, which means reading it on the spot.
     */
    public function evidence(Fine $fine)
    {
        $this->authorise('fine.view');

        abort_unless($fine->hasEvidence(), 404);
        abort_unless(Storage::disk('local')->exists($fine->evidence_path), 404,
            'The scanned letter is recorded but the file is missing from storage.');

        return Storage::disk('local')->response(
            $fine->evidence_path,
            $fine->evidence_name ?: 'letter',
            ['Content-Disposition' => 'inline; filename="'
                . addslashes($fine->evidence_name ?: 'letter') . '"']
        );
    }

    /**
     * Seven days to pay, counted from the day the letter was issued.
     *
     * The register's own issued date is used where it has one, because that is
     * the day the business was told. Where it has none the week runs from
     * confirmation, which is the first day anybody could have been told.
     * A deadline already set by hand is left alone.
     */
    private function dueDate(Fine $fine): string
    {
        if ($fine->due_date) {
            return $fine->due_date->toDateString();
        }

        $from = $fine->issued_on ?? $fine->inspected_on;

        return ($from ? $from->copy() : now())
            ->addDays(FineImporter::PAYMENT_DAYS)
            ->toDateString();
    }

    /** A fine already settled in the sheet stays settled when confirmed. */
    private function settledStatus(Fine $fine): string
    {
        $paid   = (float) $fine->amount_paid;
        $amount = (float) $fine->amount;

        if ($paid > 0 && $amount > 0) {
            return $paid >= $amount ? Fine::PAID : Fine::PART_PAID;
        }

        return Fine::CONFIRMED;
    }

    private function authorise(string $permission = 'fine.confirm'): void
    {
        abort_unless(auth()->user()->can($permission), 403);
    }
}
