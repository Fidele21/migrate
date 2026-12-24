<?php

namespace App\Http\Controllers;


use App\Mail\AccountCredentials;
use App\Models\District;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * User administration.
 *
 * Restricted to holders of the user.manage permission, which the
 * Administrator and District Administrator roles carry. Note that
 * either can create accounts but neither can ever sign a document -
 * the two capabilities are deliberately separated.
 *
 * Those two roles differ only in reach, and the difference is enforced
 * here rather than by the permission: user.manage names a capability
 * and cannot express an area, so a District Administrator is narrowed
 * by this controller alone. Every method that reads or changes an
 * account goes through scopedQuery() or guardScope(), and both forms
 * are offered only their own district and only the roles in
 * ASSIGNABLE_BY_DISTRICT. None of it is left to the form: a
 * district-bound administrator who posts another district's id, or a
 * role that would reach past their district, is refused on the server.
 */
class UserController extends Controller
{
    /** Roles that must be bound to exactly one district. */
    private const DISTRICT_BOUND = [
        'Inspector', 'Director of Inspection', 'DEA',
        'District Revenue Officer', 'Sector Revenue Officer', 'Hygiene and Sanitation Officer',
        'District Administrator',
        /* The secretariat's district desk. Held here rather than left
           out of both lists, which is the whole difference between it
           and the city Secretary below: a district secretary with no
           district would be narrowed to nothing at all - see
           FineImportController::scoped(), which falls back to
           district_id for anybody without inspection.view.all - so the
           district is required at creation, not hoped for. */
        'District Secretary',
    ];

    /**
     * What a District Administrator may hand out.
     *
     * Every role here is bound to one district, so an account created
     * by a district-bound administrator can only ever act inside the
     * district it was pinned to. That is why this is a list rather than
     * "anything but Administrator": Secretary, Recovery Officer and
     * Assistant Recovery Officer are not bound to a district at all,
     * and granting one would be a way to mint an account acting across
     * the whole city - an escape from the very scope the role exists to
     * impose.
     *
     * District Administrator is itself absent, so the role cannot
     * reproduce. A second one for a district is the city
     * Administrator's to create.
     */
    private const ASSIGNABLE_BY_DISTRICT = [
        'Inspector', 'Director of Inspection', 'DEA',
        'District Revenue Officer', 'Sector Revenue Officer',
        'Hygiene and Sanitation Officer',
        /* District Secretary belongs here and the city Secretary still
           does not, which is exactly the distinction this list is for:
           one is pinned to the district the administrator is pinned to,
           the other keeps the whole city's registry. */
        'District Secretary',
    ];

    /** Roles that operate across all districts. */
    private const CITY_WIDE = [
        'Senior Inspector', 'Chief Inspector', 'Administrator',
        /* The three city offices that read the whole of it. The City
           Manager is named here for the same reason the Mayors are: one
           office for all three districts, and an account pinned to one
           of them would read as district-bound to everything that asks
           while holding inspection.view.all regardless. */
        'Lord Mayor', 'Vice Mayor', 'City Manager',
        /* The City of Kigali's secretariat - one registry and one fine
           register for all three districts. Named here rather than left
           out of both lists, which is what it used to be: a role in
           neither keeps whatever district_id the form happened to post,
           and a Secretary carrying one reads as district-bound to
           everything that asks while holding inspection.view.all, which
           sees every district regardless. A secretary who is meant to
           keep one district's desk is given the District Secretary role
           instead, which is bound properly. */
        'Secretary',
        /* The One Stop Center is one office for the whole city - it
           grants permits across all three districts - so its four
           offices are city-wide and are never pinned to one. Named
           here rather than left out of both lists: a role in neither
           would keep whatever district_id the form happened to post,
           and an OSC account pinned to a district reads as
           district-bound to everything that asks (see
           User::isCityWide()) while the portal it opens is city-wide
           regardless. */
        'Chief of Urban Planning', 'Director of OSC', 'OSC Team Leader', 'OSC Officer',
    ];

    /** Roles narrower still - bound to one sector within their district. */
    private const SECTOR_BOUND = ['Sector Revenue Officer', 'Hygiene and Sanitation Officer'];

