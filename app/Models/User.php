<?php

namespace App\Models;

use App\Mail\PasswordResetLink;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasRoles;

    /** Wrong passwords tolerated before the account locks itself for a while. */
    public const MAX_LOGIN_ATTEMPTS = 3;

    /** How long a lockout lasts, once triggered. */
    public const LOCKOUT_MINUTES = 15;

    /**
     * The offices that must sign in with an authenticator app as well
     * as a password.
     *
     * The inspection chain, end to end: the Inspector who records the
     * fieldwork and the three ranks above them that verify, approve and
     * seal it. These are the accounts whose signature closes a document
     * and whose decision a fine is issued on, so these are the accounts
     * where a stolen password must not be enough on its own.
     *
     * Everyone else may enrol - the panel on My Account is offered to
     * every account - but is not made to.
     */
    public const TWO_FACTOR_REQUIRED_ROLES = [
        'Chief Inspector',
        'Senior Inspector',
        'Director of Inspection',
        'Inspector',
    ];

    protected $fillable = [
        'name', 'email', 'password', 'district_id', 'sector',
        'employee_number', 'phone', 'is_active', 'must_change_password', 'position',
    ];

    /* failed_login_attempts and locked_until are deliberately not
       fillable - nothing a form ever sends should be able to set
       them. They move only through recordFailedLogin()/
       recordSuccessfulLogin() below.

       The four two_factor_* columns are left out for the same reason
       and more strongly: a mass-assignable two_factor_confirmed_at is a
       form field that switches somebody's second factor off. They move
       only through App\Http\Controllers\TwoFactorController and
       clearTwoFactor() below. */

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at'       => 'datetime',
            'password'                => 'hashed',
            'signature_registered_at' => 'datetime',
            'last_login_at'           => 'datetime',
            'is_active'               => 'boolean',
            'must_change_password' => 'boolean',
            'password_changed_at'  => 'datetime',
            'locked_until'          => 'datetime',

            /* The second factor. The secret and the recovery codes are
               encrypted at rest: a database copy taken for a restore
               test, or read by a backup operator, must not be enough to
               generate an officer's codes. */
            'two_factor_secret'         => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at'   => 'datetime',
            'two_factor_last_used_at'   => 'datetime',

            /* The emailed code. Hashed rather than encrypted - nothing
               ever needs to read it back, only to check a guess against
               it, which is the owner portal's rule for otp_hash too. */
            'two_factor_email_expires_at' => 'datetime',
            'two_factor_email_sent_at'    => 'datetime',
            'two_factor_email_attempts'   => 'integer',
        ];
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(UserCertificate::class)->latest('registered_at');
    }

    public function assignments(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Assignment::class, 'assignment_members')
                    ->withTimestamps();
    }

    /* ==============================================================
       Standing in for an absent officer
       ============================================================== */

    /** Handovers this account has asked colleagues to take on. */
    public function delegationsGiven(): HasMany
    {
        return $this->hasMany(RoleDelegation::class, 'delegator_id')->latest('starts_on');
    }

    /** Handovers this account has been asked to take on. */
    public function delegationsReceived(): HasMany
    {
        return $this->hasMany(RoleDelegation::class, 'delegate_id')->latest('starts_on');
    }

    /** Resolved once per instance; see actingDelegation(). */
    private bool $actingResolved = false;
    private ?RoleDelegation $acting = null;

    /**
     * The office this account is standing in for right now, if any.
     *
     * Asked by Gate::after on every single permission check, so the
     * answer is resolved once per instance and kept. Without that, a
     * screen listing forty documents and asking three permissions of
     * each would run a hundred and twenty identical queries.
     *
     * Deliberately not cached beyond the request. A handover lapses at
     * midnight Kigali, and an officer signed in through midnight must
     * lose it then rather than at their next sign-in.
     *
     * The table check is for migrations and for a database built up from
     * scratch, where a permission may well be asked before this table
     * exists - AppServiceProvider's own composer guards the same way.
     */
    public function actingDelegation(): ?RoleDelegation
    {
        if ($this->actingResolved) {
            return $this->acting;
        }

        $this->actingResolved = true;

        if (! $this->exists || ! self::delegationsTableExists()) {
            return $this->acting = null;
        }

        return $this->acting = $this->delegationsReceived()
            ->active()
            ->with('delegator')
            ->first();
    }

    /** Set once the table has been seen; see delegationsTableExists(). */
    private static bool $delegationsTableSeen = false;

    /**
     * Is there a role_delegations table to read?
     *
     * Asked because a permission may well be checked before this table
     * exists - during the migration that creates it, or on a database
     * being built from scratch - and AppServiceProvider's own composer
     * guards the same way.
     *
     * Only the affirmative answer is remembered. hasTable() queries the
     * schema, which is too much to repeat for every request when the
     * answer cannot change within one; but a false must not be cached,
     * or a test that checks a permission before migrating would poison
     * the answer for every test after it in the same process.
     */
    private static function delegationsTableExists(): bool
    {
        if (self::$delegationsTableSeen) {
            return true;
        }

        return self::$delegationsTableSeen = \Schema::hasTable('role_delegations');
    }

    public function isActing(): bool
    {
        return $this->actingDelegation() !== null;
    }

    /** The name of the office being stood in for, if any. */
    public function actingOffice(): ?string
    {
        return $this->actingDelegation()?->office;
    }

    /**
     * Does a handover in force give this account the named permission?
     *
     * The one question Gate::after asks. Nothing here calls can(), which
     * is what keeps that hook from recursing into itself.
     */
    public function actingGrants(string $permission): bool
    {
        return (bool) $this->actingDelegation()?->grants($permission);
    }

    /**
     * Does this account hold the named office right now - as its own
     * role, or by standing in for it?
     *
     * The role-shaped twin of actingGrants(). Gate::after lends an
     * absent officer's permissions to their stand-in, which answers the
     * hundred and fifty places that ask can(); it cannot answer the
     * places that ask which office somebody holds, because a handover
     * grants authority and never touches hasRole().
     *
     * Assigning work is the whole of that remainder. It has no
     * permission of its own - RolePermissionSeeder defines none - and is
     * gated on the rank itself, because who may assign to whom is a
     * question about the chain of command rather than about a
     * capability: see AssignmentController::MAY_ASSIGN_TO, which is a
     * map of ranks to the ranks below them.
     *
     * So this is where a handover reaches those checks, and it is stated
     * once here for the reason Gate::after gives: a screen that quietly
     * refuses an acting officer with no explanation is the worse of the
     * two failures.
     */
    public function holdsOffice(string $office): bool
    {
        return $this->hasRole($office) || $this->actingOffice() === $office;
    }

    /**
     * The officer this account is covering for, if any.
     *
     * holdsOffice() answers what authority is held; this answers whose
     * desk it came from, which is a different question and the one
     * anything keyed to a person rather than to a rank has to ask. An
     * assignment is held by a named officer, so a stand-in reaching the
     * work of an absent Director reaches it through them - see
     * Assignment::holderIdFor().
     */
    public function standingInFor(): ?User
    {
        return $this->actingDelegation()?->delegator;
    }

    /**
     * Any one of several offices, held or stood in for.
     *
     * @param string[] $offices
     */
    public function holdsAnyOffice(array $offices): bool
    {
        return $this->hasAnyRole($offices)
            || in_array($this->actingOffice(), $offices, true);
    }

    /**
     * Does this account hold the permission as itself, setting any
     * handover aside?
     *
     * Spatie's own check, which reads the account's roles directly and
     * never passes through the Gate - so unlike can(), it cannot see a
     * handover. Asked where the distinction is the whole point: an
     * officer may close a report of their own fieldwork if the office is
     * theirs, and only conditionally if it is merely lent to them. See
     * Document::signatureOwedBy().
     */
    public function holdsInOwnRight(string $permission): bool
    {
        return $this->checkPermissionTo($permission);
    }

    /**
     * The office this account may hand over while away, if any.
     *
     * Only the three single-owner stages of the approval chain, and only
     * where the account actually holds one of them.
     */
    public function officeToDelegate(): ?string
    {
        foreach (RoleDelegation::DELEGABLE as $office) {
            if ($this->hasRole($office)) {
                return $office;
            }
        }

        return null;
    }

    public function mayDelegateOffice(): bool
    {
        return $this->officeToDelegate() !== null;
    }

    /**
     * The colleagues this account may ask to stand in.
     *
     * Active accounts holding one of the roles RoleDelegation::STAND_INS
     * names for this office. A district office draws from its own
     * district, because that is where its work is and its stand-in needs
     * no reach it does not already have; a city office draws city-wide.
     */
    public function standInCandidates(): \Illuminate\Database\Eloquent\Collection
    {
        $office = $this->officeToDelegate();

        if (! $office) {
            return new \Illuminate\Database\Eloquent\Collection();
        }

        $query = static::role(RoleDelegation::STAND_INS[$office])
            ->where('is_active', true)
            ->where('id', '!=', $this->id);

        if (! $this->isCityWide()) {
            $query->where('district_id', $this->district_id);
        }

        return $query->orderBy('name')->get();
    }

    /**
     * The certificate this person signs with, if they have registered one.
     *
     * A withdrawn certificate is kept so its old signatures stay
     * verifiable, but it is never the one offered for signing.
     */
    public function activeCertificate(): ?UserCertificate
    {
        return $this->certificates()->whereNull('revoked_at')->first();
    }

    public function canSignWithCertificate(): bool
    {
        return (bool) $this->activeCertificate()?->isUsable();
    }

    public function isCityWide(): bool
    {
        return $this->district_id === null;
    }

    /**
     * Does this account's reach include the given district?
     *
     * The single funnel for that question - some two dozen call sites ask
     * it, and a handover has to be visible at every one of them, so it is
     * answered here rather than at any of them.
     *
     * A handover carries its own reach, snapshotted when it was agreed.
     * In the pools RoleDelegation::STAND_INS allows it never actually
     * widens anything - a district's Director is covered by that
     * district's own inspectors, and the two city offices by each other -
     * but the reach travels with the office rather than being assumed to
     * match, so an account is never left holding an office it cannot see
     * the work of.
     *
     * isCityWide() is deliberately left alone. It answers what an account
     * IS, which the org chart, the Work Plan's scope and account
     * administration all read, and an eight-day handover does not change
     * any of those.
     */
    public function coversDistrict(?int $districtId): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->isCityWide() || $this->district_id === $districtId) {
            return true;
        }

        $acting = $this->actingDelegation();

        return $acting !== null
            && ($acting->district_id === null || $acting->district_id === $districtId);
    }

    /**
     * Does this account read the whole city's work, rather than one
     * district's?
     *
     * isCityWide() asks the same thing of the account alone. This asks it
     * of the authority actually being exercised today, which is what a
     * listing has to narrow by: an officer standing in for a city office
     * must see the city's queue, or the office has been handed over in
     * name only. See Document::scopeAwaitingAction().
     */
    public function readsWholeCity(): bool
    {
        if ($this->isCityWide()) {
            return true;
        }

        $acting = $this->actingDelegation();

        return $acting !== null && $acting->district_id === null;
    }

    /**
     * The office this person is acting in, as the record should state it.
     *
     * document_signatures.signer_role and document_transitions.actor_role
     * both store the role held at the moment of acting, stored rather
     * than derived so that a later change of post cannot rewrite what a
     * document says about itself. An acting officer is the case that
     * makes that worth having: the record has to show both who they are
     * and whose authority they used, because a notice contested two years
     * from now is answered by this and nothing else.
     */
    public function roleForRecord(?string $permission = null): string
    {
        $own = $this->position ?: ($this->roles->pluck('name')->first() ?? '—');

        $office = $this->actingOffice();

        if (! $office) {
            return $own;
        }

        /* Which authority this particular act used, where the caller can
           say. Standing in for a neighbouring office does not make every
           act a borrowed one: a Senior Inspector covering for the Chief
           still verifies letters at their own stage under their own
           office, and only the approval that follows is lent. Those are
           two rows in the log, and labelling both as borrowed would
           misreport the one thing these columns exist to report.

           With no permission named the handover is stated, since the act
           cannot be attributed any more precisely than that. */
        if ($permission !== null && $this->holdsInOwnRight($permission)) {
            return $own;
        }

        return $own . ' (acting for ' . $office . ')';
    }

    /**
     * A sector-bound account - a Sector Revenue Officer or a Hygiene
     * and Sanitation Officer - narrower still than a district-bound
     * one. district_id is still set for these roles (a sector lives
     * within a district), so this is an extra narrowing on top of
     * coversDistrict(), not an alternative to it.
     */
    public function isSectorBound(): bool
    {
        return ! $this->isCityWide() && filled($this->sector);
    }

    /**
     * Carries user.manage, but only over the accounts of its own
     * district - a District Administrator.
     *
     * A role check rather than a permission, the same shape as
     * needsPaymentConfirmation() below: the two administrative roles
     * share one user.manage and differ only in how far it reaches,
     * which is held on the account as district_id. The narrowing that
     * follows from it lives in UserController - the list it reads, the
     * districts and roles its forms offer, and the guard on editing,
     * resetting or deactivating an account. Asked here so that who is
     * narrowed is answered in one place rather than by a role name
     * spelled out at each of those call sites.
     */
    public function administersOwnDistrictOnly(): bool
    {
        return $this->hasRole('District Administrator');
    }

    /**
     * An Assistant Recovery Officer records a payment the same way a
     * Recovery Officer, District Revenue Officer or Sector Revenue
     * Officer does, but is not yet trusted to make it count on its
     * own - it sits unconfirmed until a Recovery Officer reviews it.
     * A role check rather than a permission: the four share the same
     * fine.payment.update, exactly as the three revenue roles already
     * share one permission list and differ only by account attribute.
     */
    public function needsPaymentConfirmation(): bool
    {
        return $this->hasRole('Assistant Recovery Officer');
    }

    /**
     * Oversees inspectors' own fieldwork, rather than being one of them
     * or standing entirely outside the inspection chain.
     *
     * One definition, asked by the Assignments/Work Plan list, Staff
     * Performance and the Overview dashboard alike - stated once so the
     * three cannot drift apart on who counts as a supervisor.
     */
    public function supervisesInspectors(): bool
    {
        /* Offices rather than roles: an officer standing in for a
           Director supervises that district's inspectors for the days of
           the handover, which is the whole point of handing the office
           over. Only the three inspection ranks are delegable at all -
           see RoleDelegation::DELEGABLE - so the oversight roles here
           answer on their own account, exactly as they always did. */
        return $this->holdsAnyOffice([
            'Director of Inspection', 'Senior Inspector', 'Chief Inspector',
            'Lord Mayor', 'Vice Mayor', 'DEA',
        ]);
    }

    /**
     * Oversees the Directors of Inspection, rather than being one of
     * them.
     *
     * Who may read a Director's review marking on the Monitor screen -
     * how promptly each district's Director has cleared the reports its
     * teams sent up for sealing. The two ranks that task a Director at
     * all (AssignmentController::MAY_ASSIGN_TO), and the three offices
     * that already read the whole unit's performance on that same
     * screen: a Lord Mayor who can see every inspector's timeliness and
     * not the desk those reports go to would be reading half a chain.
     *
     * Not a Director. They are the ones marked, they read their own
     * marking on their own desk - see
     * App\Http\Controllers\DirectorMarkController - and another
     * district's Director is a peer rather than a supervisor.
     *
     * Offices rather than roles, for the reason supervisesInspectors()
     * gives: an officer standing in for a Senior Inspector holds that
     * office's oversight for the days of the handover.
     */
    public function supervisesDirectors(): bool
    {
        return $this->holdsAnyOffice([
            'Senior Inspector', 'Chief Inspector', 'Lord Mayor', 'Vice Mayor', 'DEA',
        ]);
    }

    /**
     * Whether this officer ever hands work down the chain - the three
     * ranks AssignmentController::MAY_ASSIGN_TO actually lets assign,
     * held outright or stood in for.
     *
     * Asked by the sidebar so "Assign" is offered only to someone who
     * could do something there. Anyone else - an Inspector of their own
     * account, who reaches their own work plan through My Box instead -
     * sees an empty list and nothing to create, which is not a page, it
     * is a dead end with a link. An Inspector covering for their
     * Director is not anyone else: the link has to appear, or the office
     * has been handed over without the work that defines it.
     */
    public function mayAssignWork(): bool
    {
        return $this->holdsAnyOffice(['Chief Inspector', 'Senior Inspector', 'Director of Inspection']);
    }

    /**
     * How far this account reads the Work Plan.
     *
     * 'city'     - the whole city's plan, every district, however it was
     *              drawn up. The four City of Kigali offices - the Lord
     *              Mayor, the Vice Mayor, the Chief Inspector and the
     *              Senior Inspector - read the plan this way.
     * 'district' - one district's plan: the Director of Inspection who
     *              draws it up, and the DEA who oversees that district.
     * 'own'      - only the work this officer takes part in: an
     *              Inspector, or a Hygiene and Sanitation Officer.
     * null       - no part in field work at all, and so no plan to read:
     *              a Secretary, a Recovery Officer, an Administrator.
     *
     * Which of the first two an overseeing role gets is the account's
     * own binding rather than the role name: the role says the office
     * oversees rather than inspects, district_id says how much of the
     * city that particular account was made to see. A Senior Inspector
     * posted to one district reads that district, and the Director of a
     * district reads theirs, by the same single rule.
     *
     * Asked of the office, so that a stand-in reads the plan they have
     * been given the drawing up of - an Inspector covering for their
     * Director would otherwise be handed the authority to give work out
     * across the district and a plan showing only their own share of it.
     * The binding is still the account's own, which is what keeps that
     * at the district and not the city.
     */
    public function workPlanScope(): ?string
    {
        $oversees = $this->holdsAnyOffice([
            'Lord Mayor', 'Vice Mayor', 'Chief Inspector', 'Senior Inspector',
            'Director of Inspection', 'DEA',
        ]);

        if ($oversees) {
            return $this->isCityWide() ? 'city' : 'district';
        }

        if ($this->hasAnyRole(['Inspector', 'Hygiene and Sanitation Officer'])) {
            return 'own';
        }

        return null;
    }

    public function maySeeWorkPlan(): bool
    {
        return $this->workPlanScope() !== null;
    }

    /**
     * The two city elected offices, as distinct from the DEA, Senior
     * Inspector and Director of Inspection - the oversight roles that
     * also sit somewhere in the approval chain.
     *
     * Asked by the sidebar to trim Appeals, Combined Reports and Work
     * Plan from the menu for these two alone: both still hold the
     * permissions behind those screens, this only keeps the links off
     * the Lord Mayor's and the Vice Mayor's own dashboard, which must
     * match each other and not the Chief Inspector's.
     */
    public function isCityMayor(): bool
    {
        return $this->hasAnyRole(['Lord Mayor', 'Vice Mayor']);
    }

    /* ==============================================================
       The second factor
       ============================================================== */

    /**
     * Does signing in to this account ask for a code as well as a
     * password?
     *
     * The confirmed timestamp and not the secret, because the secret is
     * written as soon as the QR code is drawn. An account that opened
     * the enrolment screen, scanned nothing and closed it again holds a
     * secret no app has a copy of, and treating that as enrolled would
     * lock the holder out of their own account on their next sign-in.
     */
    public function twoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /**
     * Is this one of the offices that must enrol - see
     * TWO_FACTOR_REQUIRED_ROLES.
     *
     * Asked of the account's own roles rather than of holdsAnyOffice(),
     * deliberately, and this is the one place in this class where that
     * distinction goes the other way from the rest.
     *
     * Everything else here asks what authority is being exercised today,
     * because a stand-in must be able to do the absent officer's work.
     * This asks what the account IS, because enrolling a phone is not an
     * act of authority - it is a standing property of the person's post,
     * arranged once. A Secretary covering a Senior Inspector for eight
     * days should not be met by a mandatory enrolment screen on the
     * morning the handover starts and have it withdrawn the morning it
     * ends; and the four inspection ranks are already on the list in
     * their own right, so a handover inside the chain changes nothing.
     */
    public function mustUseTwoFactor(): bool
    {
        return $this->hasAnyRole(self::TWO_FACTOR_REQUIRED_ROLES);
    }

    /** Required to enrol, and has not yet finished doing so. */
    public function mustRegisterTwoFactor(): bool
    {
        return ! $this->twoFactorEnabled() && $this->mustUseTwoFactor();
    }

    /**
     * The ways this account can be sent, or shown, a sign-in code.
     *
     * Email is always one of them: every account has an address, so
     * every account has a second factor from the moment this shipped,
     * with nothing to set up first. The app joins it once enrolled.
     *
     * Order matters - it is the order the chooser lists them in, and
     * the app goes last because it is the one some accounts will not
     * have. Returned as method => label pairs so the screen does not
     * have to know what a method is called.
     *
     * @return array<string,string>
     */
    public function twoFactorMethods(): array
    {
        $methods = ['email' => 'Email'];

        if ($this->twoFactorEnabled()) {
            $methods['app'] = 'Authenticator app';
        }

        return $methods;
    }

    /**
     * The address, shown with most of it taken out.
     *
     * An officer has to recognise which inbox to open, and a sign-in
     * screen is readable by whoever is standing behind them - so enough
     * to recognise, and not enough to write down. Two letters and the
     * domain, which is the shape every bank and government portal uses:
     *
     *     fidele.habimana@kicukiro.gov.rw  ->  fi*************@kicukiro.gov.rw
     *
     * A very short local part gets no plain letters at all rather than
     * being shown almost whole.
     */
    public function maskedEmail(): string
    {
        $at = strrpos((string) $this->email, '@');

        if ($at === false) {
            return '•••';
        }

        $local  = substr($this->email, 0, $at);
        $domain = substr($this->email, $at);
        $shown  = strlen($local) > 4 ? 2 : 0;

        return substr($local, 0, $shown) . str_repeat('*', strlen($local) - $shown) . $domain;
    }

    /* --------------------------------------------------------------
       The emailed code

       The owner portal's one-time code under another name - see
       App\Models\OwnerInvitation::issueOtp(), verifyOtp() and the
       pair of guards beside them. The reasoning there applies here
       unchanged and is not repeated; what differs is noted.
       -------------------------------------------------------------- */

    /**
     * Issue a fresh code and return it in plain for the one caller that
     * has to put it in an email.
     *
     * Returned rather than mailed from here, for the reason the owner
     * portal's own docblock gives: a model that sends email cannot be
     * tested without a mail fake, and the caller is what knows whether
     * the send succeeded.
     */
    public function issueSignInCode(): string
    {
        $length = (int) config('two_factor.email.length', 6);

        /* random_int, not rand or mt_rand. A predictable code on a
           verification step is the same defect as a predictable token. */
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);

        $this->forceFill([
            'two_factor_email_hash'       => Hash::make($code),
            'two_factor_email_expires_at' => now()->addMinutes((int) config('two_factor.email.ttl_minutes', 10)),
            'two_factor_email_sent_at'    => now(),
            'two_factor_email_attempts'   => 0,
        ])->save();

        return $code;
    }

    /** Is a code outstanding - issued, unspent and not yet expired? */
    public function hasSignInCodePending(): bool
    {
        return $this->two_factor_email_hash !== null
            && $this->two_factor_email_expires_at !== null
            && $this->two_factor_email_expires_at->isFuture()
            && ! $this->signInCodeIsLocked();
    }

    /** Too many wrong guesses at the current code. */
    public function signInCodeIsLocked(): bool
    {
        return $this->two_factor_email_attempts >= (int) config('two_factor.email.max_attempts', 5);
    }

    /** A new code may not be asked for yet. */
    public function signInCodeResendTooSoon(): bool
    {
        $wait = (int) config('two_factor.email.resend_seconds', 60);

        return $this->two_factor_email_sent_at !== null
            && $this->two_factor_email_sent_at->copy()->addSeconds($wait)->isFuture();
    }

    /** Seconds until another code may be asked for. */
    public function signInCodeResendIn(): int
    {
        if (! $this->signInCodeResendTooSoon()) {
            return 0;
        }

        $wait = (int) config('two_factor.email.resend_seconds', 60);

        return max(1, (int) ceil(
            now()->diffInSeconds($this->two_factor_email_sent_at->copy()->addSeconds($wait))
        ));
    }

    /**
     * Check a code typed back from an inbox.
     *
     * Every failure costs an attempt, including one against a code that
     * has expired - a submission is still a guess, and not counting it
     * would leave a window in which guessing is free.
     *
     * A correct code is consumed on the way out, so it cannot be
     * replayed: not on a second device, not by whoever read it over a
     * shoulder, not from a request sitting in a proxy log.
     */
    public function verifySignInCode(string $code): bool
    {
        if ($this->two_factor_email_hash === null || $this->signInCodeIsLocked()) {
            return false;
        }

        if ($this->two_factor_email_expires_at === null || $this->two_factor_email_expires_at->isPast()) {
            $this->increment('two_factor_email_attempts');

            return false;
        }

        if (! Hash::check($code, $this->two_factor_email_hash)) {
            $this->increment('two_factor_email_attempts');

            return false;
        }

        $this->clearSignInCode();

        return true;
    }

    public function clearSignInCode(): void
    {
        $this->forceFill([
            'two_factor_email_hash'       => null,
            'two_factor_email_expires_at' => null,
            'two_factor_email_attempts'   => 0,
        ])->save();
    }

    /**
     * Is there an enrolment on this account for an administrator to
     * clear - finished or half-finished?
     *
     * Reads the stored columns without decrypting them, deliberately.
     * The question is only whether something is there, and the
     * administrator's account list asks it of every row on the page: an
     * encrypted column that cannot be decrypted - after an APP_KEY
     * rotation, say - would throw, and it would throw on the one screen
     * an administrator would be using to put things right.
     */
    public function hasTwoFactorEnrolment(): bool
    {
        return $this->two_factor_confirmed_at !== null
            || $this->getRawOriginal('two_factor_secret') !== null;
    }

    /**
     * How many recovery codes are left unspent.
     *
     * Shown on My Account so that an officer who has used six of their
     * eight is told before they reach the last one, rather than after.
     */
    public function twoFactorRecoveryCodesLeft(): int
    {
        return count($this->two_factor_recovery_codes ?? []);
    }

    /**
     * Take the second factor off the account entirely.
     *
     * All four columns together. Clearing the confirmation and leaving
     * the secret would leave a key behind that the next enrolment would
     * silently reuse - so the holder would be shown a QR code for a
     * secret their old phone still has.
     */
    public function clearTwoFactor(): void
    {
        $this->forceFill([
            'two_factor_secret'         => null,
            'two_factor_confirmed_at'   => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_used_at'   => null,
        ])->save();
    }

    /**
     * Still waiting out a lockout from three wrong passwords in a row.
     * Checked before the password is even looked at - see
     * AuthController::login() - so a correct password typed into a
     * locked account still has to wait rather than slipping through.
     */
    public function isLocked(): bool
    {
        return $this->locked_until && $this->locked_until->isFuture();
    }

    /** How much longer the lockout has to run, in minutes, rounded up. */
    public function lockedForMinutes(): int
    {
        return $this->locked_until ? max(1, (int) ceil(now()->diffInSeconds($this->locked_until) / 60)) : 0;
    }

    /**
     * One more wrong password. The count only ever grows towards a
     * lock - it is reset only by a success, never by the passage of
     * time - and once it reaches MAX_LOGIN_ATTEMPTS a fresh lockout
     * window starts, overwriting any that was already running out.
     */
    public function recordFailedLogin(): void
    {
        $attempts = $this->failed_login_attempts + 1;

        $this->forceFill([
            'failed_login_attempts' => $attempts,
            'locked_until' => $attempts >= self::MAX_LOGIN_ATTEMPTS
                ? now()->addMinutes(self::LOCKOUT_MINUTES)
                : $this->locked_until,
        ])->save();
    }

    /**
     * A clean sign-in, or a password set by any route (self-service
     * reset, the forced change screen, or an administrator's reset) -
     * all three are "this is the account holder, trust them again".
     */
    public function clearLoginLockout(): void
    {
        $this->forceFill(['failed_login_attempts' => 0, 'locked_until' => null])->save();
    }

    /**
     * Sent in place of Laravel's own ResetPasswordNotification, so a
     * reset link arrives in the same City of Kigali branded template
     * every other account email already uses (see AccountCredentials)
     * rather than the framework's generic one.
     */
    public function sendPasswordResetNotification($token): void
    {
        Mail::to($this)->send(new PasswordResetLink($this, $token));
    }
}
