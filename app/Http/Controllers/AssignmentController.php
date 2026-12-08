<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\User;
use App\Services\AssignmentNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Giving out work, passing it down, and seeing how it stands.
 *
 * Who may assign to whom is a chain, one level at a time: a Chief
 * Inspector tasks Senior Inspectors and Directors, a Senior Inspector
 * tasks Directors, and a Director tasks the inspectors of their own
 * district. Nobody reaches past the level below them.
 *
 * Work passes down the same chain. A Director given ten stations may
 * hand them to their inspectors — all ten to one team, or four to one
 * and six to another, or six out and four kept. What their inspectors
 * finish counts as theirs finished: the work was theirs to see done,
 * not theirs to do personally.
 *
 * And they may hand the same work on again. An inspector who was given
 * a share and did not get to it leaves work still to be placed, so
 * passing down is not a thing done once: it stays open until the share
 * is sealed or the period ends, and nothing else closes it. See
 * Assignment::passableBy() and mayPassOn().
 */
class AssignmentController extends Controller
{
    private const MAY_ASSIGN_TO = [
        'Chief Inspector'        => ['Senior Inspector', 'Director of Inspection'],
        'Senior Inspector'       => ['Director of Inspection'],
        'Director of Inspection' => ['Inspector'],
    ];

    /**
     * Officers of these ranks each own a share and answer for it alone.
     * Everyone else works a shared target as a team.
     *
     * A Director cannot share a target with another Director: they
     * inspect in different districts, and a figure covering both tells
     * neither of them how they are doing.
     */
    private const HOLD_INDIVIDUALLY = ['Senior Inspector', 'Director of Inspection'];

