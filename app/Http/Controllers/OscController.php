<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Entity;
use App\Models\EntityUpi;
use App\Models\Inspection;
use App\Models\OscAction;
use App\Models\OscPermit;
use App\Services\OscRegister;
use App\Services\PremisesLookup;
use App\Support\BuildingCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The One Stop Center portal.
 *
 * The Center grants the permit. The Inspection Unit reads the file
 * afterwards and says whether what was submitted holds up. Until now
 * those were two offices with one platform between them and no screen
 * where both halves could be seen, so the Center could not answer either
 * of the questions it is actually asked at the counter: has this permit
 * been reviewed, and what became of the files the review refused.
 *
 * Four screens and a parcel page:
 *
 *   PORTAL    the figures and the charts, and what this office owes
 *   PERMITS   the register of what was given out, and loading into it
 *   REVIEWS   desk review status, as done by the Inspectors
 *   ISSUES    the parcels carrying a fine, a removal or a fault
 *   PARCEL    one UPI, whole - every one of the above for that plot
 *
 * All four of the Center's roles - Chief of Urban Planning, Director of
 * OSC, Team Leader and Officer - hold exactly the same rights here, which is
 * how the office asked for it to start. The hierarchy exists in the org
 * chart and not yet in the permissions; when it is wanted, it belongs in
 * RolePermissionSeeder and in the three osc.* permissions, not in a
 * screen quietly hiding a button.
 *
 * Nothing here writes to an inspection, a fine or a report. The Center's
 * record of a review is its own row - see App\Models\OscAction - and the
 * Unit's finding stays exactly as the Unit recorded it.
 */
class OscController extends Controller
{
    public function __construct(private OscRegister $register) {}

    /** Reading the portal. Every screen below but the two that write. */
    private function mayRead(): void
    {
        abort_unless(auth()->user()->can('osc.portal'), 403);
    }

    /* ==============================================================
       The portal
       ============================================================== */

    public function index(Request $request)
    {
        $this->mayRead();

        $filters = OscRegister::filters($request);

        return view('osc.portal', [
            'filters'    => $filters,
            'active'     => collect($filters)->filter()->count(),
            'districts'  => $this->register->districts(),
            'kinds'      => OscPermit::kinds(),
            'categories' => BuildingCategory::all(),
            'zonings'    => config('zoning', []),
            'figures'    => $this->register->figures($filters),
            /* No byKind. The permits-by-type bars came off the dashboard
               - what the work is made of is not a question this office
               puts to this screen, and the permit register answers it
               one tab away, by the same kind, under the same narrowing.
               OscRegister::permitsByKind() went with the panel: nothing
               else called it, and a query kept warm for no reader is
               the thing it is hardest to notice has stopped being
               right. */
            /* The four words a desk review can stand in. The map colours
               its pins by them and its legend names them, so a pin and a
               tab on the review list mean the same thing - read from the
               one place they are defined. */
            'standings'  => OscRegister::STANDINGS,
            'outcomes'   => $this->register->outcomeMix($filters),
            'trend'      => $this->register->monthlyTrend($filters),
            'byDistrict' => $this->register->issuesByDistrict($filters),
            'map'        => $this->register->mapPoints($filters),
            /* One number, not the list it came from. The worklist has a
               screen of its own, one tab away, and the dashboard's job
               is to say whether anything on it has waited too long -
               which the oldest figure answers and six table rows do
               not. See the note on oldestOwed(). */
            'oldest'     => $this->register->oldestOwed($filters),
        ]);
    }

    /* ==============================================================
       The permit register
       ============================================================== */

    public function permits(Request $request)
    {
        $this->mayRead();

        $filters = OscRegister::filters($request);

        return view('osc.permits', [
            'filters'   => $filters,
            'active'    => collect($filters)->filter()->count(),
            'districts' => $this->register->districts(),
            'kinds'     => OscPermit::kinds(),
            'categories' => BuildingCategory::all(),
            'zonings'    => config('zoning', []),
            /* Offered only here: a permit's standing means nothing on
               the review list or the issue register. */
            'standings' => OscPermit::STANDINGS,
            'permits'   => $this->register->permits($filters),
        ]);
    }

