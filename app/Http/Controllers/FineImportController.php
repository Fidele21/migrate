<?php

namespace App\Http\Controllers;

use App\Models\Fine;
use App\Models\FineImport;
use App\Services\FineImporter;
use Illuminate\Http\Request;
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

        /* basename() of a stored path is not the name the officer recognises. */
        $batch->update(['filename' => $file->getClientOriginalName()]);

        return redirect()->route('fine.import.show', $batch)
            ->with('status', $batch->fines_created . ' fines proposed from '
                           . number_format($batch->rows_read) . ' rows. Nothing is owed until they '
                           . 'are confirmed.');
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