    public function index(Request $request)
    {
        $filters = [
            'role'        => $request->query('role'),
            /* 'none' names the city-wide accounts specifically - plain
               absence (no param at all) means "every district". */
            'district_id' => $request->query('district_id'),
            'status'      => $request->query('status'),
            'q'           => trim((string) $request->query('q', '')),
        ];

        $query = $this->scopedQuery()->with(['district', 'roles'])->orderBy('name');

        /* A district filter means nothing to an administrator who has
           only one district, and honouring it would be the one way to
           ask this page for somebody else's. Pinned to their own
           instead, so the bar reports where they are rather than
           offering a choice scopedQuery() would refuse underneath. */
        if (auth()->user()->administersOwnDistrictOnly()) {
            $filters['district_id'] = (string) auth()->user()->district_id;
        }

        if ($filters['role']) {
            $query->whereHas('roles', fn ($r) => $r->where('name', $filters['role']));
        }

        if ($filters['district_id'] === 'none') {
            $query->whereNull('district_id');
        } elseif ($filters['district_id']) {
            $query->where('district_id', $filters['district_id']);
        }

        if ($filters['status'] === 'active') {
            $query->where('is_active', true)->where('must_change_password', false);
        } elseif ($filters['status'] === 'inactive') {
            $query->where('is_active', false);
        } elseif ($filters['status'] === 'pending') {
            $query->where('must_change_password', true);
        }

        if ($filters['q']) {
            $term = $filters['q'];
            $query->where(fn ($w) => $w
                ->where('name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('employee_number', 'like', "%{$term}%"));
        }

        return view('users.index', [
            'users'       => $query->get(),
            'filters'     => $filters,
            'active'      => collect($filters)->filter()->count(),
            'roles'       => $this->filterableRoles(),
            'districts'   => $this->visibleDistricts(),
            /* Set only for a district-bound administrator, where it
               names whose accounts these are and stands in for a
               district filter that cannot move. */
            'ownDistrict' => auth()->user()->administersOwnDistrictOnly()
                                 ? auth()->user()->district
                                 : null,
        ]);
    }

    public function create()
    {
        return view('users.create', [
            'roles'          => $this->assignableRoles(),
            'districts'      => $this->visibleDistricts(),
            'districtBound'  => self::DISTRICT_BOUND,
            'cityWide'       => self::CITY_WIDE,
            'sectorBound'    => self::SECTOR_BOUND,
            'ownDistrict'    => auth()->user()->administersOwnDistrictOnly()
                                    ? auth()->user()->district
                                    : null,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name'            => ['required', 'string', 'max:120'],
            'email'           => ['required', 'email', 'max:180', 'unique:users,email'],
            'role'            => ['required', Rule::in($this->assignableRoles())],
            'district_id'     => ['nullable', 'exists:districts,id'],
            'sector'          => ['nullable', 'string', 'max:100'],
            'employee_number' => ['nullable', 'string', 'max:40'],
            'phone'           => ['nullable', 'string', 'max:30'],
        ]);

        $data = $this->applyScopeRules($data);

        // Generated rather than chosen by the administrator, so that nobody
        // but the holder ever knows a password this account will accept.
        $temporary = $this->temporaryPassword();

        $user = User::create([
            'name'                 => $data['name'],
            'email'                => $data['email'],
            'password'             => Hash::make($temporary),
            'district_id'          => $data['district_id'] ?? null,
            'sector'               => $data['sector'] ?? null,
            'employee_number'      => $data['employee_number'] ?? null,
            'phone'                => $data['phone'] ?? null,
            'is_active'            => true,
            'must_change_password' => true,
        ]);

        $user->assignRole($data['role']);

        $delivered = $this->emailCredentials($user, $temporary, false);

        return redirect()->route('users.index')
            ->with('status', "Account created for {$user->name} as {$data['role']}.")
            ->with('reset_user', $user->name)
            ->with('reset_email', $user->email)
            ->with('reset_password', $temporary)
            ->with('reset_delivered', $delivered);
    }

    public function edit(User $user)
    {
        $this->guardScope($user);

        return view('users.edit', [
            'user'          => $user->load('roles'),
            'roles'         => $this->assignableRoles($user),
            'districts'     => $this->visibleDistricts(),
            'districtBound' => self::DISTRICT_BOUND,
            'cityWide'      => self::CITY_WIDE,
            'sectorBound'   => self::SECTOR_BOUND,
            'ownDistrict'   => auth()->user()->administersOwnDistrictOnly()
                                   ? auth()->user()->district
                                   : null,
        ]);
    }

    /**
     * Correct an account's details.
     *
     * Covers who the person is, how they are reached and what they may do.
     * Passwords are not touched here - those go out by email and are reset
     * from the accounts list, so that an administrator never sets one.
     */
    public function update(Request $request, User $user)
    {
        $this->guardScope($user);

        $data = $request->validate([
            'name'            => ['required', 'string', 'max:120'],
            'email'           => ['required', 'email', 'max:180', Rule::unique('users', 'email')->ignore($user->id)],
            'role'            => ['required', Rule::in($this->assignableRoles($user))],
            'district_id'     => ['nullable', 'exists:districts,id'],
            'sector'          => ['nullable', 'string', 'max:100'],
            'employee_number' => ['nullable', 'string', 'max:40'],
            'phone'           => ['nullable', 'string', 'max:30'],
        ]);

        $data = $this->applyScopeRules($data);

        // An administrator changing their own role could strip the very
        // permission that lets anyone administer accounts, leaving the
        // system with no way back in. Reached through the form rather than
        // aborting, because it is an easy mistake to make.
        if ($user->id === auth()->id() && ! $user->hasRole($data['role'])) {
            throw ValidationException::withMessages([
                'role' => 'You cannot change your own role. Ask another administrator to do it.',
            ]);
        }

        $user->update([
            'name'            => $data['name'],
            'email'           => $data['email'],
            'district_id'     => $data['district_id'] ?? null,
            'sector'          => $data['sector'] ?? null,
            'employee_number' => $data['employee_number'] ?? null,
            'phone'           => $data['phone'] ?? null,
        ]);

        // syncRoles rather than assignRole: an account holds one role here,
        // and the old one has to go with the change.
        $user->syncRoles([$data['role']]);

        return redirect()->route('users.index')
            ->with('status', "{$user->name}'s account has been updated.");
    }

    /* ==============================================================
       Scope - what this administrator may see and touch

       Five questions, asked once each. An Administrator gets the whole
       city from all of them, which is what makes them a safe default:
       adding a method here cannot narrow the city role by accident,
       only the district-bound one.
       ============================================================== */

    /**
     * Every account this administrator may act on at all.
     *
     * The single gate on reading accounts. Returning a query rather
     * than a collection matters: index() filters and searches on top of
     * it, so the narrowing is inside the SQL and cannot be filtered
     * back open by a query string.
     */
    private function scopedQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $own = $this->ownDistrictId();

        return $own === null
            ? User::query()
            : User::query()->where('district_id', $own);
    }

    /**
     * The one district this administrator is confined to, or null for
     * a city Administrator who is confined to none.
     *
     * The single place the confinement is read, so the refusal below
     * cannot be forgotten at one call site: a district-bound
     * administrator with no district is a contradiction - District
     * Administrator is in DISTRICT_BOUND, which makes the field
     * required at creation - so it can only arrive as damaged data.
     * Refused outright rather than treated as "no district", because
     * where('district_id', null) is whereNull in Eloquent and would
     * quietly hand over every city-wide account instead, the
     * Administrators among them.
     */
    private function ownDistrictId(): ?int
    {
        $actor = auth()->user();

        if (! $actor->administersOwnDistrictOnly()) {
            return null;
        }

        abort_if($actor->district_id === null, 403,
            'Your account is not assigned to a district, so it cannot manage one. Ask an Administrator to set it.');

        return $actor->district_id;
    }

    /**
     * Refuse an account this administrator has no business touching.
     *
     * The counterpart to scopedQuery() for the methods that arrive with
     * a User already resolved by route binding - edit, update, toggle
     * and resetPassword - where the model is found before any scope has
     * been consulted.
     */
    private function guardScope(User $target): void
    {
        $own = $this->ownDistrictId();

        if ($own === null) {
            return;
        }

        abort_unless($target->district_id === $own, 403,
            'That account belongs to another district.');

        /* A peer in the same district passes the test above, which
           would leave one District Administrator able to reset
           another's password and sign in as them, or - because
           ASSIGNABLE_BY_DISTRICT has no administrative role in it -
           demote them on the next save of the edit form. Neither is a
           district's business to do to its own oversight, so an
           account that administers accounts is handled by the city
           Administrator alone. Their own account still passes, so
           correcting their own name or telephone is unaffected. */
        abort_if($target->id !== auth()->id() && $target->can('user.manage'), 403,
            'An administrator account can only be changed by a city Administrator.');
    }

    /**
     * The roles this administrator may assign.
     *
     * $subject is the account being edited, if there is one. It is
     * needed because a role the administrator may not hand out can
     * still be a role the account already holds, and leaving it out of
     * the list would make the edit form's select silently demote
     * whoever it was opened on. Only reachable for an account that
     * passed guardScope(), so this widens the list by exactly the role
     * already in front of them and nothing else.
     */
    private function assignableRoles(?User $subject = null): array
    {
        if (! auth()->user()->administersOwnDistrictOnly()) {
            return Role::orderBy('name')->pluck('name')->all();
        }

        $roles = self::ASSIGNABLE_BY_DISTRICT;

        if ($subject && ($held = $subject->roles->pluck('name')->first())) {
            $roles = array_unique(array_merge($roles, [$held]));
        }

        sort($roles);

        return $roles;
    }

    /** The districts this administrator may put an account into. */
    private function visibleDistricts()
    {
        $own = $this->ownDistrictId();

        return $own === null
            ? District::orderBy('name')->get()
            : District::where('id', $own)->get();
    }

    /**
     * The roles worth offering in the accounts list's own filter.
     *
     * Narrowed to what can actually appear in one district, so the
     * filter never offers a role - Administrator, a Mayor - that would
     * return an empty list by definition. DISTRICT_BOUND rather than
     * ASSIGNABLE_BY_DISTRICT, because a district may well contain the
     * District Administrator reading the page.
     */
    private function filterableRoles()
    {
        if (! auth()->user()->administersOwnDistrictOnly()) {
            return Role::orderBy('name')->pluck('name');
        }

        return Role::whereIn('name', self::DISTRICT_BOUND)->orderBy('name')->pluck('name');
    }

    /**
     * Keep role and district consistent, rather than trusting the form.
     *
     * Shared by creation and editing so the two can never drift apart.
     */
    private function applyScopeRules(array $data): array
    {
        $actor = auth()->user();

        /* The district is not a district-bound administrator's to
           choose, so it is overwritten rather than validated: whatever
           the form posted, the account lands in the administrator's own
           district. Done before the checks below so a role requiring a
           district still sees one, and safe against the city-wide
           branch because ASSIGNABLE_BY_DISTRICT and CITY_WIDE share no
           role - the overwrite can never be undone by it. */
        if ($actor->administersOwnDistrictOnly()) {
            $data['district_id'] = $actor->district_id;
        }

        if (in_array($data['role'], self::DISTRICT_BOUND, true) && empty($data['district_id'])) {
            throw ValidationException::withMessages([
                'district_id' => "A {$data['role']} must be assigned to exactly one district.",
            ]);
        }

        if (in_array($data['role'], self::CITY_WIDE, true)) {
            $data['district_id'] = null;   // city-wide roles are never district-bound
        }

        if (in_array($data['role'], self::SECTOR_BOUND, true)) {
            if (empty($data['sector'])) {
                throw ValidationException::withMessages([
                    'sector' => "A {$data['role']} must be assigned to exactly one sector.",
                ]);
            }

            $districtName = District::find($data['district_id'])?->name;
            $validSectors = array_keys(config('kigali')[$districtName] ?? []);

            if (! in_array($data['sector'], $validSectors, true)) {
                throw ValidationException::withMessages([
                    'sector' => 'Choose a sector that belongs to the selected district.',
                ]);
            }
        } else {
            $data['sector'] = null;   // a sector only means something for a sector-bound role
        }

        return $data;
    }

    /** Deactivate rather than delete. Accounts appear in the audit trail. */
    public function toggle(User $user)
    {
        $this->guardScope($user);

        if ($user->id === auth()->id()) {
            return back()->withErrors(['user' => 'You cannot deactivate your own account.']);
        }

        $user->update(['is_active' => ! $user->is_active]);

        return back()->with('status',
            $user->name . ' has been ' . ($user->is_active ? 'reactivated' : 'deactivated') . '.');
    }
    /**
     * Issue a temporary password.
     *
     * Shown to the administrator once and never stored in readable form.
     * The account is marked so the holder must set their own password
     * before reaching anything else, which means the administrator never
     * knows the password actually in use.
     */
    public function resetPassword(User $user)
    {
        abort_unless(auth()->user()->can('user.manage'), 403);

        $this->guardScope($user);

        abort_if($user->id === auth()->id(), 422,
            'Change your own password from My Account rather than resetting it here.');

        $temporary = $this->temporaryPassword();

        $user->forceFill([
            'password'             => Hash::make($temporary),
            'must_change_password' => true,
            'password_changed_at'  => null,
        ])->save();

        // A fresh password is also an unlock - see User::isLocked().
        $user->clearLoginLockout();

        // Any active sessions for this account are no longer valid.
        DB::table('sessions')->where('user_id', $user->id)->delete();

        $delivered = $this->emailCredentials($user, $temporary, true);

        return back()
            ->with('reset_user', $user->name)
            ->with('reset_email', $user->email)
            ->with('reset_password', $temporary)
            ->with('reset_delivered', $delivered);
    }

    /**
     * Clear the authenticator app from an account - the lost phone.
     *
     * The one remedy the holder cannot apply themselves, which is the
     * whole reason it exists: a phone that has been lost, replaced or
     * wiped takes the secret with it, and if the recovery codes went the
     * same way there is nothing left on the holder's side to prove
     * anything with.
     *
     * What this does NOT do is sign the holder in. It puts the account
     * back on its password alone, and for the four inspection ranks the
     * enrolment screen then meets them on their next sign-in and makes
     * them bind a new phone before they reach anything - see
     * App\Http\Middleware\RequireTwoFactor. So the account is never left
     * standing without a second factor; it is left with one enrolment's
     * worth of work to do.
     *
     * Sessions are dropped, as on a password reset. If the phone was
     * stolen rather than lost, a session it still holds open is exactly
     * what this is being asked about.
     *
     * Identify the caller before doing it. A plausible phone call is the
     * cheapest attack on any second factor there is, and this is the
     * button it is aimed at.
     */
    public function resetTwoFactor(User $user)
    {
        abort_unless(auth()->user()->can('user.manage'), 403);

        $this->guardScope($user);

        abort_if($user->id === auth()->id(), 422,
            'Set up your own authenticator app from My Account rather than resetting it here.');

        if (! $user->hasTwoFactorEnrolment()) {
            return back()->withErrors([
                'user' => $user->name . ' has no authenticator app set up, so there is nothing to reset.',
            ]);
        }

        $user->clearTwoFactor();

        DB::table('sessions')->where('user_id', $user->id)->delete();

        return back()->with('status',
            'The authenticator app has been cleared from ' . $user->name . "'s account. "
            . ($user->mustUseTwoFactor()
                ? 'They will be asked to set up a new one the next time they sign in.'
                : 'They now sign in with their password alone.'));
    }

    /**
     * Attempt to send the temporary password to its holder.
     *
     * A failure is reported and returned rather than thrown. The account has
     * already been created or reset by this point, and losing that to a mail
     * server problem would leave the administrator with a password nobody
     * can see. The screen keeps showing it either way, so a bounced email
     * only means it has to be handed over in person.
     */
    private function emailCredentials(User $user, string $temporary, bool $isReset): bool
    {
        try {
            Mail::to($user->email)->send(
                new AccountCredentials($user, $temporary, $isReset, auth()->user()?->name)
            );

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * A temporary password that can be read aloud without ambiguity.
     *
     * Avoids characters that are easily confused when written down or
     * spoken — no 0 and O, no 1, l and I.
     */
    private function temporaryPassword(): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits  = '23456789';

        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= $letters[random_int(0, strlen($letters) - 1)];
        }
        $out .= '-';
        for ($i = 0; $i < 4; $i++) {
            $out .= $digits[random_int(0, strlen($digits) - 1)];
        }

        return $out;
    }
}
