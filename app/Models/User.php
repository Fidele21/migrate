<?php

namespace App\Models;

use App\Mail\PasswordResetLink;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasRoles;

    /** Wrong passwords tolerated before the account locks itself for a while. */
    public const MAX_LOGIN_ATTEMPTS = 3;

    /** How long a lockout lasts, once triggered. */
    public const LOCKOUT_MINUTES = 15;

    protected $fillable = [
        'name', 'email', 'password', 'district_id', 'sector',
        'employee_number', 'phone', 'is_active', 'must_change_password', 'position',
    ];

    /* failed_login_attempts and locked_until are deliberately not
       fillable - nothing a form ever sends should be able to set
       them. They move only through recordFailedLogin()/
       recordSuccessfulLogin() below. */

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

    public function coversDistrict(?int $districtId): bool
    {
        if (! $this->is_active) {
            return false;
        }
        return $this->isCityWide() || $this->district_id === $districtId;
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
        return $this->hasAnyRole([
            'Director of Inspection', 'Senior Inspector', 'Chief Inspector',
            'Lord Mayor', 'Vice Mayor', 'DEA',
        ]);
    }

    /**
     * Whether this role ever hands work down the chain - the three
     * ranks AssignmentController::MAY_ASSIGN_TO actually lets assign.
     *
     * Asked by the sidebar so "Assign" is offered only to someone who
     * could do something there. Every other role - Inspector included,
     * who reaches their own work plan through My Box instead - sees an
     * empty list and nothing to create, which is not a page, it is a
     * dead end with a link.
     */
    public function mayAssignWork(): bool
    {
        return $this->hasAnyRole(['Chief Inspector', 'Senior Inspector', 'Director of Inspection']);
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
     */
    public function workPlanScope(): ?string
    {
        $oversees = $this->hasAnyRole([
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
