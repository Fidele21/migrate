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

            $scoped = fn ($q) => $user->isCityWide()
                ? $q
                : $q->where('district_id', $user->district_id);

            $statuses = [];
            if ($has('document.verify.district')) $statuses[] = Document::PENDING_DIRECTOR;
            if ($has('document.verify.city'))     $statuses[] = Document::PENDING_SENIOR;
            if ($has('document.approve'))         $statuses[] = Document::PENDING_CHIEF;
            if ($has('letter.reference'))         $statuses[] = Document::APPROVED;

            /* The Mayors approve closure notices and nothing else, so only
               those reach their desk for signature. Restricted to the
               approval step alone — whatever else they are entitled to see
               waiting on them arrives unfiltered, as it does for anyone. */
            /* Each Mayor sees the closure that is theirs to sign, not both.
               One permission covered the pair, so a temporary closure sat in
               the Lord Mayor's box asking for a signature only the Vice Mayor
               should give. */
            $closureTypes = collect([
                'closure_permanent' => 'document.approve.closure.permanent',
                'closure_temporary' => 'document.approve.closure.temporary',
            ])->filter(fn ($permission) => $has($permission))->keys()->all();

            $closureOnly = ! $has('document.approve') && $closureTypes !== [];

            if ($statuses || $closureOnly) {
                $awaiting = $scoped(Document::with(['creator', 'inspection.entity'])->where(
                    function ($q) use ($statuses, $closureOnly, $closureTypes) {
                        if ($statuses) {
                            $q->whereIn('status', $statuses);
                        }

                        if ($closureOnly) {
                            $q->orWhere(fn ($c) => $c
                                ->where('status', Document::PENDING_CHIEF)
                                ->where('type', 'letter')
                                ->whereIn('letter_type', $closureTypes));
                        }
                    }
                ))->tap($onDocument)->orderBy('submitted_at')->get();
            }

            /* How many of those await by the kind of inspection behind
               them - so an officer who only handles, say, petrol
               stations can see at a glance how much of the pile is
               actually theirs to open, rather than counting a mixed
               table by eye. A closure notice raised with no inspection
               behind it has no type to report and is counted as
               "Other", so the boxes still add up to the table's own
               total. */
            $awaitingByType = $awaiting
                ->groupBy(fn ($d) => $d->inspection?->type_code ?? '')
                ->map(fn ($group, $code) => [
                    'code'  => $code,
                    'name'  => $code !== '' ? $this->typeName($code) : 'Other',
                    'count' => $group->count(),
                ])
                ->sortByDesc('count')
                ->values();

            /* Returned means returned.

               This asked for RETURNED or DRAFT, so every draft an officer
               had ever started appeared under "Returned for revision -
               sent back with comments", over a Revise button. Nothing had
               been sent back and there were no comments to read: a letter
               begun that morning was reported as a reviewer's rejection.
               A warning that cries wolf about ordinary work is worse than
               no warning, because it teaches the officer to close the
               panel without reading it - and a letter the Director really
               did return is sitting in the same list.

               An officer's own drafts are below, under their own heading
               and without the alarm. */
            $returned = Document::with(['inspection.entity', 'transitionLog.actor'])
                ->where('created_by', $user->id)
                ->where('status', Document::RETURNED)
                ->tap($onDocument)
                ->orderByDesc('updated_at')->get();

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

        /* Reports open for signature that this person still owes.
           Filtered in PHP rather than SQL because whether the Director
           may sign depends on every officer having signed first, which
           is a rule rather than a column. */
        $toSign = Document::where('type', 'report')
            ->where('signature_stage', 'pending_signatures')
            ->whereNull('sealed_at')
            ->tap($onDocument)
            ->with('inspection.entity', 'inspection.team', 'signatures')
            ->get()
            ->filter(fn ($d) => $d->awaitingSignatureFrom($user))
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
            'toSign'          => $toSign,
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
            'filters'         => $filters,
            'active'          => $active,
            'types'           => $this->liveTypes(),
            'appealsToRespond' => $appealsToRespond,
        ]);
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

    /** The inspection type's full name, falling back to the code itself. */
    private function typeName(string $code): string
    {
        try {
            return InspectionTypeController::resolve($code)['name'];
        } catch (\Throwable $e) {
            return \Illuminate\Support\Str::headline($code);
        }
    }
}