    /** The form for loading a permit the Center has given. */
    public function createPermit(Request $request)
    {
        abort_unless(auth()->user()->can('osc.permit.load'), 403);

        /* A UPI may arrive in the address - from the parcel page, where
           an officer has just seen that a plot carries no permit. */
        $upi = trim((string) $request->query('upi', ''));

        return view('osc.permit-new', [
            'kinds'     => OscPermit::kinds(),
            'districts' => $this->register->districts(),
            'upi'       => PremisesLookup::isWholeUpi($upi) ? $upi : '',
            'premises'  => PremisesLookup::isWholeUpi($upi) ? Entity::onParcel($upi) : collect(),
        ]);
    }

    public function storePermit(Request $request)
    {
        abort_unless(auth()->user()->can('osc.permit.load'), 403);

        $data = $request->validate([
            /* The whole parcel, never part of one. Half a UPI matches a
               good part of the city, and a permit filed against a
               fragment is a permit nobody can find again. */
            'upi'                => ['required', 'string', 'max:32', 'regex:' . EntityUpi::PATTERN],
            'permit_number'      => ['required', 'string', 'max:60', Rule::unique('osc_permits', 'permit_number')],
            'kind'               => ['required', Rule::in(array_keys(OscPermit::kinds()))],
            'application_number' => ['nullable', 'string', 'max:60'],
            'applicant'          => ['nullable', 'string', 'max:255'],
            'telephone'          => ['nullable', 'string', 'max:40'],
            'email'              => ['nullable', 'email', 'max:255'],
            'project'            => ['nullable', 'string', 'max:255'],
            'use_type'           => ['nullable', 'string', 'max:80'],
            /* Both nullable: the Center's older files do not always
               state them, and a register that refused a permit for want
               of a zoning code is one that would be kept elsewhere. Both
               checked against the platform's own vocabulary, so the
               register can be grouped by either. */
            'building_category'  => ['nullable', Rule::in(BuildingCategory::all())],
            'zoning'             => ['nullable', Rule::in(array_keys(OscPermit::zonings()))],
            'district'           => ['nullable', 'string', 'max:60'],
            'sector'             => ['nullable', 'string', 'max:60'],
            'cell'               => ['nullable', 'string', 'max:60'],
            'issued_on'          => ['required', 'date', 'before_or_equal:today'],
            /* A permit that expires before it was granted is one of the
               two dates being wrong, and the register would carry it as
               expired for ever. */
            'expires_on'         => ['nullable', 'date', 'after:issued_on'],
            'note'               => ['nullable', 'string', 'max:2000'],
            'permit_file'        => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:8192'],
        ], [
            'upi.regex' => 'A whole UPI is needed — province/district/sector/cell/parcel, '
                         . 'as 1/02/05/03/4745.',
            'permit_number.unique' => 'That permit number is already in the register. '
                                    . 'Search for it rather than loading it twice.',
            'expires_on.after' => 'A permit cannot run out before the day it was given.',
        ]);

        $permit = DB::transaction(function () use ($data, $request) {
            $permit = new OscPermit($data);

            /* Linked to the premises where the parcel carries exactly
               one. Where it carries several - which is ordinary, and the
               reason entity_upis exists - the permit is left on the
               parcel alone rather than attached to whichever building
               happened to be first. Guessing there is how a record gets
               written against the wrong building, and the parcel page
               shows every premises on the plot regardless. */
            $standing = Entity::onParcel($data['upi']);

            if ($standing->count() === 1) {
                $only = $standing->first();
                $permit->entity_id = $only->id;
                $permit->district ??= $only->district;
                $permit->sector   ??= $only->sector;
                $permit->cell     ??= $only->cell;
            }

            $permit->loaded_by = auth()->id();
            $permit->save();

            /* The file after the row, because its directory is named
               after the permit's own id. The local disk, never the
               public one: a permit names an owner and a plot. */
            if ($request->hasFile('permit_file')) {
                $file = $request->file('permit_file');
                $permit->forceFill([
                    'file_path' => $file->store('osc/permits/' . $permit->id, 'local'),
                    'file_name' => $file->getClientOriginalName(),
                ])->save();
            }

            return $permit;
        });

        return redirect()
            ->route('osc.upi', ['upi' => $permit->upi])
            ->with('status', 'Permit ' . $permit->permit_number . ' is in the register.');
    }

