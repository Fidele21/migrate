<?php

namespace App\Models;

use App\Support\Kigali;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Permission\Models\Role;

/**
 * One officer standing in for another while they are away.
 *
 * The record of the handover and the authority itself, in one row. There
 * is no second place where an acting officer's powers are written down:
 * what they may do is whatever the office named in `office` may do, read
 * off that role as it actually stands, and it is theirs only on the days
 * between starts_on and ends_on.
 *
 * Nothing here is ever switched on or off by a job. isActive() is asked
 * fresh on every permission check, so the handover begins and lapses on
 * its own - see the migration for why that matters in an application
 * with no scheduler.
 */
class RoleDelegation extends Model
{
    public const REQUESTED = 'requested';
    public const ACCEPTED  = 'accepted';
    public const DECLINED  = 'declined';
    public const REVOKED   = 'revoked';

    /**
     * The offices that may be handed over.
     *
     * The three stages of the approval chain that have exactly one owner,
     * and so exactly one person whose absence stops the chain. Everything
     * else either has several holders (an Inspector's fieldwork, the
     * revenue desks) or stands outside the chain altogether (the Mayors
     * and the DEA, who read the record and never act on it), and neither
     * needs a stand-in.
     */
    public const DELEGABLE = [
        'Director of Inspection',
        'Senior Inspector',
        'Chief Inspector',
    ];

    /**
     * Who may be asked to stand in for each office.
     *
     * The Director's work is a district's work, so the stand-in comes
     * from that district's own inspectors - they already hold the
     * district's reach, and asking them to act adds authority without
     * widening where it reaches.
     *
     * The Senior and the Chief Inspector sit at City of Kigali level, and
     * the only city-wide officers with inspection authority are each
     * other. That is not a shortcut: the Mayors and the DEA are city-wide
     * too, but document.approve is the one permission deliberately
     * withheld from them - see RolePermissionSeeder - because oversight
     * must not be able to sign the record it oversees. So these two cover
     * each other, which is what makes Document::reviewPathFor() necessary.
     */
    public const STAND_INS = [
        'Director of Inspection' => ['Inspector'],
        'Senior Inspector'       => ['Chief Inspector'],
        'Chief Inspector'        => ['Senior Inspector'],
    ];

