<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One zoning code belonging to a premises.
 *
 * A plot is zoned by the Master Plan, and a premises can sit across a
 * boundary - a commercial frontage on a residential street, a yard
 * reaching into a wetland buffer - so a premises carries as many codes
 * as it actually spans. The codes themselves are declared in
 * config/zoning.php and chosen rather than typed.
 */
class EntityZoning extends Model
{
    protected $fillable = ['entity_id', 'code', 'is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** Every code the Master Plan defines, flattened out of its groups. */
    public static function codes(): array
    {
        return collect(config('zoning', []))
            ->flatMap(fn ($codes) => array_keys($codes))
            ->all();
    }

    public static function isValid(string $code): bool
    {
        return in_array(trim($code), self::codes(), true);
    }

    /** "R1 — Low Density Residential", for a screen or a report. */
    public function label(): string
    {
        $name = collect(config('zoning', []))
            ->flatMap(fn ($codes) => $codes)
            ->get($this->code);

        return $name ? $this->code . ' — ' . $name : $this->code;
    }

    /**
     * Is this a wetland or water-body zoning?
     *
     * The question that makes zoning more than a label: a petrol
     * station sited in one of these is a siting violation, and a siting
     * violation means permanent closure whatever the station scores
     * elsewhere. See Inspection::PETROL_WETLAND_ZONING_CODES.
     */
    public function isWetland(): bool
    {
        return in_array($this->code, Inspection::PETROL_WETLAND_ZONING_CODES, true);
    }
}