    /** The loaded permit itself, served through the application. */
    public function permitFile(OscPermit $permit)
    {
        $this->mayRead();

        abort_unless($permit->hasFile(), 404, 'No copy of this permit was loaded.');
        abort_unless(Storage::disk('local')->exists($permit->file_path), 404,
            'The copy of this permit is no longer on file.');

        return Storage::disk('local')->response(
            $permit->file_path,
            $permit->file_name ?: ('permit-' . $permit->permit_number . '.pdf')
        );
    }

    /**
     * The signed copy of an enforcement letter, for this portal.
     *
     * The Unit's own route for this gates on the document policy, which
     * no OSC office passes and none should: they hold no document
     * permission at all, deliberately. But a letter that has been
     * signed, stamped and scanned has already been served on the owner,
     * and the owner brings it to this counter - "what is this fine on
     * my plot" is the question the portal exists to answer.
     *
     * So the same file is served here behind this portal's own gate,
     * and only ever where a scan exists. A letter still in draft or
     * standing with a reviewer has none, and is none of this office's
     * business until it has gone out.
     */
    public function letterScan(Document $letter)
    {
        $this->mayRead();

        abort_unless($letter->hasScan(), 404,
            'No signed copy of this letter has been uploaded.');

        return Storage::disk($letter->scanDisk())->response(
            $letter->scan_path,
            basename($letter->scan_path),
            [
                /* Cached by the officer's own browser and nothing in
                   between, exactly as the Unit's own route serves it -
                   a shared cache holding a signed letter would undo the
                   point of serving it privately. */
                'Cache-Control' => 'private, max-age=3600, no-transform',
            ]
        );
    }

    /* ==============================================================
       Desk review status
       ============================================================== */

    public function reviews(Request $request)
    {
        $this->mayRead();

        $filters = OscRegister::filters($request);

        /* One of three states, or all of them - and "all" here already
           means every incompliant review, never a compliant one; see
           OscRegister::STANDINGS. The key appears in the address, so it
           is part of this screen's contract: an officer working the
           files still to answer can bookmark ?standing=owed and come
           back to it. An unrecognised word is read as "all" rather than
           refused - a stale bookmark should show the register, not an
           error. */
        $standing = $request->query('standing');
        $standing = array_key_exists((string) $standing, OscRegister::STANDINGS) ? $standing : null;

        return view('osc.reviews', [
            'filters'   => $filters,
            'active'    => collect($filters)->filter()->count(),
            'districts' => $this->register->districts(),
            'kinds'     => OscPermit::kinds(),
            'categories' => BuildingCategory::all(),
            'zonings'    => config('zoning', []),
            'standings' => OscRegister::STANDINGS,
            'standing'  => $standing,
            'counts'    => $this->register->standingCounts($filters),
            /* Counted rather than summed from the three states above,
               even though it is now their sum - see the note on
               OscRegister::standingQuery(). Asked of the database
               independently on purpose: this is the figure the list
               below it pages, so if the three ever stop adding up to it
               the strip says so on the screen instead of hiding it in
               an arithmetic nobody can see. Which is how the last one
               was found. */
            'total'     => $this->register->standingQuery($filters, null)->count(),
            'reviews'   => $this->register->deskReviews($filters, $standing),
        ]);
    }

