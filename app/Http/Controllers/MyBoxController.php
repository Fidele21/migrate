<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\FineAppeal;
use App\Models\Inspection;

/**
 * My Box — a person's own workspace.
 *
 * Everything on this desk, in one place: inspections still in draft,
 * reports and letters awaiting this person's action, work they have
 * sent onward, and what has come back for revision.
 *
 * What appears depends on the permissions held, so an Inspector sees
 * their drafts and returned work while a Chief Inspector sees documents
 * awaiting signature.
 */
class MyBoxController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $has  = fn (string $p) => $user->can($p);

        $filters = [
            'district' => request()->query('district'),
            'sector'   => request()->query('sector'),
            'cell'     => request()->query('cell'),
            'type'     => request()->query('type'),
            'upi'      => trim((string) request()->query('upi', '')),
            'from'     => request()->query('from'),
            'to'       => request()->query('to'),
        ];
        $active = collect($filters)->filter()->count();

        /* The one place both kinds of query narrow by the same facts.
           An Inspection is narrowed directly; a Document has none of
           these itself and is narrowed through the inspection it rests
           on - so a document resting on no inspection (a closure notice
           raised with nothing to inspect, in particular) drops out of
           view the moment any filter is chosen, and stays visible with
           none chosen, exactly as before this existed. */
        $onInspection = function ($q) use ($filters) {
            if ($filters['district']) {
                $q->whereHas('entity', fn ($e) => $e->where('district', $filters['district']));
            }
            if ($filters['sector']) {
                $q->whereHas('entity', fn ($e) => $e->where('sector', $filters['sector']));
            }
            if ($filters['cell']) {
                $q->whereHas('entity', fn ($e) => $e->where('cell', $filters['cell']));
            }
            if ($filters['type']) {
                $q->where('type_code', $filters['type']);
            }
            if ($filters['upi']) {
                $q->whereHas('entity', fn ($e) => $e->where('upi', 'like', "%{$filters['upi']}%"));
            }
            if ($filters['from']) {
                $q->whereDate('inspection_date', '>=', $filters['from']);
            }
            if ($filters['to']) {
                $q->whereDate('inspection_date', '<=', $filters['to']);
            }
        };

        $onDocument = function ($q) use ($filters, $onInspection) {
            if (array_filter($filters)) {
                $q->whereHas('inspection', $onInspection);
            }
        };

        /* ---- Inspections ----
           Work this officer was on, not work their account typed in. Two
           officers who inspect a premises together both edit the record
           and both sign the report, so it belongs on both their desks. */
        $myDrafts = Inspection::with('entity')
            ->forOfficer($user)
            ->where('status', 'draft')
            ->tap($onInspection)
            ->orderByDesc('updated_at')->get();

        $myCompleted = Inspection::with('entity')
            ->forOfficer($user)
            ->where('status', 'completed')
            ->tap($onInspection)
            ->orderByDesc('inspection_date')->limit(20)->get();

        /* ---- Documents, where the table exists ---- */
        $awaiting         = collect();
        $awaitingByType   = collect();
        $returned         = collect();
        $myDocumentDrafts = collect();
        $sentOn           = collect();
        $signed           = collect();
        $statuses         = [];
        $closureOnly      = false;

        if (class_exists(Document::class) && \Schema::hasTable('documents')) {

            /* Which stages this person answers for, and the Mayors'
               own narrower case, are stated once on the model - see
               Document::scopeAwaitingAction(), which App\Services\Workload
               reads to build the queue itself. Worked out again here
               only because the view reports it: a reader with no review
               stage at all is shown a different page, not an empty
               table. */
            $statuses = [];
            if ($has('document.verify.district')) $statuses[] = Document::PENDING_DIRECTOR;
            if ($has('document.verify.city'))     $statuses[] = Document::PENDING_SENIOR;
            if ($has('document.approve'))         $statuses[] = Document::PENDING_CHIEF;
            if ($has('letter.reference'))         $statuses[] = Document::APPROVED;

            $closureTypes = collect([
                'closure_permanent' => 'document.approve.closure.permanent',
                'closure_temporary' => 'document.approve.closure.temporary',
            ])->filter(fn ($permission) => $has($permission))->keys()->all();

            $closureOnly = ! $has('document.approve') && $closureTypes !== [];

            /* And the drafts they have not yet submitted, said plainly. */
            $myDocumentDrafts = Document::with('inspection.entity')
                ->where('created_by', $user->id)
                ->where('status', Document::DRAFT)
                ->tap($onDocument)
                ->orderByDesc('updated_at')->get();

            $sentOn = Document::with('inspection.entity')
                ->where('created_by', $user->id)
                ->whereIn('status', [
                    Document::PENDING_DIRECTOR, Document::PENDING_SENIOR, Document::PENDING_CHIEF,
                ])->tap($onDocument)->orderByDesc('submitted_at')->get();

            $signed = Document::whereHas('signatures', fn ($q) => $q->where('signer_id', $user->id))
                ->tap($onDocument)
                ->orderByDesc('approved_at')->limit(15)->get();
        }

        /* What is on this desk, asked once.
           ------------------------------------------------------------
           These queues used to be built here, and the counting that
           feeds the topbar badge and the dashboard's Inbox button was
           written separately in each of those places. The three
           disagreed on the same desk: 20 in the topbar, 42 on the
           dashboard, thirty-three rows here. The pairing rule - a
           report and the letter it is sealed with are one piece of
           work - lived only in this controller, so nothing else could
           see it.

           It lives in App\Services\Workload now, which the badges read
           too. This page passes its filter bar in; the badges pass
           nothing, because a badge reports the whole desk rather than
           what a reader has narrowed their page to. */
        $desk = app(\App\Services\Workload::class)->desk($user, $onDocument, $onInspection);

        $toSign      = $desk['toSign'];
        $awaiting    = $desk['awaiting'];
        $lettersOwed = $desk['lettersOwed'];
        $returned    = $desk['returned'];

        /* The siting question, answered for the whole desk at once.
           ------------------------------------------------------------
           The queues print what the inspection team decided, and that
           is Inspection::band(), which asks hasSitingViolation() of
           every row it is given. Asked one row at a time that is a
           query per petrol station, for a single column. */
        $this->applySitingVerdicts(
            collect([
                $toSign->pluck('report.inspection'),
                $awaiting->pluck('inspection'),
                $lettersOwed->pluck('inspection'),
            ])->flatten()->filter()->unique('id')->values()
        );

        /* The review queue, banded and ordered like the other two.
           ------------------------------------------------------------
           It was a flat table in submission order under a row of
           counting chips, which is two ways of saying the same thing
           and neither of them the useful one: the chips said how much
           of the pile was petrol stations, and the table said nothing
           at all about what had been sitting longest. Everything
           waiting to be reviewed now reads the way the signature queue
           does - banded by the kind of inspection, longest wait first
           within each band and across them, with the wait printed on
           the row.

           Built after the pairing above, which takes rows out of
           $awaiting: a breakdown counted before it would not add up to
           the table underneath it.

           The wait begins when the document was submitted, which is the
           moment it became this reader's to act on. A closure notice
           raised with no inspection behind it has no submission date
           of its own to fall back on and sorts last, under "Other". */
        $awaitingRows = $awaiting->map(fn (Document $d) => [
            'document' => $d,
            'since'    => $d->submitted_at,
        ]);

        $awaitingByType = $this->byTypeAndOldest(
            $awaitingRows, fn (array $r) => $this->bandFor($r['document']->inspection)
        );

        /* The signature queue, by inspection type and longest wait first.
           ------------------------------------------------------------
           A flat list in no particular order asks the reader to find
           the oldest case themselves, and the oldest case is the whole
           reason the list exists. So the row that has waited longest
           leads its group, and the group holding the longest wait leads
           the table - a Director opening this meets the thing that has
           been sitting longest, whatever kind of inspection it is.

           Grouped by type because the work is not interchangeable: a
           petrol station and a desk review are read against different
           checklists, and an officer going through a queue does it one
           kind at a time. The type is read off the inspection, and a
           document resting on none is grouped as "Other" rather than
           dropped. */
        $toSign = $this->byTypeAndOldest(
            $toSign, fn (array $r) => $this->bandFor($r['report']->inspection)
        );


        $lettersOwed = $this->byTypeAndOldest(
            $lettersOwed, fn (array $r) => $this->bandFor($r['inspection'])
        );

        /* Both are now lists of groups, so their own ->count() is a
           number of inspection types and not a number of rows. The
           headings, the summary tiles and the "is this box empty" test
           all mean rows, and all three were counting the same thing
           before this - so the row count is worked out once here rather
           than three times in the template. */
        $toSignCount      = $toSign->sum(fn ($g) => $g['rows']->count());
        $lettersOwedCount = $lettersOwed->sum(fn ($g) => $g['rows']->count());

        /* The kinds of work waiting on a signature or an approval, for
           the picker at the top of the page.
           ------------------------------------------------------------
           A Director with twenty-four reports to sign and a dozen
           letters to verify meets a page several screens deep, and the
           three petrol stations they came in to deal with are somewhere
           in the middle of it. The picker puts every kind on one row at
           the top with its count, and choosing one narrows both queues
           to it where the reader stands - no reload, no scrolling to
           find out whether the pile they want is even there.

           Counted across all three queues together - a report to sign,
           a document to verify, a letter still to write - because the
           question behind it is "how much petrol station work is on my
           desk", not "how much of it is a report rather than a letter".
           The tables themselves still say which is which.

           Ordered by size, which is the one place on this page that is
           not ordered by how long something has waited. The tables are
           a work queue and are ordered for triage; this is a way of
           finding your own pile, and the biggest pile is the one most
           likely to be looked for. */
        $bandCounts = fn ($queue) => $queue->map(
            fn ($g) => ['name' => $g['name'], 'count' => $g['rows']->count()]
        );

        $actionBands = collect()
            ->concat($bandCounts($toSign))
            ->concat($bandCounts($awaitingByType))
            ->concat($bandCounts($lettersOwed))
            ->groupBy('name')
            ->map(fn ($rows, $name) => ['name' => $name, 'count' => $rows->sum('count')])
            ->sortByDesc('count')
            ->values();

        /* Appeals waiting on this person to draft a response - the
           district's own Director of Inspection, and nobody else.
           Filtered in PHP rather than SQL for the same reason $toSign
           is: eligibility rests on a permission and a district check,
           not a column. Guarded for an installation that has not
           migrated fine_appeals yet. */
        $appealsToRespond = \Schema::hasTable('fine_appeals')
            ? FineAppeal::where('status', FineAppeal::OPEN)
                ->whereNull('response_document_id')
                ->with('fine.entity')
                ->get()
                ->filter(fn ($a) => $a->mayBeDraftedBy($user))
                ->values()
            : collect();

        /* Work given to this person by someone else, still wanting
           inspections. Guarded because the assignments table arrived
           later than this controller: an installation that has not run
           that migration yet should show a quiet zero rather than an
           error on the page every officer opens first. */
        $assignmentCount = \Schema::hasTable('assignments')
            ? AssignmentController::openCountFor($user)
            : 0;

        return view('mybox', [
            'myDrafts'        => $myDrafts,
            'myCompleted'     => $myCompleted,
            'awaiting'        => $awaiting,
            'returned'        => $returned,
            'documentDrafts'  => $myDocumentDrafts,
            'sentOn'          => $sentOn,
            'signed'          => $signed,
            'toSign'           => $toSign,
            'toSignCount'      => $toSignCount,
            'lettersOwed'      => $lettersOwed,
            'lettersOwedCount' => $lettersOwedCount,
            'assignmentCount' => $assignmentCount,
            'role'            => $user->roles->pluck('name')->first() ?? 'Inspector',
            /* Exactly the condition that built $awaiting above, so the two
               cannot drift apart. A Mayor holds none of the four listed
               permissions - a closure notice reaches their desk on the
               narrower permission a Mayor's own signature takes - and
               checking only those four left $awaiting carrying their
               closure notice while canReview hid the section it sat in. */
            'canReview'       => $statuses !== [] || $closureOnly,
            'awaitingByType'  => $awaitingByType,
            'actionBands'     => $actionBands,
            'filters'         => $filters,
            'active'          => $active,
            'types'           => $this->liveTypes(),
            'appealsToRespond' => $appealsToRespond,
        ]);
    }

    /**
     * Group rows by inspection type, longest wait first throughout.
     *
     * Both queues of outstanding reports want the same shape and must
     * not order themselves differently: within a group the row that has
     * waited longest leads, and the group holding the longest-waiting
     * row leads the table. So a reader meets the oldest thing on the
     * page first, whatever kind of inspection it belongs to, and then
     * works down one kind at a time.
     *
     * A row with no start date sorts last rather than first. Null is
     * "we do not know how long", not "forever", and putting it at the
     * head would push a real overdue case down the page behind it.
     *
     * Grouped by the label rather than by the type code, because one
     * code is two kinds of work: a construction visit bands as
     * "Foundation Inspection" or "Ongoing Inspection" depending on its
     * stage, which is how the unit works through them. See
     * Inspection::categoryLabelFor(), which is where that is decided -
     * a row with no inspection behind it lands under "Other" there, so
     * the groups still add up to the section's own count.
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $rows
     * @param  callable(array<string, mixed>): string  $labelOf
     * @return \Illuminate\Support\Collection<int, array{name: string, rows: \Illuminate\Support\Collection, since: ?\Illuminate\Support\Carbon}>
     */
    private function byTypeAndOldest(\Illuminate\Support\Collection $rows, callable $labelOf): \Illuminate\Support\Collection
    {
        $oldest = fn ($row) => $row['since']?->getTimestamp() ?? PHP_INT_MAX;

        return $rows
            ->groupBy($labelOf)
            ->map(fn ($group, $label) => [
                'name' => $label,
                'rows' => $group->sortBy($oldest)->values(),
                /* The group's own oldest, which is what orders the
                   groups against each other. */
                'since' => $group->sortBy($oldest)->first()['since'] ?? null,
            ])
            ->sortBy(fn ($group) => $group['since']?->getTimestamp() ?? PHP_INT_MAX)
            ->values();
    }

    /**
     * The band a row belongs in, read off the inspection behind it.
     *
     * One definition for all three queues, so a premises cannot appear
     * under "Ongoing Inspection" in one table and "Ongoing
     * Construction" in the next.
     */
    private function bandFor(?Inspection $inspection): string
    {
        return Inspection::categoryLabelFor($inspection?->type_code, $inspection?->stage);
    }

    /**
     * Whether each of these premises is sited where it may not be.
     *
     * Inspection::hasSitingViolation() answers this for one record with
     * two lookups - the premises' zonings and the siting answers - and
     * band() asks it of every row. Answered here for the whole desk in
     * one query instead, and handed to each inspection through
     * Inspection::$sitingVerdict, which exists for callers holding a
     * set. The zonings came down with the queues themselves; see
     * App\Services\Workload. The register's lists do the same thing in
     * InspectionStats::applySitingVerdicts(), over rows of its own
     * shape rather than models.
     *
     * @param  \Illuminate\Support\Collection<int, Inspection>  $inspections
     */
    private function applySitingVerdicts(\Illuminate\Support\Collection $inspections): void
    {
        $petrol = $inspections->where('type_code', 'petrol');

        $violated = $petrol->isNotEmpty()
            ? \Illuminate\Support\Facades\DB::table('inspection_answers')
                ->whereIn('inspection_id', $petrol->pluck('id'))
                ->whereIn('item_id', Inspection::PETROL_SITING_ITEMS)
                ->where('status', 'no')
                ->distinct()
                ->pluck('inspection_id')
                ->flip()
            : collect();

        foreach ($inspections as $inspection) {
            $inspection->sitingVerdict = $inspection->type_code === 'petrol'
                && ($violated->has($inspection->id)
                    || (bool) $inspection->entity?->hasWetlandZoning());
        }
    }

    /** Every recordable inspection type, for the filter's own dropdown. */
    private function liveTypes(): array
    {
        $out = [];

        foreach (config('inspection_types.groups') as $group) {
            foreach ($group['types'] as $code => $type) {
                if ($type['live']) {
                    $out[$code] = $type['name'];
                }
            }
        }

        return $out;
    }

}