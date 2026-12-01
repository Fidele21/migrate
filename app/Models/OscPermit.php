<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A permit the One Stop Center granted, as the Center loaded it.
 *
 * This is a record of what was given out, not a judgement on it. The
 * judgement is the Inspection Unit's desk review, which reads the file
 * afterwards and says whether what was submitted holds up; the two meet
 * on the parcel, and on the permit number where the reviewer recorded
 * one.
 *
 * Nothing here is derived. A permit stands in the register whether an
 * inspection ever follows or not, which is the whole reason the Center
 * needed a register of its own: the platform could show every review
 * that had been done and could not show the permits nobody had looked at.
 */
class OscPermit extends Model
{
    protected $fillable = [
        'upi', 'entity_id', 'permit_number', 'kind', 'application_number',
        'applicant', 'telephone', 'email', 'project', 'use_type',
        'building_category', 'zoning',
        'district', 'sector', 'cell', 'issued_on', 'expires_on',
        'file_path', 'file_name', 'note', 'loaded_by',
    ];

    protected function casts(): array
    {
        return [
            'issued_on'  => 'date',
            'expires_on' => 'date',
        ];
    }

    /**
     * The kinds of application a permit may answer.
     *
     * Read from config rather than restated, because a desk review is
     * scored under these same seven keys. Two lists would drift, and a
     * permit whose kind no checklist recognises could never be matched
     * to the review of it.
     */
    public static function kinds(): array
    {
        return config('construction.desk_review_kinds', []);
    }

    public function kindLabel(): string
    {
        return self::kinds()[$this->kind] ?? $this->kind;
    }

    /**
     * The Master Plan zonings a permit may be given in, flattened out of
     * the grouped config into one code-to-name list.
     *
     * Grouped where a reader is choosing - the filter keeps the
     * optgroups - and flat where something only needs to put a name to a
     * code it already has.
     */
    public static function zonings(): array
    {
        return collect(config('zoning', []))->flatMap(fn ($codes) => $codes)->all();
    }

    public function zoningLabel(): ?string
    {
        return $this->zoning ? (self::zonings()[$this->zoning] ?? $this->zoning) : null;
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    public function loader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'loaded_by');
    }

    /** Has it run out? A permit with no recorded expiry never has. */
    public function hasExpired(): bool
    {
        return $this->expires_on !== null && $this->expires_on->isPast();
    }

    /** Running out inside the month - worth saying before it has. */
    public function expiresSoon(): bool
    {
        return $this->expires_on !== null
            && ! $this->hasExpired()
            && $this->expires_on->lte(now()->addDays(30));
    }

    /**
     * Where it stands, as one word, for a pill on a list.
     *
     * Three states and no workflow behind them: a permit is not revoked
     * from this portal, and pretending otherwise would be a stage
     * nobody can act on. What this answers is only what the dates say.
     */
    public function standing(): string
    {
        return match (true) {
            $this->hasExpired()  => 'expired',
            $this->expiresSoon() => 'expiring',
            default              => 'valid',
        };
    }

    public function hasFile(): bool
    {
        return filled($this->file_path);
    }

    /**
     * The three standings, in the register's own words.
     *
     * Named here so the filter offering them, the pill on each row and
     * the query behind the filter all read one list.
     */
    public const STANDINGS = [
        'valid'    => 'Valid',
        'expiring' => 'Expiring within 30 days',
        'expired'  => 'Expired',
    ];

    /**
     * Permits at one standing, asked of the database.
     *
     * The same three answers standing() gives for a permit already in
     * hand, and they have to agree exactly: a filter that returns rows
     * whose own pill contradicts it is a filter nobody trusts twice.
     *
     * expires_on is a date, so it reads as midnight. A permit running
     * out today is therefore already past by the time anybody looks at
     * it, which is what standing() answers and what '<= today' asks
     * for here.
     */
    public function scopeAtStanding(Builder $query, string $standing): Builder
    {
        $today = now()->startOfDay();
        $soon  = $today->copy()->addDays(30);

        return match ($standing) {
            'expired'  => $query->whereNotNull('expires_on')
                                ->whereDate('expires_on', '<=', $today),
            'expiring' => $query->whereNotNull('expires_on')
                                ->whereDate('expires_on', '>', $today)
                                ->whereDate('expires_on', '<=', $soon),
            'valid'    => $query->where(fn (Builder $q) => $q
                                ->whereNull('expires_on')
                                ->orWhereDate('expires_on', '>', $soon)),
            /* An unrecognised standing narrows nothing, so a stale
               bookmark shows the register rather than an empty page. */
            default    => $query,
        };
    }

    /** Permits on one parcel. */
    public function scopeOnParcel(Builder $query, string $upi): Builder
    {
        return $query->where('upi', trim($upi));
    }
}