    /**
     * The same list as a spreadsheet.
     *
     * CSV with a byte order mark rather than through a library, exactly
     * as the fine register is exported: Excel opens it, the Center can
     * sort and total it in a meeting, and it needs no dependency on a
     * host where composer cannot run. The mark is not decoration -
     * without it Excel reads the file as Latin-1 and every Kinyarwanda
     * name with an apostrophe comes out wrong.
     *
     * The narrowing and the tab in force come along, because the sheet
     * somebody asks for is the list they are looking at. Columns in the
     * order the screen draws them, and the same values: a figure that
     * disagrees with the screen it was exported from is worse than no
     * export at all.
     */
    public function reviewsExport(Request $request): StreamedResponse
    {
        $this->mayRead();
        abort_unless(auth()->user()->can('export.excel'), 403);

        $filters = OscRegister::filters($request);

        $standing = $request->query('standing');
        $standing = array_key_exists((string) $standing, OscRegister::STANDINGS) ? $standing : null;

        $rows = $this->register->deskReviewRows($filters, $standing);

        $name = 'OSC-Desk-Reviews-'
              . ($standing ? strtolower(OscRegister::STANDINGS[$standing]) . '-' : '')
              . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');

            /* Excel reads a file without this as Latin-1. */
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'No', 'UPI', 'Owner', 'Project', 'Type of permit',
                'Application number', 'Building category', 'Zoning',
                'Reviewed', 'Status', 'Actions recorded',
            ]);

            foreach ($rows as $n => $review) {
                fputcsv($out, [
                    $n + 1,
                    $review->entity?->upiList()[0] ?? '—',
                    $review->entity?->owner ?: '—',
                    $review->oscPermit?->project ?: ($review->entity?->fullName() ?: '—'),
                    config('construction.desk_review_kinds.' . $review->stage,
                        $review->oscPermit?->kindLabel() ?: '—'),
                    $review->application_number ?: ($review->oscPermit?->application_number ?: '—'),
                    $review->building_category ?: ($review->oscPermit?->building_category ?: '—'),
                    implode(', ', $review->entity?->zoningList() ?? []) ?: '—',
                    $review->inspection_date?->format('Y-m-d') ?: '—',
                    OscRegister::STANDINGS[$review->oscStanding] ?? ucfirst($review->oscStanding),
                    (int) $review->osc_actions_count,
                ]);
            }

            fclose($out);
        }, $name, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /** The form for reporting what was done about a refused file. */
    public function reportForm(Inspection $inspection)
    {
        abort_unless(auth()->user()->can('osc.action.record'), 403);

        $this->mustBeADeskReview($inspection);

        return view('osc.report', [
            /* No inspector. The reviewer is not named anywhere in this
               portal - see the note at the head of
               osc/reviews.blade.php - so loading the user behind the
               review would be a query for something nothing draws. */
            'review'  => $inspection->load(['entity.upis', 'oscActions.actor']),
            'permit'  => $this->permitFor($inspection),
            'actions' => OscAction::ACTIONS,
        ]);
    }

    public function storeAction(Request $request, Inspection $inspection)
    {
        abort_unless(auth()->user()->can('osc.action.record'), 403);

        $this->mustBeADeskReview($inspection);

        /* One row settles one review - see the note on OscAction. A
           review already answered since its current decision has
           nothing left for this form to add. */
        abort_if($inspection->answeredSinceTheDecision(), 403,
            'This review already has a decision on record.');

        $data = $request->validate([
            'action'   => ['required', Rule::in(OscAction::codes())],
            /* A length floor, not a formality. What this table is for is
               the answer to "what became of the files we refused", and
               "done" is not an answer to it. */
            'detail'   => ['required', 'string', 'min:15', 'max:4000'],
            'acted_on' => ['required', 'date', 'before_or_equal:today'],
        ], [
            'detail.min' => 'Say what was actually done — this is the record of it.',
        ]);

        $permit = $this->permitFor($inspection);

        $action = OscAction::create([
            'inspection_id' => $inspection->id,
            'permit_id'     => $permit?->id,
            /* The parcel as the premises records it, copied so the UPI
               search reaches this row directly. */
            'upi'           => $inspection->entity?->upiList()[0] ?? null,
            'action'        => $data['action'],
            'detail'        => $data['detail'],
            'acted_on'      => $data['acted_on'],
            /* Always, now: the choice is between two decisions and both
               settle the matter - see OscAction::ACTIONS. There is no
               interim report left for this column to distinguish. */
            'resolved'      => true,
            'actor_id'      => auth()->id(),
            /* The office held at the moment of acting, stored rather
               than derived - the same reason a signature stores it. A
               later change of post must not rewrite who answered for
               this file. */
            'actor_role'    => auth()->user()->roleForRecord(),
        ]);

        return redirect()
            ->route('osc.reviews')
            ->with('status', $action->label() . ' recorded against '
                 . ($inspection->entity?->fullName() ?: 'the review') . '.');
    }

    /* ==============================================================
       Parcels carrying something
       ============================================================== */

    public function issues(Request $request)
    {
        $this->mayRead();

        $filters = OscRegister::filters($request);

        return view('osc.issues', [
            'filters'    => $filters,
            'active'     => collect($filters)->filter()->count(),
            'districts'  => $this->register->districts(),
            /* Zoning but no category, and no dates: a building
               category belongs to what was built and to the review of
               it, and an issue is a state a parcel is in now rather
               than an event with a date. See the notes on
               OscRegister::issueQuery(). */
            'zonings'    => config('zoning', []),
            'issueKinds' => OscRegister::ISSUE_KINDS,
            'issues'     => $this->register->issues($filters),
            'figures'    => $this->register->figures($filters),
        ]);
    }

    /* ==============================================================
       One parcel, and the way to it
       ============================================================== */

    /**
     * The search box on every screen in the portal.
     *
     * A whole UPI goes straight to that parcel. Anything else - half a
     * parcel number, an owner, a permit number, a premises name - comes
     * back as the parcels it could mean, because sending an officer to a
     * plot the platform guessed at is how the wrong plot gets acted on.
     */
    public function search(Request $request)
    {
        $this->mayRead();

        $term = trim((string) $request->query('upi', $request->query('q', '')));

        if (PremisesLookup::isWholeUpi($term)) {
            return redirect()->route('osc.upi', ['upi' => $term]);
        }

        $candidates = $this->register->candidates($term);

        /* Exactly one parcel answers: there is nothing to choose
           between, so go there. */
        if ($candidates->count() === 1) {
            return redirect()->route('osc.upi', ['upi' => $candidates->first()]);
        }

        return view('osc.search', [
            'term'       => $term,
            /* Described rather than listed: a column of parcel numbers
               is not a choice anybody can make. */
            'candidates' => $this->register->describeCandidates($candidates),
        ]);
    }

    /** One UPI, whole. */
    public function upi(string $upi)
    {
        $this->mayRead();

        abort_unless(PremisesLookup::isWholeUpi($upi), 404,
            'A whole UPI is needed — 1/02/05/03/4745.');

        return view('osc.upi', $this->register->upiFile($upi) + [
            'mayLoad'   => auth()->user()->can('osc.permit.load'),
            'mayReport' => auth()->user()->can('osc.action.record'),
        ]);
    }

    /* ==============================================================
       Shared
       ============================================================== */

    /**
     * This portal answers sealed desk reviews and nothing else.
     *
     * A 404 rather than a 403: the Center has no business reporting on a
     * site inspection at all, so the address is not a thing that exists
     * for it rather than a thing it is refused.
     *
     * The seal is the same gate every list in the portal reads through -
     * see OscRegister::reviewQuery(). An unsealed review is not on any
     * of those lists, so this address can only be reached by guessing
     * at an id; refusing it here is what stops the office recording an
     * answer to a finding that can still be signed the other way.
     */
    private function mustBeADeskReview(Inspection $inspection): void
    {
        abort_unless($inspection->type_code === 'desk_review', 404,
            'Only a desk review is answered from this portal.');

        abort_unless($inspection->hasSealedReport(), 404,
            'This review has not been signed off by the Inspection Unit yet.');
    }

    /** The permit a review examined, where the register holds it. */
    private function permitFor(Inspection $inspection): ?OscPermit
    {
        if (filled($inspection->permit_number)) {
            $byNumber = OscPermit::where('permit_number', $inspection->permit_number)->first();

            if ($byNumber) {
                return $byNumber;
            }
        }

        $upis = $inspection->entity?->upiList() ?? [];

        return $upis
            ? OscPermit::whereIn('upi', $upis)->orderByDesc('issued_on')->first()
            : null;
    }
}
