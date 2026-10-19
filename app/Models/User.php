<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasRoles;

    protected $fillable = [
        'name', 'email', 'password', 'district_id', 'sector',
        'employee_number', 'phone', 'is_active', 'must_change_password', 'position',
    ];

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
}