    /**
     * Assignments and the Work Plan are the same list, read one way:
     * what you gave out, what you hold yourself, and - if you supervise
     * inspectors - what has been delegated down to them, each row
     * showing the day, the activity, the team, the area, how far it has
     * gone, and how many visits are actually done.
     */
    public function index(Request $request)
    {
        $user      = auth()->user();
        $canAssign = $this->canAssign($user);

        $filters = [
            'district'  => $request->query('district'),
            'sector'    => $request->query('sector'),
            'type'      => $request->query('type'),
            'inspector' => trim((string) $request->query('inspector', '')),
            'status'    => $request->query('status'),
        ];

        $inspectorIds = $user->supervisesInspectors()
            ? User::role('Inspector')->where('is_active', true)
                ->when(! $user->isCityWide(), fn ($q) => $q->where('district_id', $user->district_id))
                ->pluck('id')
            : collect();

        /* The desk being covered, where one is. An absent Director's own
           assignments are not reached by any of the three clauses below
           - the stand-in neither gave them nor holds them, and a
           Director is not one of the district's inspectors - so without
           this the work the office exists to place is not even on the
           list, let alone passable on. It is the district's work, and
           whoever holds the office today has to be able to find it. */
        $absent = $user->standingInFor();

        $assignments = Assignment::with(['members', 'assigner', 'actor', 'district', 'districts', 'parent'])
            ->where('status', '!=', Assignment::CANCELLED)
            ->where(function ($q) use ($user, $absent, $inspectorIds) {
                $q->where('assigned_by', $user->id)
                  ->orWhere('acted_by', $user->id)
                  ->orWhereHas('members', fn ($m) => $m->where('users.id', $user->id));

                if ($absent) {
                    $q->orWhere('assigned_by', $absent->id)
                      ->orWhereHas('members', fn ($m) => $m->where('users.id', $absent->id));
                }

                if ($inspectorIds->isNotEmpty()) {
                    $q->orWhereHas('members', fn ($m) => $m->whereIn('users.id', $inspectorIds));
                }
            })
            ->when($filters['type'], fn ($q, $v) => $q->where('type_code', $v))
            ->when($filters['inspector'], fn ($q, $v) => $q->whereHas('members', fn ($m) => $m->where('name', 'like', "%{$v}%")))
            ->when($filters['sector'], fn ($q, $v) => $q->whereJsonContains('sectors', $v))
            ->when($filters['district'], fn ($q, $v) => $q->where(fn ($d) => $d
                ->whereHas('district', fn ($dd) => $dd->where('name', $v))
                ->orWhereHas('districts', fn ($dd) => $dd->where('name', $v))))
            ->orderByDesc('starts_on')
            ->get();

        $rows = $assignments->map(fn (Assignment $a) => [
            'assignment'   => $a,
            'status'       => $a->workStatus(),
            'overdue'      => $a->isOverdue(),
            'completed'    => $a->done(),

            /* Held in their own right or on behalf of the officer they
               are covering for - the row means the same thing either
               way, that this is work on their desk today. */
            'isHolder'     => $a->holderIdFor($user) !== null,
            'canManage'    => $a->mayBeManagedBy($user),
        ]);

        if ($filters['status']) {
            $rows = $rows->filter(fn ($r) => $r['status'] === $filters['status'])->values();
        }

        return view('assignment.index', [
            'rows'      => $rows,
            'canAssign' => $canAssign,
            'filters'   => $filters,
            'active'    => collect($filters)->filter()->count(),
            'types'     => self::assignableTypes(),
            'districts' => \App\Models\District::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * How many assignments an officer holds that still want work.
     *
     * Read by My Box for its alert. Counts what is theirs to act on:
     * active, not yet met, and — for a Director who has passed
     * everything down — not already fully delegated.
     */
    public static function openCountFor(User $user): int
    {
        return Assignment::with(['members', 'children'])
            ->for($user->id)
            ->active()
            ->get()
            ->filter(fn ($a) => $a->doneFor($user->id) < $a->shareEach())
            ->count();
    }

    public function create(Request $request)
    {
        $user = auth()->user();

        /* Passing down a share of something already held, or giving out
           work of one's own. */
        $parent = $request->filled('from')
            ? Assignment::with('members')->find($request->integer('from'))
            : null;

        if ($parent) {
            $this->authorizeDelegation($parent, $user);
        } else {
            abort_unless($this->canAssign($user), 403,
                'Your role does not assign work to others.');
        }

        $cityWide = $user->isCityWide();

        /* A city-wide assigner reaches a Director by naming their
           district instead - see store() - so a Director is not offered
           here too, which would be the same recipient reachable two
           different ways. What is left for a Chief Inspector to pick
           directly is a Senior Inspector; a Senior Inspector has nothing
           left here at all, since the only rank below them is the
           Director the district field already reaches. */
        $candidates = $cityWide
            ? $this->candidatesFor($user)->reject(fn ($u) => $u->hasRole('Director of Inspection'))->values()
            : $this->candidatesFor($user);

        /* The share being carved up belongs to the holder, who is the
           officer themselves or the one they are covering for. */
        $holderId = $parent?->holderIdFor($user);

        return view('assignment.create', [
            'parent'     => $parent,
            'remaining'  => $holderId ? $parent->passableBy($holderId) : null,
            'delegated'  => $holderId ? $parent->delegatedBy($holderId) : 0,

            /* Whose share, where it is not the reader's own - the form
               says so rather than calling it theirs. */
            'onBehalfOf' => $holderId && $holderId !== $user->id
                ? $parent->members->firstWhere('id', $holderId)
                : null,
            'types'      => self::assignableTypes(),
            'candidates' => $candidates,

            /* What each of them is already doing, so the form can set
               aside whoever is not free on the dates chosen. */
            'diary'      => $this->diaryFor($candidates),

            /* Where the work may be pointed at. A Director's own district
               is fixed - they have only the one - so only a city-wide
               assigner is offered a choice of which district(s) to name. */
            'cityWide'    => $cityWide,
            'districts'   => \App\Models\District::orderBy('name')->get(['id', 'name']),
            'ownDistrict' => $user->district,
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();

        $parent = $request->filled('parent_id')
            ? Assignment::with('members')->find($request->integer('parent_id'))
            : null;

        if ($parent) {
            $this->authorizeDelegation($parent, $user);
        } else {
            abort_unless($this->canAssign($user), 403,
                'Your role does not assign work to others.');
        }

        /* Out of whose share this comes. Their own, unless they are
           standing in for the officer who holds it - see
           Assignment::holderIdFor(), and the migration for why the share
           and the act are recorded in two columns rather than one. Null
           for work that originates here and so comes out of nobody's
           share. */
        $holderId = $parent?->holderIdFor($user);

        $data = $request->validate([
            'parent_id'    => ['nullable', 'integer', 'exists:assignments,id'],
            'type_code'    => [$parent ? 'nullable' : 'required', 'string', 'max:40'],
            'quantity'     => [$parent ? 'required' : 'nullable', 'integer', 'min:1'],
            'single_day'   => ['nullable', 'boolean'],
            'starts_on'    => ['required', 'date'],
            'due_on'       => ['required_unless:single_day,1', 'nullable', 'date', 'after_or_equal:starts_on'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'members'      => ['nullable', 'array', 'max:12'],
            'members.*'    => ['integer', 'exists:users,id'],
            'districts'    => ['nullable', 'array', 'max:3'],
            'districts.*'  => ['integer', 'exists:districts,id'],
            'sectors'      => ['nullable', 'array', 'max:50'],
            'sectors.*'    => ['string', 'max:80'],
        ]);

        /* A number to hit is what a share passed down always means -
           "my ten" has to be split into real numbers, so it is required
           there. A first-given assignment may still name a target of
           its own now - several visits over the one period, evaluated
           at the end by how many of them are sealed, see
           Assignment::isMet() - but naming one is optional; leaving it
           out is still the single visit it always was. */
        $data['quantity'] = $parent ? $data['quantity'] : ($data['quantity'] ?? 1);

        /* One day's work is the common case this is built for, so it is
           a single choice rather than two matching dates to keep in
           step - the end date is simply the same day, not a range of
           one. */
        if ($request->boolean('single_day')) {
            $data['due_on'] = $data['starts_on'];
        }

        /* A share passed down keeps the parent's category and cannot
           run past its dates — work counted toward a target must fall
           inside the period that target covers. */
        if ($parent) {
            $data['type_code'] = $parent->type_code;

            if ($data['quantity'] > $parent->passableBy($holderId)) {
                throw ValidationException::withMessages([
                    'quantity' => 'Only ' . $parent->passableBy($holderId) . ' of the share of '
                        . $parent->shareEach() . ' is still outstanding, so that is the most you may pass on.',
                ]);
            }

            if ($data['starts_on'] < $parent->starts_on->toDateString()
                || $data['due_on'] > $parent->due_on->toDateString()) {
                throw ValidationException::withMessages([
                    'due_on' => 'These dates must sit inside the assignment they come from — '
                        . $parent->starts_on->format('j M Y') . ' to ' . $parent->due_on->format('j M Y') . '.',
                ]);
            }
        }

        $data['members'] = $this->resolveMembers($user, $data);

        $this->assertNoClashes($data['members'], $data['type_code'], $data['starts_on'], $data['due_on']);

        [$assignment, $members] = DB::transaction(function () use ($data, $user, $parent, $holderId) {
            $members = User::with('roles')->whereIn('id', $data['members'])->get();

            /* The districts explicitly chosen, where any were - a
               city-wide assigner's own choice. The single district_id
               column still gets the first of them, kept for the
               district-scoped checks that have only ever asked that one
               column; the full set, where there is more than one, lives
               in the pivot. Nothing chosen falls back exactly as before. */
            $districtIds = collect($data['districts'] ?? [])->filter()->values();
            $districtId  = $districtIds->first() ?? $user->district_id ?? $members->first()?->district_id;

            $assignment = Assignment::create([
                'parent_id'    => $parent?->id,
                'type_code'    => $data['type_code'],
                'quantity'     => $data['quantity'],
                'sharing'      => $this->sharingFor($members),
                'starts_on'    => $data['starts_on'],
                'due_on'       => $data['due_on'],
                'instructions' => $data['instructions'] ?? null,
                /* The holder whose share it came out of, so that
                   delegatedBy(), doneFor() and sealedFor() go on
                   counting it against the share actually being worked -
                   and the officer who placed it beside that, where the
                   two are not the same person. */
                'assigned_by'  => $holderId ?? $user->id,
                'acted_by'     => $holderId !== null && $holderId !== $user->id ? $user->id : null,
                'assigned_at'  => now(),
                'district_id'  => $districtId,
                'sectors'      => ! empty($data['sectors']) ? array_values($data['sectors']) : null,
                'status'       => Assignment::ACTIVE,
            ]);

            $assignment->members()->sync($data['members']);

            if ($districtIds->isNotEmpty()) {
                $assignment->districts()->sync($districtIds);
            }

            return [$assignment, $members];
        });

        /* Told after the transaction, never inside it: a mail server
           that is slow or down must not roll back an assignment that
           was properly given. */
        app(AssignmentNotifier::class)->sent($assignment, $members, $user);

        return redirect()->route('assignment.show', $assignment)
            ->with('status', $parent ? 'Share passed on.' : 'Assignment given out.');
    }

    public function show(Assignment $assignment)
    {
        $user = auth()->user();

        /* Whose share they are reading - their own, or that of the
           officer they are standing in for. Every figure below is asked
           about that holder rather than about the account, which is what
           puts an absent Director's share, and the button that passes it
           on, in front of the officer covering for them. */
        $holderId = $assignment->holderIdFor($user);
        $isHolder = $holderId !== null;

        $mayView = $assignment->assigned_by === $user->id
            || $assignment->acted_by === $user->id
            || $isHolder
            || $user->can('inspection.view.all')
            || ($user->can('inspection.view.district') && $user->coversDistrict($assignment->district_id));

        abort_unless($mayView, 403);

        $perMember = $assignment->members->map(fn ($m) => [
            'user'      => $m,
            'own'       => $assignment->doneBy($m->id),
            'total'     => $assignment->doneFor($m->id),
            'share'     => $assignment->shareEach(),
            'progress'  => $assignment->progressFor($m->id),
            'delegated' => $assignment->delegatedBy($m->id),
        ]);

        /* A holder may pass work down for as long as there is work left
           to place - until the target is met or the period runs out, see
           Assignment::mayPassOn() - provided their own rank has someone
           below it to pass to. */
        $hasSomeoneBelow = $isHolder
            && $this->canAssign($user)
            && $this->candidatesFor($user)->isNotEmpty();

        $canDelegate = $hasSomeoneBelow && $assignment->mayPassOn($holderId);

        $canManage = $assignment->mayBeManagedBy($user);

        return view('assignment.show', [
            'assignment'  => $assignment->load([
                'members', 'assigner', 'actor', 'district', 'parent',
                'children.members', 'children.actor', 'children.assigner',
            ]),
            'perMember'   => $perMember,
            'canManage'   => $canManage,
            'canEdit'     => $canManage && $assignment->status === Assignment::ACTIVE,
            'canDelegate' => $canDelegate,

            /* Why there is no button, for a holder who would otherwise
               have one - the only question a missing button raises, and
               the reason is never obvious from the page. */
            'passOnShut'  => $hasSomeoneBelow && ! $canDelegate
                ? $this->whyNotPassOn($assignment)
                : null,
            'myShare'     => $isHolder ? $assignment->shareEach() : null,
            'myDone'      => $isHolder ? $assignment->doneFor($holderId) : null,
            'myDelegated' => $isHolder ? $assignment->delegatedBy($holderId) : null,

            /* Named where the share being read is not the reader's own,
               so the page says whose ten these are. A figure labelled
               "your share" that is somebody else's is the one thing this
               screen must not do. */
            'onBehalfOf'  => $isHolder && $holderId !== $user->id
                ? $assignment->members->firstWhere('id', $holderId)
                : null,

            /* What is left of their share to see finished, which is also
               what they may still place with an inspector - not what they
               have yet to carve out of it. */
            'myRemaining' => $isHolder ? $assignment->passableBy($holderId) : null,
            'myProgress'  => $isHolder ? $assignment->progressFor($holderId) : null,

            /* Every visit this assignment actually covers, with its own
               stage - the detail behind the one status shown for the
               whole thing on the list. See Assignment::workStatus(). */
            'matched' => $assignment->matchedInspections()
                ->map(fn ($i) => ['inspection' => $i, 'stage' => Assignment::stageOf($i)]),
        ]);
    }

    public function cancel(Assignment $assignment)
    {
        abort_unless($assignment->mayBeManagedBy(auth()->user()), 403,
            'Only the officer who gave this assignment, or whoever is standing in for them, may cancel it.');

        $assignment->update(['status' => Assignment::CANCELLED]);

        return redirect()->route('assignment.index')
            ->with('status', 'Assignment cancelled.');
    }

    /**
     * Only the officer who gave an assignment may change it, and only
     * while it is still active - once something has been recorded
     * against it, settled dates and a settled category are what the
     * figures already read are counted against.
     */
    public function edit(Assignment $assignment)
    {
        $user = auth()->user();

        $this->authoriseEdit($assignment, $user);

        $cityWide = $user->isCityWide();

        $candidates = $cityWide
            ? $this->candidatesFor($user)->reject(fn ($u) => $u->hasRole('Director of Inspection'))->values()
            : $this->candidatesFor($user);

        return view('assignment.edit', [
            'assignment'  => $assignment->load(['members', 'districts']),
            'type'        => InspectionTypeController::resolve($assignment->type_code),
            'candidates'  => $candidates,

            /* The assignment being edited is not itself a reason its own
               officers are busy - the same exception assertNoClashes()
               makes when it checks them. */
            'diary'       => $this->diaryFor($candidates, $assignment->id),
            'cityWide'    => $cityWide,
            'districts'   => \App\Models\District::orderBy('name')->get(['id', 'name']),
            'ownDistrict' => $user->district,
        ]);
    }

    public function update(Request $request, Assignment $assignment)
    {
        $user = auth()->user();

        $this->authoriseEdit($assignment, $user);

        $parent = $assignment->parent;

        $data = $request->validate([
            'quantity'     => [$parent ? 'required' : 'nullable', 'integer', 'min:1'],
            'single_day'   => ['nullable', 'boolean'],
            'starts_on'    => ['required', 'date'],
            'due_on'       => ['required_unless:single_day,1', 'nullable', 'date', 'after_or_equal:starts_on'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'members'      => ['nullable', 'array', 'max:12'],
            'members.*'    => ['integer', 'exists:users,id'],
            'districts'    => ['nullable', 'array', 'max:3'],
            'districts.*'  => ['integer', 'exists:districts,id'],
            'sectors'      => ['nullable', 'array', 'max:50'],
            'sectors.*'    => ['string', 'max:80'],
        ]);

        $data['quantity'] = $parent ? $data['quantity'] : ($data['quantity'] ?? $assignment->quantity);

        if ($request->boolean('single_day')) {
            $data['due_on'] = $data['starts_on'];
        }

        if ($parent) {
            /* What this share may still grow to: whatever is outstanding
               of the parent share, measured the same way passing on is
               measured. Never less than the share already is - resizing
               is not giving out more, and leaving a share as it stands
               must not be refused because part of it is already sealed. */
            $available = max(
                $parent->passableBy($parent->holderIdFor($user) ?? $user->id),
                $assignment->quantity
            );

            if ($data['quantity'] > $available) {
                throw ValidationException::withMessages([
                    'quantity' => 'You have only ' . $available . ' available for this share.',
                ]);
            }

            if ($data['starts_on'] < $parent->starts_on->toDateString()
                || $data['due_on'] > $parent->due_on->toDateString()) {
                throw ValidationException::withMessages([
                    'due_on' => 'These dates must sit inside the assignment they come from — '
                        . $parent->starts_on->format('j M Y') . ' to ' . $parent->due_on->format('j M Y') . '.',
                ]);
            }
        }

        $data['members'] = $this->resolveMembers($user, $data);

        $this->assertNoClashes(
            $data['members'], $assignment->type_code, $data['starts_on'], $data['due_on'], $assignment->id
        );

        DB::transaction(function () use ($data, $assignment) {
            $districtIds = collect($data['districts'] ?? [])->filter()->values();

            $assignment->update([
                'quantity'     => $data['quantity'],
                'starts_on'    => $data['starts_on'],
                'due_on'       => $data['due_on'],
                'instructions' => $data['instructions'] ?? null,
                'district_id'  => $districtIds->first() ?? $assignment->district_id,
                'sectors'      => ! empty($data['sectors']) ? array_values($data['sectors']) : null,
            ]);

            $assignment->members()->sync($data['members']);
            $assignment->districts()->sync($districtIds);
        });

        return redirect()->route('assignment.show', $assignment)
            ->with('status', 'Assignment updated.');
    }

    private function authoriseEdit(Assignment $assignment, User $user): void
    {
        abort_unless($assignment->mayBeManagedBy($user), 403,
            'Only the officer who gave this assignment, or whoever is standing in for them, may edit it.');

        abort_unless($assignment->status === Assignment::ACTIVE, 422,
            'This assignment is no longer active.');
    }

    /* ==============================================================
       Who may assign to whom
       ============================================================== */

    /**
     * Asked of the office held, not of the role on the account, so that
     * an officer standing in for a Director assigns the Director's work
     * - see User::holdsOffice() for why a handover cannot reach a check
     * of this shape any other way.
     */
    private function canAssign(User $user): bool
    {
        foreach (array_keys(self::MAY_ASSIGN_TO) as $role) {
            if ($user->holdsOffice($role)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Passing down a share requires holding it, and having somewhere to
     * pass it to.
     *
     * Held in their own right, or held by the officer they are standing
     * in for. A Director's ten are the district's work rather than that
     * person's, so a fortnight's absence must not be a fortnight in
     * which nobody can place them - which is the whole of why the office
     * is handed over. Everything after this point is asked about the
     * holder's share, never the stand-in's.
     */
    private function authorizeDelegation(Assignment $parent, User $user): void
    {
        $holderId = $parent->holderIdFor($user);

        abort_unless($holderId !== null, 403,
            'You may only pass on an assignment you hold, or one held by an officer you are standing in for.');

        abort_unless($this->canAssign($user), 403,
            'Your role does not assign work to others.');

        abort_unless($parent->status === Assignment::ACTIVE, 422,
            'This assignment is no longer active.');

        /* Two things, and only two, close the door on passing work down:
           the period is over, or the share is met. Having already passed
           the share down once does not - see Assignment::passableBy(). */
        abort_unless(! $parent->outOfTime(), 422,
            'The period for this assignment ended on '
            . $parent->due_on->format('j M Y') . ', so there is no longer time to pass it on.');

        abort_unless($parent->passableBy($holderId) > 0, 422,
            'This share of the assignment has been met — there is nothing left to pass on.');
    }

    /**
     * The same three reasons authorizeDelegation() refuses, said to a
     * holder who is looking at the page rather than at the form.
     */
    private function whyNotPassOn(Assignment $assignment): string
    {
        if ($assignment->status !== Assignment::ACTIVE) {
            return 'This assignment is no longer active, so nothing more can be passed on.';
        }

        if ($assignment->outOfTime()) {
            return 'The period ended on ' . $assignment->due_on->format('j M Y')
                . ', so there is no longer time to pass this on.';
        }

        return 'The whole of this share is sealed — there is nothing left to pass on.';
    }

    private function candidatesFor(User $user)
    {
        $roles = [];

        /* The office, for the reason canAssign() gives. A stand-in's
           reach then comes out right with nothing further: the district
           narrowing below reads district_id, and a Director's stand-in
           is one of that district's own inspectors - see
           RoleDelegation::STAND_INS. */
        foreach (self::MAY_ASSIGN_TO as $role => $targets) {
            if ($user->holdsOffice($role)) {
                $roles = array_merge($roles, $targets);
            }
        }

        if (! $roles) {
            return collect();
        }

        return User::where('is_active', true)
            ->where('id', '!=', $user->id)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', array_unique($roles)))
            ->when($user->district_id, fn ($q) => $q->where('district_id', $user->district_id))
            ->with('roles')
            ->orderBy('name')
            ->get();
    }

    /**
     * What each candidate is already down to do, for the form to read.
     *
     * One entry per officer: whether they are one of those who do the
     * visit themselves - and so cannot be in two places on one day
     * whatever the activity - and every window they are already spoken
     * for in. The form sets aside whoever that leaves unfree once the
     * dates are chosen; store() still checks the same thing itself,
     * because a form is a convenience and not a guard.
     *
     * @return array<int, array{oneActivity: bool, busy: list<array<string, string>>}>
     */
    private function diaryFor($candidates, ?int $ignoreId = null): array
    {
        $windows = Assignment::busyWindowsFor($candidates->pluck('id'), $ignoreId);

        return $candidates->mapWithKeys(fn (User $c) => [$c->id => [
            'oneActivity' => ! $this->holdsIndividually($c),
            'busy'        => collect($windows[$c->id] ?? [])
                ->map(fn (array $w) => $w + ['label' => self::windowLabel($w)])
                ->values()
                ->all(),
        ]])->all();
    }

    /** "Petrol Station, 10 Feb – 12 Feb" - one window, said in a line. */
    private static function windowLabel(array $window): string
    {
        $from = \Illuminate\Support\Carbon::parse($window['from']);
        $to   = \Illuminate\Support\Carbon::parse($window['to']);

        try {
            $name = InspectionTypeController::resolve($window['type'])['name'];
        } catch (\Throwable $e) {
            $name = \Illuminate\Support\Str::headline($window['type']);
        }

        return $name . ', ' . ($from->equalTo($to)
            ? $from->format('j M')
            : $from->format('j M') . ' – ' . $to->format('j M'));
    }

    /**
     * Whether this officer is one of those who own a share and answer
     * for it alone, rather than working a shared target as a team.
     */
    private function holdsIndividually(User $user): bool
    {
        foreach (self::HOLD_INDIVIDUALLY as $role) {
            if ($user->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether these officers work a shared target or each own a share.
     *
     * Senior ranks hold their own: two Directors on one target would be
     * measured by a figure covering both their districts, which tells
     * neither of them anything. Inspectors work together.
     */
    private function sharingFor($members): string
    {
        foreach ($members as $m) {
            if ($this->holdsIndividually($m)) {
                return Assignment::INDIVIDUAL;
            }
        }

        return Assignment::TEAM;
    }

    /**
     * Turn "these officers, plus these districts" into one list of
     * member ids, resolving each district to its Director of Inspection
     * along the way.
     *
     * Naming a district is how a city-wide officer reaches a Director
     * now - there is exactly one per district, so picking the place
     * picks the person. Only for a city-wide assigner: a Director's own
     * district rides along as plain area metadata (read by
     * narrowToArea()), never as a recipient to resolve - resolving it
     * found the Director their own district belongs to, which is to
     * say themselves, silently added as a member of their own
     * assignment and then clashing with the very share they were
     * passing on.
     */
    private function resolveMembers(User $user, array $data): array
    {
        $explicitMembers = collect($data['members'] ?? []);
        $resolvedDirectors = collect();

        if (! empty($data['districts']) && $user->isCityWide()) {
            $resolvedDirectors = User::role('Director of Inspection')
                ->where('is_active', true)
                ->whereIn('district_id', $data['districts'])
                ->get();

            $unreached = collect($data['districts'])->diff($resolvedDirectors->pluck('district_id'));

            if ($unreached->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'districts' => 'There is no active Director of Inspection for '
                        . \App\Models\District::whereIn('id', $unreached)->pluck('name')->implode(', ') . '.',
                ]);
            }
        }

        $resolvedMembers = $explicitMembers->merge($resolvedDirectors->pluck('id'))->unique()->values();

        if ($resolvedMembers->isEmpty()) {
            throw ValidationException::withMessages([
                'members' => 'Choose at least one district, or at least one officer, to assign to.',
            ]);
        }

        $allowed = $this->candidatesFor($user)->pluck('id')->all();

        foreach ($explicitMembers as $id) {
            if (! in_array((int) $id, $allowed, true)) {
                throw ValidationException::withMessages([
                    'members' => 'One of those officers is not yours to assign work to.',
                ]);
            }
        }

        return $resolvedMembers->all();
    }

    /**
     * One inspection cannot honestly count toward two targets - checked
     * against every other active assignment for everyone being
     * assigned to, ignoring the one being edited where there is one.
     *
     * "One day, one activity" binds only an Inspector, who does the
     * single visit themselves. A Director or Senior Inspector holds
     * work to pass it on rather than to do it personally, so the same
     * day carrying a petrol assignment, a waste-water assignment and an
     * occupied-building assignment together is the ordinary case for
     * them - each bound for a different inspector below. See
     * Assignment::otherActivityClashFor().
     */
    private function assertNoClashes(array $memberIds, string $typeCode, $startsOn, $dueOn, ?int $ignoreId = null): void
    {
        $members = User::with('roles')->whereIn('id', $memberIds)->get()->keyBy('id');

        $clashing = [];
        $busy     = [];

        foreach ($memberIds as $id) {
            $member    = $members->get((int) $id);
            $dispatcher = $member && $this->holdsIndividually($member);

            if (Assignment::clashesFor((int) $id, $typeCode, $startsOn, $dueOn, $ignoreId)) {
                $clashing[] = $member?->name ?? ('User ' . $id);
            }

            if (! $dispatcher && Assignment::otherActivityClashFor((int) $id, $typeCode, $startsOn, $dueOn, $ignoreId)) {
                $busy[] = $member?->name ?? ('User ' . $id);
            }
        }

        if ($clashing) {
            throw ValidationException::withMessages([
                'members' => count($clashing) === 1
                    ? $clashing[0] . ' already holds an assignment of this kind over these dates.'
                    : implode(', ', $clashing) . ' already hold assignments of this kind over these dates.',
            ]);
        }

        if ($busy) {
            throw ValidationException::withMessages([
                'members' => count($busy) === 1
                    ? $busy[0] . ' already has a different activity assigned over these dates.'
                    : implode(', ', $busy) . ' already have a different activity assigned over these dates.',
            ]);
        }
    }

    /**
     * Every inspection category work may actually be assigned in,
     * grouped the way the configuration groups them.
     *
     * Public and static because the Work Plan offers the same list to
     * filter by - the same categories, named the same way, rather than
     * a second list that could drift from this one.
     */
    public static function assignableTypes(): array
    {
        $out = [];

        foreach (config('inspection_types.groups') as $group) {
            foreach ($group['types'] as $code => $type) {
                if ($type['live'] ?? false) {
                    $out[$group['label']][$code] = $type['name'];
                }
            }
        }

        return $out;
    }
}