    protected $fillable = [
        'delegator_id', 'delegate_id', 'office', 'district_id',
        'starts_on', 'ends_on', 'status', 'reason',
        'requested_at', 'responded_at', 'decline_reason',
        'revoked_at', 'revoked_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_on'    => 'immutable_date',
            'ends_on'      => 'immutable_date',
            'requested_at' => 'datetime',
            'responded_at' => 'datetime',
            'revoked_at'   => 'datetime',
        ];
    }

    /* ==============================================================
       Relations
       ============================================================== */

    public function delegator(): BelongsTo { return $this->belongsTo(User::class, 'delegator_id'); }
    public function delegate(): BelongsTo  { return $this->belongsTo(User::class, 'delegate_id'); }
    public function district(): BelongsTo  { return $this->belongsTo(District::class); }
    public function revokedBy(): BelongsTo { return $this->belongsTo(User::class, 'revoked_by'); }

    /* ==============================================================
       Is it in force?
       ============================================================== */

    /**
     * Agreed to, not withdrawn, and today is one of its days.
     *
     * The whole of "does this person hold the office right now". Derived
     * rather than stored, which is what makes the handover lapse by
     * itself: on the morning after ends_on this returns false without
     * anything having had to run overnight.
     */
    public function isActive(): bool
    {
        return $this->status === self::ACCEPTED
            && $this->revoked_at === null
            && $this->covers(Kigali::today());
    }

    /** Agreed to, but its first day has not arrived yet. */
    public function isScheduled(): bool
    {
        return $this->status === self::ACCEPTED
            && $this->revoked_at === null
            && $this->todayInKigali() < $this->starts_on->format('Y-m-d');
    }

    /** Ran its course. */
    public function hasLapsed(): bool
    {
        return $this->status === self::ACCEPTED
            && $this->revoked_at === null
            && $this->todayInKigali() > $this->ends_on->format('Y-m-d');
    }

    /**
     * Today's day label in Kigali.
     *
     * A label rather than a moment, for the reason covers() gives: these
     * are comparisons between calendar days, and a Kigali midnight
     * compared against a UTC one is off by two hours in the direction
     * that matters.
     */
    private function todayInKigali(): string
    {
        return Kigali::today()->format('Y-m-d');
    }

    /**
     * Does a given day fall inside the period handed over?
     *
     * Asked of today to decide whether the handover is in force, and
     * asked of an inspection's own date to decide whether an acting
     * Director may close a report they were on the visit for - see
     * Document::signatureOwedBy(). One definition for both, so the
     * question "is this day inside the handover" cannot come to be
     * answered two ways.
     */
    public function covers(?\DateTimeInterface $day): bool
    {
        if (! $day) {
            return false;
        }

        /* Compared as calendar days, by their labels, and deliberately
           not as instants. Kigali::today() is midnight in Kigali, which
           is 22:00 the previous day in UTC, while a date column casts to
           midnight UTC - so comparing the two as moments in time put a
           handover starting today out of force until tomorrow. Choosing
           the right day is a question about time zones and is settled in
           Kigali::today(); whether that day falls in a period is a
           question about days, and has no time zone in it at all.

           String comparison is safe here because an ISO date sorts
           lexically in the same order it sorts chronologically. */
        $day = $day->format('Y-m-d');

        return $day >= $this->starts_on->format('Y-m-d')
            && $day <= $this->ends_on->format('Y-m-d');
    }

    /** In force today, as a query. */
    public function scopeActive($query)
    {
        $today = Kigali::today()->toDateString();

        return $query->where('status', self::ACCEPTED)
                     ->whereNull('revoked_at')
                     ->whereDate('starts_on', '<=', $today)
                     ->whereDate('ends_on', '>=', $today);
    }

    /**
     * Accepted and not yet finished - in force today, or due to be.
     *
     * What an overlap check has to ask about, since two handovers of one
     * office must not be agreed over the same days even when neither has
     * started yet.
     */
    public function scopeStanding($query)
    {
        return $query->where('status', self::ACCEPTED)
                     ->whereNull('revoked_at')
                     ->whereDate('ends_on', '>=', Kigali::today()->toDateString());
    }

    public function scopeAwaitingAnswer($query)
    {
        return $query->where('status', self::REQUESTED);
    }

    /**
     * Where this handover stands, in words, for a screen to show.
     *
     * Most of these are derived from the dates rather than stored, so
     * this is the one place that works them out.
     */
    public function state(): string
    {
        return match (true) {
            $this->status === self::REQUESTED => 'awaiting answer',
            $this->status === self::DECLINED  => 'declined',
            $this->status === self::REVOKED   => 'ended early',
            $this->revoked_at !== null        => 'ended early',
            $this->isScheduled()              => 'agreed, not yet started',
            $this->isActive()                 => 'in force',
            default                           => 'finished',
        };
    }

    /* ==============================================================
       What it grants
       ============================================================== */

    /**
     * Does the office handed over carry this permission?
     *
     * Read off the role as it actually stands in the database, never from
     * a list written here - the same decision restructure_oversight_roles
     * made, and for the same reason: permissions on the live platform have
     * drifted from the seeder, so a list here would hand over yesterday's
     * authority. If the Director of Inspection gains a permission
     * tomorrow, an acting Director has it too, with nothing to update.
     *
     * Asked on the hot path. Gate::after calls this for every can() in a
     * request, which over a list of documents is hundreds of times, so an
     * office's permissions are read once per process and kept.
     */
    public function grants(string $permission): bool
    {
        return in_array($permission, self::permissionsOf($this->office), true);
    }

    /** @var array<string, string[]> office name => permission names */
    private static array $offices = [];

    /** @return string[] */
    public static function permissionsOf(string $office): array
    {
        if (! array_key_exists($office, self::$offices)) {
            $role = Role::where('name', $office)->where('guard_name', 'web')->first();

            self::$offices[$office] = $role
                ? $role->permissions->pluck('name')->all()
                : [];
        }

        return self::$offices[$office];
    }

    /**
     * Drop what permissionsOf() remembered.
     *
     * For tests and seeders, which change what a role may do within a
     * single process and would otherwise go on reading the list as it
     * stood the first time it was asked.
     */
    public static function forgetOffices(): void
    {
        self::$offices = [];
    }

    /**
     * Who is standing in for an office today, if anybody.
     *
     * Not how a stand-in finds their work. Nothing on this platform
     * reads a document's current_holder_id to decide whose queue it is
     * in: Document::scopeAwaitingAction() asks the status and the
     * reader's permissions, and signatureOwedBy() asks the report and
     * the team, so the authority Gate::after lends is already enough to
     * put the work in front of them. Work not yet verified, approved or
     * signed stays recorded against the officer whose office it is -
     * see LetterWorkflowController::holderFor(), which names the
     * substantive holder even while they are away, because a handover
     * that gave the work itself away would still have given it away the
     * morning after the handover lapsed.
     *
     * So this answers the narrow question it is asked: who holds this
     * office today, for the cases with nobody else to name.
     *
     * A city-wide handover (district_id null) answers for any district,
     * which is how the Senior and Chief Inspector's offices reach.
     */
    public static function standInFor(string $office, ?int $districtId = null): ?int
    {
        $query = static::query()->active()->where('office', $office);

        if ($districtId !== null) {
            $query->where(fn ($w) => $w
                ->where('district_id', $districtId)
                ->orWhereNull('district_id'));
        }

        return $query->value('delegate_id');
    }

    /** How this reads on a signature or in the transition log. */
    public function label(): string
    {
        return 'acting for ' . $this->office;
    }
}
