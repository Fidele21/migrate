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

        $user = request()->user();

        return view('fine.import.index', [
            /* Every count on this screen is the district's own, and a
               batch with nothing of theirs in it is not listed at all.
               A register arrives as one city-wide sheet, so a district
               secretary's batch row says how many of those rows are
               theirs - not how large the sheet was. */
            'batches' => FineImport::with('user')
                ->withCount([
                    'fines'                    => fn ($q) => $this->scoped($q, $user),
                    'fines as proposed_count'  => fn ($q) => $this->scoped($q, $user)
                                                    ->where('status', Fine::PROPOSED),
                    'fines as confirmed_count' => fn ($q) => $this->scoped($q, $user)
                                                    ->whereNot('status', Fine::PROPOSED),
                ])
                ->when(! $this->readsEveryDistrict($user), fn ($q) => $q
                    ->whereHas('fines', fn ($f) => $this->scoped($f, $user)))
                ->latest()->get(),

            /* Only the City of Kigali's own Secretary loads a register:
               the sheet covers all three districts at once, and an
               office that can see one of them cannot check what it
               brought in. A district secretary types a fine in and
               confirms the rows that are theirs. */
            'mayLoadRegister' => $this->readsEveryDistrict($user),

            /* The districts the typed-in form may name - their own, for
               a secretary posted to one, so the form cannot record a
               fine they would not then be able to see. */
            'districts' => $this->readsEveryDistrict($user)
                ? array_keys(config('kigali'))
                : \App\Models\District::where('id', $user->district_id)->orderBy('name')
                    ->pluck('name')->all(),

            /* For the fault select on the "type one in" form, so a fine
               typed by hand rests on the schedule's own wording rather
               than whatever an officer happens to type. */
            'faults' => Fault::where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'title']),

            /* How many decisions the register holds more than once, so the
               officer is told rather than having to go looking. */
            'duplicateCount' => $this->duplicateCount($user),
        ]);
    }

    public function store(Request $request, FineImporter $importer)
    {
        $this->authorise();

        /* See 'mayLoadRegister' in index(). The sheet is the whole
           city's, and half of what loading it means is reading the
           report it produces - rows skipped, premises invented, figures
           refused - across every district it touched. */
        abort_unless($this->readsEveryDistrict($request->user()), 403,
            'A register covers all three districts, so it is loaded by the City of Kigali\'s '
            . 'Secretary. Record a fine for your own district by typing it in below.');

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

        /* Their own district, whatever the form posted. The select
           offers a district secretary only the one they keep - see
           'districts' in index() - and this is the same answer given on
           the server, because a fine typed into another district would
           be recorded and then be invisible to the officer who typed
           it, and to that district's own desk it would simply appear. */
        if (! $this->readsEveryDistrict($request->user())) {
            $own = \App\Models\District::find($request->user()->district_id)?->name;

            if ($own === null || \App\Services\FineImporter::flatten($data['district'])
                                 !== \App\Services\FineImporter::flatten($own)) {
                return back()->withErrors([
                    'district' => 'You keep ' . ($own ?: 'no') . ' district\'s register, so a fine '
                                . 'can only be recorded for ' . ($own ?: 'it') . '.',
                ], 'manual')->withInput();
            }
        }

        /* The faults are selected by id; FineImporter::recordOne() matches
           them by title, the same way a sheet's own text cell is matched -
           so the exact titles of what was picked are what it is given. */
        $data['faults'] = Fault::whereIn('id', $data['faults'])->pluck('title')->implode(', ');

        /* The same letter, served on the same premises, is one decision.
           Nothing used to stop it being typed a second time: the importer
           compared a sheet against itself and never against the register,
           so a letter already loaded could be entered again by hand. The
           officer is shown what is already there and has to say they mean
           it. See check(), which is where to look before typing at all. */
        if (! $request->boolean('record_anyway') && ($clash = $this->alreadyRecorded($data))) {
            return back()->withErrors(['manual' => $this->clashMessage($clash)], 'manual')->withInput();
        }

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

        /* The batch read through the district the officer keeps: one
           call, used for the list, every total and the check below, so
           a figure on this page can never count a row the list does not
           show. For the City's own Secretary it narrows nothing. */
        $mine = fn () => $this->scoped($import->fines(), $request->user());

        /* A batch holding nothing of theirs is not this officer's batch
           to open at all - 404 rather than an empty page, because an
           empty page still says how many rows another district loaded
           and when. */
        abort_unless($mine()->exists(), 404);

        $status = $request->query('status', 'all');

        $fines = $mine()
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
                'all'       => $mine()->count(),
                'proposed'  => $mine()->where('status', Fine::PROPOSED)->count(),
                'confirmed' => $mine()->whereNot('status', Fine::PROPOSED)->count(),
                'removals'  => $mine()->where('removal_ordered', true)->count(),
                'nil'       => $mine()->where('amount', '<=', 0)->count(),
                /* What stands between this batch and being collectable. */
                'unevidenced' => $mine()->whereNull('evidence_path')->count(),
                'ready'       => $mine()->where('status', Fine::PROPOSED)
                                    ->whereNotNull('evidence_path')->count(),
                'owed'      => (float) $mine()->whereNot('status', Fine::PROPOSED)->sum('amount'),
                'paid'      => (float) $mine()->sum('amount_paid'),
            ],
            /* Null where the whole batch may still be deleted. The screen
               says which it is rather than offering a button that refuses:
               see FineImport::cannotBeDeletedBecause(). A district
               secretary is told the same thing destroy() would tell
               them: a register goes whole or not at all, and a sheet
               spanning three districts is not one district's to drop. */
            'deleteBlocked' => $this->readsEveryDistrict($request->user())
                ? $import->cannotBeDeletedBecause()
                : 'A register covers all three districts, so it is deleted by the City of '
                  . 'Kigali\'s Secretary. Remove a row of your own one at a time.',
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
        $this->authoriseFine($fine);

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

        /* The district's own proposals, not the sheet's. Confirming a
           batch is the same act repeated, so it reaches exactly the
           rows the batch screen listed - a district secretary pressing
           it confirms their district and leaves the rest standing. */
        $proposals = $this->scoped($import->fines(), $request->user())
            ->where('status', Fine::PROPOSED);

        foreach ($proposals->get() as $fine) {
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
        $this->authoriseFine($fine);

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
        $this->authoriseFine($fine);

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
        $this->authoriseFine($fine);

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

        /* A register goes whole, and a sheet covering three districts is
           not one district's to drop - see 'deleteBlocked' in show(),
           which tells a district secretary the same thing before they
           reach for it. */
        abort_unless($this->readsEveryDistrict($request->user()), 403,
            'A register covers all three districts, so it is deleted by the City of Kigali\'s '
            . 'Secretary. Remove a row of your own one at a time.');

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

    /**
     * Check the register before recording anything.
     *
     * The question an officer actually has, holding a letter, is not "what
     * is in batch 4" but "is this one already in here" - and there was
     * nowhere to ask it. The register was searchable one batch at a time,
     * from inside that batch, which is no use to somebody who does not know
     * which load a letter came in on, or whether it came in at all.
     *
     * So: one box, searched across every fine however it arrived - loaded
     * from a sheet, typed in, or raised from an inspection - by letter
     * reference, UPI, owner or telephone. What comes back says what the
     * register holds and what is left to do with it: a proposal still wants
     * reviewing and confirming, a confirmed fine wants nothing, and nothing
     * found means it is safe to record.
     *
     * Read-only, so fine.view governs it: the Recovery Officer matching a
     * payment to a letter has the same question. Recording from the result
     * is still fine.confirm, and the screen only offers it to those who
     * hold that.
     */
    public function check(Request $request)
    {
        $this->authorise('fine.view');

        $term  = trim((string) $request->query('q', ''));
        $fines = null;

        if ($term !== '') {
            $like = '%' . $term . '%';

            $fines = $this->scoped(Fine::with(['entity', 'import']), $request->user())
                ->where(fn ($w) => $w
                    ->where('case_reference', 'like', $like)
                    ->orWhere('reference', 'like', $like)
                    ->orWhereHas('entity', fn ($e) => $e
                        ->where('upi', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('owner', 'like', $like)
                        ->orWhere('telephone', 'like', $like)))
                /* Proposals first: those are the ones with work left in
                   them, and the officer searched because something is to be
                   done. */
                ->orderByRaw("CASE WHEN status = ? THEN 0 ELSE 1 END", [Fine::PROPOSED])
                ->orderByDesc('id')
                ->paginate(25)
                ->withQueryString();
        }

        return view('fine.import.check', [
            'term'        => $term,
            'fines'       => $fines,
            'mayRegister' => $request->user()->can('fine.confirm'),
        ]);
    }

    /**
     * The same decision recorded more than once.
     *
     * The importer only ever compared a sheet against itself, so a register
     * loaded twice - or a letter typed in that a sheet had already brought -
     * passed every check there was. This is the list that lets those be
     * found and cleaned, grouped by what makes two fines the same decision
     * rather than by anything as crude as an identical row.
     *
     * Nothing is deleted here by itself. Each copy is shown for what it is,
     * and a proposal can be removed from the group; a confirmed fine is
     * left to be cancelled properly, with a reason, from the fine itself.
     * See Fine::duplicateKey().
     */
    public function duplicates(Request $request)
    {
        $this->authorise('fine.view');

        $keys = $this->duplicateKeys($request->user());

        /* Hydrated only for the rows that turned out to be duplicates: the
           passes above read the register five columns at a time, and
           reading it again with every premises attached would be waste. */
        $groups = $this->scoped(Fine::with(['entity', 'import']), $request->user())
            ->whereIn('id', $keys->flatten()->all())
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Fine $fine) => $fine->duplicateKey())
            ->sortByDesc(fn ($rows) => $rows->count());

        return view('fine.import.duplicates', [
            'groups' => $groups,
            /* What cleaning the list would actually remove. */
            'copies' => $groups->sum(fn ($rows) => $rows->count() - 1),
        ]);
    }

    /** The premises ordered demolished, across every batch. */
    public function removals()
    {
        $this->authorise('fine.view');

        return view('fine.import.removals', [
            'fines' => $this->scoped(Fine::with('entity'), auth()->user())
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
        $this->authoriseFine($fine, 'fine.view');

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

    /**
     * The fines this officer is allowed to see.
     *
     * The same rule FineController applies: whoever cannot see every
     * district sees their own. A search ignoring it would answer "is this
     * letter already recorded" with somebody else's district.
     */
    private function scoped($query, \App\Models\User $user)
    {
        if (! $this->readsEveryDistrict($user)) {
            $query->where('fines.district_id', $user->district_id);
        }

        return $query;
    }

    /**
     * Does this officer read every district's register, or one?
     *
     * The City of Kigali's Secretary holds inspection.view.all and a
     * District Secretary holds inspection.view.district in its place -
     * that one line is the whole difference between the two offices,
     * and it is asked here rather than at the dozen places that narrow
     * by it. An area cannot be written as a permission, so the area
     * itself is the account's own district_id; this only says whether
     * to look at it.
     *
     * The permission rather than User::isCityWide(), for the same
     * reason SecretaryController::keepsWholeRegistry() asks it this
     * way: a district_id left on a city Secretary's account by the
     * accounts form that bound neither secretary role would narrow the
     * office that loads the register to one district of the sheet it
     * had just loaded.
     */
    private function readsEveryDistrict(\App\Models\User $user): bool
    {
        return $user->can('inspection.view.all');
    }

    /**
     * Is this fine in the register this officer keeps?
     *
     * The permission each of these actions already asked for, plus the
     * question a permission cannot answer. The list narrows, and this
     * narrows the act - a confirmation or an attached letter reached by
     * URL from another district's row is the one way past a scoped
     * list, and confirming a fine is what makes it owed.
     *
     * A fine whose district the register never recorded - a row loaded
     * with that column blank - belongs to no district desk and stays
     * with the City's own Secretary, who can see it.
     */
    private function authoriseFine(Fine $fine, string $permission = 'fine.confirm'): void
    {
        $this->authorise($permission);

        $user = auth()->user();

        abort_unless($this->readsEveryDistrict($user) || $user->coversDistrict($fine->district_id), 403,
            'That fine is recorded in another district\'s register.');
    }

    /**
     * How many rows record each decision, across the whole register.
     *
     * Read in chunks and reduced to a tally as it goes: a count, keyed by
     * the decision, and never the rows themselves. The Secretary confirms
     * fines in every district, so for that office this pass covers the
     * whole register at once - and reading all of it into memory to print
     * one badge on the loading page exhausted PHP's memory limit, which is
     * how a page that mostly lists batches came to fail outright. Narrowed
     * to a single district it had survived, which is why it failed for the
     * Secretary alone. Five columns, no relations, one chunk held at a
     * time. See Fine::duplicateKey() for what makes two fines the same.
     *
     * @return array<string, int>
     */
    private function duplicateTally(\App\Models\User $user): array
    {
        $tally = [];

        $this->scoped(Fine::query(), $user)
            ->select(['id', 'entity_id', 'case_reference', 'inspected_on', 'amount'])
            ->chunkById(1000, function ($rows) use (&$tally) {
                foreach ($rows as $fine) {
                    $key = $fine->duplicateKey();

                    $tally[$key] = ($tally[$key] ?? 0) + 1;
                }
            });

        return $tally;
    }

    /** How many decisions the register holds more than once. */
    private function duplicateCount(\App\Models\User $user): int
    {
        return count(array_filter($this->duplicateTally($user), fn (int $n) => $n > 1));
    }

    /**
     * The ids of the fines making up each decision recorded more than once.
     *
     * A second pass over the register, keeping ids only for the decisions
     * the first pass found more than once - so the duplicate list costs
     * memory in proportion to the duplicates, not to the register.
     *
     * @return \Illuminate\Support\Collection<string, array<int, int>>
     */
    private function duplicateKeys(\App\Models\User $user): \Illuminate\Support\Collection
    {
        $repeated = array_filter($this->duplicateTally($user), fn (int $n) => $n > 1);

        if ($repeated === []) {
            return collect();
        }

        $groups = [];

        $this->scoped(Fine::query(), $user)
            ->select(['id', 'entity_id', 'case_reference', 'inspected_on', 'amount'])
            ->chunkById(1000, function ($rows) use (&$groups, $repeated) {
                foreach ($rows as $fine) {
                    $key = $fine->duplicateKey();

                    if (isset($repeated[$key])) {
                        $groups[$key][] = $fine->id;
                    }
                }
            });

        return collect($groups);
    }

    /**
     * Is this letter already recorded against this premises?
     *
     * The letter reference is the only thing strong enough to answer that
     * at the moment of typing: the premises may be spelled differently and
     * the figure may since have been corrected, but a letter reference is
     * the city's own identifier for the decision. Where none was typed
     * there is nothing to compare and the officer is not nagged - check()
     * is where that case is looked at properly.
     */
    private function alreadyRecorded(array $data): ?Fine
    {
        $reference = trim((string) ($data['letter_reference'] ?? ''));
        $upi       = trim((string) ($data['upi'] ?? ''));
        $owner     = trim((string) ($data['owner'] ?? ''));

        if ($reference === '' || ($upi === '' && $owner === '')) {
            return null;
        }

        return Fine::with(['entity', 'import'])
            ->where('case_reference', $reference)
            ->where(fn ($w) => $w
                ->when($upi !== '', fn ($q) => $q
                    ->orWhereHas('entity', fn ($e) => $e->where('upi', $upi)))
                ->when($owner !== '', fn ($q) => $q
                    ->orWhereHas('entity', fn ($e) => $e->where('owner', $owner))))
            ->first();
    }

    /** What to tell an officer who has just retyped a letter already held. */
    private function clashMessage(Fine $fine): string
    {
        return 'Letter ' . $fine->case_reference . ' is already recorded against '
             . ($fine->entity?->owner ?: $fine->entity?->name ?: 'this premises')
             . ' - ' . ($fine->import ? 'loaded from ' . $fine->import->filename : 'recorded in the platform')
             . ', ' . number_format((float) $fine->amount) . ' RWF, '
             . str_replace('_', ' ', $fine->status) . '. '
             . ($fine->status === Fine::PROPOSED
                 ? 'Open it from Check the register and confirm it there, rather than recording it twice. '
                 : 'Nothing more is needed for it. ')
             . 'If this really is a second fine on the same letter, tick "Record it anyway" and submit again.';
    }

    private function authorise(string $permission = 'fine.confirm'): void
    {
        abort_unless(auth()->user()->can($permission), 403);
    }
}
