<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\FineAppeal;
use App\Models\Inspection;
use App\Models\User;
use App\Services\DirectorMarks;
use App\Services\MyBoxTable;
use App\Services\TableExport;
use Illuminate\Http\Request;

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
    /**
     * The filter value standing for "the team has not decided".
     *
     * Not one of Inspection::DECISIONS - it is the absence of all of
     * them - so it needs a value of its own that cannot collide with a
     * real code.
     */
    private const DECISION_NONE = 'none';

    /**
     * The columns of the exported file.
     *
     * The screen's columns, with two differences a file needs. The
     * inspection type is a column rather than a band between the rows,
     * because a sheet is sorted and filtered and a heading row among
     * the data stops both from working. And the UPI is its own column:
     * on screen it sits under the premises name, but a reader matching
     * this list against the register matches on the parcel number.
     */
    private const EXPORT_COLUMNS = [
        'Inspection type', 'Premises', 'UPI', 'Location', 'Zoning', 'Category',
        'Inspected', 'Decision', 'Letter', 'Waiting',
    ];

    /**
     * The screen's tones, in the four a file can carry.
     *
     * App\Services\TableExport knows good, bad, flat and warn; the
     * pills on this page are finer than that. The mapping is stated
     * rather than guessed at, so a permanent closure that is red on
     * screen is red in the document a meeting reads.
     */
    private const EXPORT_TONES = [
        'good'  => 'good',
        'fair'  => 'good',
        'weak'  => 'warn',
        'poor'  => 'bad',
        'na'    => 'flat',
        'fresh' => null,
        'slow'  => 'warn',
        'late'  => 'bad',
        'none'  => 'flat',
    ];

    public function index()
    {
        $user = auth()->user();
        $has  = fn (string $p) => $user->can($p);

        $filters = $this->readFilters();
        $active  = collect($filters)->filter()->count();

        /* The one place both kinds of query narrow by the same facts.
           An Inspection is narrowed directly; a Document has none of
           these itself and is narrowed through the inspection it rests
           on - so a document resting on no inspection (a closure notice
           raised with nothing to inspect, in particular) drops out of
           view the moment any filter is chosen, and stays visible with
           none chosen, exactly as before this existed. */
        [$onInspection, $onDocument] = $this->scopes($filters);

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

            /* And the drafts they have not yet submitted, said plainly.
               A report sent back for correction is not one of them: it
               is in the returned queue, which names who sent it back
               and why, and listing it here as well would show it a
               second time as a draft nobody is waiting on - which is
               the opposite of true. The condition is the negation of
               Document::isReturnedForCorrection(). */
            $myDocumentDrafts = Document::with('inspection.entity')
                ->where('created_by', $user->id)
                ->where('status', Document::DRAFT)
                ->where(fn ($q) => $q->whereNull('returned_at')
                                     ->orWhereNotNull('signature_stage')
                                     ->orWhereNotNull('sealed_at'))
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

        $queues = $this->queues($user, $onInspection, $onDocument);

        $toSign           = $queues['toSign'];
        $toSignCount      = $queues['toSignCount'];
        $lettersOwed      = $queues['lettersOwed'];
        $lettersOwedCount = $queues['lettersOwedCount'];
        $awaiting         = $queues['awaiting'];
        $awaitingByType   = $queues['awaitingByType'];
        $returned         = $queues['returned'];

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

        /* How this desk is keeping to its own clock, where the desk has
           one. A Director is marked on the reviews they close on the
           reports sent up to them - owed by one o'clock on the day
           after each arrived - exactly as the teams below them are
           marked on handing those reports up. The mark belongs on the
           desk it is a mark of, which is this page.

           Asked of report.approve rather than of a role, so an officer
           standing in for an absent Director is shown the standing of
           the reviews they themselves are closing. Null for everybody
           else, and the card is not printed. Guarded on the table for
           the same reason $assignmentCount is. */
        $marking = $has('report.approve') && \Schema::hasTable('documents')
            ? DirectorMarks::forDirector($user)
            : null;

        return view('mybox', [
            'marking'         => $marking,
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

            /* Whether this person does the kind of work a section
               holds at all, which is what decides if its tile is
               printed - the rule the tile row already states and three
               of its tiles already followed. A Secretary neither
               inspects nor drafts, so "Inspections in progress",
               "Completed by me", "Letters & reports in draft", "Sent
               onward" and "Returned to me" can never hold anything for
               them: they stood at nought above a page with no such
               section on it, and each one linked to an anchor that was
               not there. Asked of the permission rather than of the
               count, exactly as canReview is, so a reviewer with an
               empty queue still sees their queue and knows it is
               empty - an officer who does the work keeps the tile,
               an office that does not never had the section. */
            'canInspect'      => $has('inspection.create'),
            'canDraft'        => $has('document.draft') || $has('document.upload'),
            'awaitingByType'  => $awaitingByType,
            'actionBands'     => $actionBands,
            'filters'         => $filters,
            'active'          => $active,
            'types'           => $this->liveTypes(),
            'appealsToRespond' => $appealsToRespond,
        ]);
    }

    /**
     * The three queues this desk is read as, built once for the screen
     * and again for the file it is taken away as.
     *
     * index() and export() must not build these differently: a
     * spreadsheet that disagrees with the table it was downloaded from
     * is worse than no spreadsheet, and the pairing, the banding and
     * the ordering are all decisions that would otherwise be made
     * twice.
     *
     * @return array<string, mixed>
     */
    private function queues(User $user, callable $onInspection, callable $onDocument): array
    {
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

        return [
            'toSign'           => $toSign,
            'toSignCount'      => $toSignCount,
            'lettersOwed'      => $lettersOwed,
            'lettersOwedCount' => $lettersOwedCount,
            'awaiting'         => $awaiting,
            'awaitingByType'   => $awaitingByType,
            'returned'         => $returned,
        ];
    }

    /**
     * The two queues as a file: a spreadsheet, a PDF or a Word
     * document.
     *
     * A Director clearing a backlog is asked for the list - by the
     * Mayor's office, at a Monday meeting, by a colleague taking over
     * the desk - and until now the only answer was a screenshot. The
     * rows are rebuilt here from the same query string the screen
     * reads, so the file is the desk as it was being read, narrowed
     * the same way.
     *
     * Nothing here is signed or sealed. These are working lists, not
     * findings that have to prove themselves years later; a sealed
     * report is ReportSealer's business and goes nowhere near this.
     */
    public function export(Request $request, string $format, TableExport $export)
    {
        abort_unless(isset(TableExport::FORMATS[$format]), 404);

        $user    = $request->user();
        $filters = $this->readFilters();

        [$onInspection, $onDocument] = $this->scopes($filters);

        $queues = $this->queues($user, $onInspection, $onDocument);

        $sections = array_values(array_filter([
            $this->exportSection(
                'Reports awaiting your signature',
                $queues['toSign'],
                fn (array $row) => MyBoxTable::signature($row, $user)
            ),
            $this->exportSection(
                'Reports waiting on their letters',
                $queues['lettersOwed'],
                fn (array $row) => MyBoxTable::letter($row)
            ),
        ]));

        /* An empty desk still produces a file. A Director who
           downloads one and gets nothing has to wonder whether the
           export is broken; a file saying the queue is empty answers
           that, and is the right answer to show a meeting. */
        if (! $sections) {
            $sections = [[
                'heading' => 'Nothing outstanding',
                'cols'    => self::EXPORT_COLUMNS,
                'rows'    => [],
            ]];
        }

        $title = 'My Box — ' . $user->name;
        $spec  = TableExport::FORMATS[$format];

        $contents = $export->buildSections($format, $title, $this->exportNote($filters), $sections);
        $stem     = \Illuminate\Support\Str::slug($title) . '-' . now()->format('Y-m-d');

        return response($contents, 200, [
            'Content-Type'        => $spec['mime'],
            'Content-Disposition' => 'attachment; filename="' . $stem . '.' . $spec['extension'] . '"',
        ]);
    }

    /**
     * One queue as a section of the file, or nothing where it is empty.
     *
     * The bands the screen puts between the rows become a column here:
     * a sheet is sorted and filtered, and a heading row sitting among
     * the data is the thing that stops both from working.
     */
    private function exportSection(string $heading, $groups, callable $build): ?array
    {
        $rows = [];

        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                $r = $build($row);

                $rows[] = [
                    $this->cell($group['name']),
                    $this->cell($r['premises']),
                    $this->cell((string) ($r['upi'] ?? '')),
                    $this->cell($r['location']),
                    $this->cell($r['zoning']),
                    $this->cell($r['category']),
                    $this->cell($r['inspected']),
                    $this->cell($r['decision']['full'], $r['decision']['tone']),
                    $this->cell(array_filter([$r['letter']['label'], $r['letter']['detail']])),
                    $this->cell($r['waited']['label'], $r['waited']['tone']),
                ];
            }
        }

        return $rows ? [
            'heading' => $heading . ' (' . count($rows) . ')',
            'cols'    => self::EXPORT_COLUMNS,
            'rows'    => $rows,
        ] : null;
    }

    /**
     * One cell, in the shape the three writers understand.
     *
     * @param  string|list<string>  $text
     */
    private function cell(string|array $text, ?string $tone = null): array
    {
        $lines = array_values(array_filter(
            array_map('strval', (array) $text),
            fn (string $line) => $line !== ''
        ));

        return ['lines' => array_map(fn (string $line) => [
            'text' => $line,
            'tone' => self::EXPORT_TONES[$tone] ?? null,
            'kind' => 'item',
        ], $lines ?: [''])];
    }

    /** What the reader had narrowed the desk to, said on the file itself. */
    private function exportNote(array $filters): string
    {
        $said = collect($filters)->filter()->map(
            fn ($value, $key) => ucfirst($key) . ': ' . $value
        )->values();

        return $said->isEmpty()
            ? 'The whole desk, as at ' . now()->timezone(TableExport::ZONE)->format('j M Y, H:i')
            : $said->join(' · ');
    }

    /**
     * What the reader has narrowed the page to.
     *
     * Seven of these narrow by where the premises is and when it was
     * seen. The three added last narrow by what was found there: the
     * zoning of the plot, the category of the building, and what the
     * inspection team decided. A Director clearing a backlog works
     * through one kind of finding at a time - every permanent closure,
     * every Category 1 building - and until these existed the only way
     * to do that was to read the whole queue.
     */
    private function readFilters(): array
    {
        return [
            'district' => request()->query('district'),
            'sector'   => request()->query('sector'),
            'cell'     => request()->query('cell'),
            'type'     => request()->query('type'),
            'upi'      => trim((string) request()->query('upi', '')),
            'decision' => request()->query('decision'),
            'zoning'   => request()->query('zoning'),
            'category' => request()->query('category'),
            'from'     => request()->query('from'),
            'to'       => request()->query('to'),
        ];
    }

    /**
     * The one place both kinds of query narrow by the same facts.
     *
     * An Inspection is narrowed directly; a Document has none of these
     * itself and is narrowed through the inspection it rests on - so a
     * document resting on no inspection (a closure notice raised with
     * nothing to inspect, in particular) drops out of view the moment
     * any filter is chosen, and stays visible with none chosen.
     *
     * @return array{0: \Closure, 1: \Closure}
     */
    private function scopes(array $filters): array
    {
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

            /* What the inspection team recorded, and only that. The
               queue prints the score's band where the team decided
               nothing, but a band is arithmetic rather than a finding
               and is not a thing to narrow a desk by - so "Not yet
               decided" is its own choice here, and means the team has
               not answered rather than that the score is low. */
            if ($filters['decision'] === self::DECISION_NONE) {
                $q->where(fn ($w) => $w->whereNull('decision')
                                       ->orWhereIn('decision', ['[]', '""', '']));
            } elseif ($filters['decision']) {
                /* Several decisions may stand against one inspection,
                   so this asks whether the chosen one is among them -
                   a removal order with a fine beside it answers to
                   either. */
                $q->whereJsonContains('decision', $filters['decision']);
            }

            /* A premises can straddle a Master Plan boundary, so this
               asks whether the chosen code is any of the zonings it
               spans. The entity's own column is asked as well, for the
               premises recorded before entity_zonings existed - the
               same fallback Entity::zoningList() makes. */
            if ($filters['zoning']) {
                $code = $filters['zoning'];

                $q->whereHas('entity', fn ($e) => $e->where(
                    fn ($w) => $w->whereHas('zonings', fn ($z) => $z->where('code', $code))
                                 ->orWhere('zoning', $code)
                ));
            }

            if ($filters['category']) {
                $q->where('building_category', $filters['category']);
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

        return [$onInspection, $onDocument];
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