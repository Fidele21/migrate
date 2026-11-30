<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Entity extends Model
{
    use SoftDeletes;

    /**
     * Hung on the row by App\Services\OscRegister::issues() - how many
     * faults stand against this premises, and what is still owed on its
     * confirmed fines.
     *
     * Declared rather than simply assigned, the same reason
     * Inspection::$sitingVerdict is: an undeclared property set on an
     * Eloquent model becomes an attribute, and an attribute is a column
     * the model will try to write. Neither of these is stored.
     */
    public ?int $faultCount = null;
    public ?float $owedBalance = null;

    protected $fillable = [
        'type_code', 'name', 'unit_label', 'upi', 'owner', 'telephone', 'email',
        'use_type', 'zoning', 'district_id', 'district', 'sector', 'cell',
        'village', 'latitude', 'longitude', 'legacy_id',
    ];

    public function inspections(): HasMany
    {
        return $this->hasMany(Inspection::class)->orderByDesc('inspection_date')->orderByDesc('id');
    }

    public function fines(): HasMany
    {
        return $this->hasMany(Fine::class)->orderByDesc('created_at');
    }

    public function districtRecord(): BelongsTo
    {
        return $this->belongsTo(District::class, 'district_id');
    }

    public function latestInspection(): ?Inspection
    {
        return $this->inspections()->first();
    }
    public function upis(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(EntityUpi::class)->orderByDesc('is_primary');
    }

    /**
     * How this building is known, parcel and all.
     *
     * "BH Blessed House - Block C" where a unit is named, and the
     * premises name alone where it is not.
     */
    public function fullName(): string
    {
        return trim($this->name . ($this->unit_label ? ' — ' . $this->unit_label : ''));
    }

    /**
     * Every zoning this premises spans, primary first.
     *
     * A plot is zoned by the Master Plan and a premises can sit across
     * a boundary, so this is a set rather than a single code.
     */
    public function zonings(): HasMany
    {
        return $this->hasMany(EntityZoning::class)->orderByDesc('is_primary')->orderBy('code');
    }

    /** The zoning codes this premises spans, primary first. */
    public function zoningList(): array
    {
        $listed = $this->relationLoaded('zonings')
            ? $this->zonings->pluck('code')->all()
            : $this->zonings()->pluck('code')->all();

        /* Falls back to the primary column, so a premises recorded
           before entity_zonings existed still answers. */
        return $listed ?: array_filter([$this->zoning]);
    }

    /** "R1, C1" - the codes as a reader sees them. */
    public function zoningLabel(): string
    {
        return implode(', ', $this->zoningList()) ?: '—';
    }

    /**
     * Does any of this premises' zonings sit in a wetland?
     *
     * Asked of every code, not just the primary. A petrol station in a
     * wetland zoning is a siting violation and a siting violation means
     * permanent closure whatever the station scores elsewhere - so a
     * wetland code recorded second must weigh exactly as much as one
     * recorded first. See Inspection::hasSitingViolation().
     */
    public function hasWetlandZoning(): bool
    {
        return (bool) array_intersect(
            $this->zoningList(),
            Inspection::PETROL_WETLAND_ZONING_CODES
        );
    }

    /**
     * Keep entity_zonings in step with the primary zoning.
     *
     * Three paths create a premises - the inspection form, the legacy
     * import and the fine import - and only the form writes the full
     * set. Done here, every path records at least the primary, so
     * nothing that reads zoning from the table can miss a premises.
     *
     * Additive and idempotent, the same as recordPrimaryParcel().
     */
    public function recordPrimaryZoning(): self
    {
        $code = trim((string) $this->zoning);

        if ($code === '') {
            return $this;
        }

        EntityZoning::firstOrCreate(
            ['entity_id' => $this->getKey(), 'code' => $code],
            ['is_primary' => ! $this->zonings()->where('is_primary', true)->exists()],
        );

        return $this;
    }

    /** Every parcel this premises stands on, primary first. */
    public function upiList(): array
    {
        $listed = $this->relationLoaded('upis')
            ? $this->upis->pluck('upi')->all()
            : $this->upis()->pluck('upi')->all();

        return $listed ?: array_filter([$this->upi]);
    }

    /**
     * The other buildings standing on the same parcels as this one.
     *
     * Read from entity_upis, so a premises spanning two parcels finds
     * the neighbours on both. Every category is included: a building
     * inspected for hygiene and for wastewater is one building, and an
     * officer looking at a parcel wants to see all of it.
     */
    public function neighboursOnParcel()
    {
        $upis = $this->upiList();

        if (! $upis) {
            return static::whereRaw('1 = 0')->get();
        }

        return static::whereKeyNot($this->getKey())
            ->whereHas('upis', fn ($q) => $q->whereIn('upi', $upis))
            ->with('upis')
            ->orderBy('name')
            ->get();
    }

    /** Every premises standing on one parcel, whatever its category. */
    public static function onParcel(string $upi)
    {
        return static::whereHas('upis', fn ($q) => $q->where('upi', trim($upi)))
            ->with('upis')
            ->orderBy('name')
            ->orderBy('unit_label')
            ->get();
    }

    /**
     * What makes two records the same building, reduced to a comparable
     * string: case, spacing and punctuation carry no meaning here.
     */
    private static function identityKey(?string $name, ?string $unitLabel): string
    {
        /* Trimmed after flattening, not before: "CHIC Ltd." reduces to
           "chic ltd " and has to meet "CHIC Ltd" as "chic ltd", or a
           full stop at the end of a name would make a second record of
           a building that already exists. */
        $flatten = fn (?string $v) => trim(preg_replace(
            '/[^a-z0-9]+/', ' ', mb_strtolower((string) $v)
        ));

        return $flatten($name) . '|' . $flatten($unitLabel);
    }

    /**
     * Find an existing premises or create one.
     *
     * A UPI is a parcel, not a building, and one parcel may carry
     * several buildings in separate occupancy. So a parcel match alone
     * never settles it: the name and the unit label have to agree too,
     * and where they do not this is a different building on the same
     * parcel and gets its own record.
     *
     * This is the defect it replaces. Matching on UPI alone meant the
     * second building recorded on a parcel was taken for the first, and
     * `fill()` then wrote the second building's name, owner, telephone
     * and use over the first's - silently, with no second row to
     * recover it from, and retroactively changing what the first
     * building's already-issued report and letter displayed.
     *
     * An officer who has picked a building on the form sends its id in
     * `entity_id`, and that choice is honoured over any matching: it is
     * the one case where we know for certain which building is meant.
     */
    public static function findOrCreateFrom(array $data): self
    {
        $chosenId = $data['entity_id'] ?? null;
        unset($data['entity_id']);

        /* A blank unit label never erases one already recorded. The
           label is how two buildings on a parcel are told apart, so
           losing it silently would put them back to being one record -
           and a form submitted without it is far more likely to have
           left the field alone than to be asking for it cleared. A
           label is corrected by typing the new one. */
        if (trim((string) ($data['unit_label'] ?? '')) === '') {
            unset($data['unit_label']);
        }

        /* The officer named the building on the form. */
        if ($chosenId && $chosen = static::find($chosenId)) {
            $chosen->fill($data)->save();

            return $chosen->recordPrimaryParcel()->recordPrimaryZoning();
        }

        $placeholderName = (bool) ($data['name_is_placeholder'] ?? false);
        unset($data['name_is_placeholder']);

        $query = static::where('type_code', $data['type_code']);
        $upi   = trim((string) ($data['upi'] ?? ''));
        $wanted = self::identityKey($data['name'] ?? null, $data['unit_label'] ?? null);

        /* The caller has no premises name to match on - the fine
           register's sheet names the owner and the parcel and nothing
           else, so the importer invents a name from the owner. Matching
           that invention against a real premises name would never hit,
           so the parcel decides, and the invented name is never written
           over the real one. */
        if ($placeholderName && $upi !== '') {
            return self::matchOnParcelAlone($query, $data, $upi);
        }

        if ($upi !== '') {
            /* Every building already standing on this parcel, and the one
               among them this record is. Where none is, a new building has
               been found on a parcel already known - which is ordinary,
               and gets a record of its own rather than overwriting a
               neighbour. */
            $found = (clone $query)->where('upi', $upi)->get()
                ->first(fn ($e) => self::identityKey($e->name, $e->unit_label) === $wanted);
        } else {
            $found = (clone $query)
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($data['name']))])
                ->where('district', $data['district'] ?? null)
                ->get()
                ->first(fn ($e) => self::identityKey($e->name, $e->unit_label) === $wanted);
        }

        if ($found) {
            $found->fill($data)->save();

            return $found->recordPrimaryParcel()->recordPrimaryZoning();
        }

        return static::create($data)->recordPrimaryParcel()->recordPrimaryZoning();
    }

    /**
     * Match on the parcel where there is no premises name to match on.
     *
     * For the fine register, whose sheet carries a parcel and an owner
     * and no premises name at all. One building on the parcel is the
     * ordinary case and settles it. Several is the case this whole
     * change exists for, and the owner is then the only thing that can
     * tell them apart - the sheet does name the owner. Where even that
     * does not settle it, a record of its own is the safe answer: a
     * fine landing on the wrong building of three is worse than a
     * premises the unit has to reconcile, and the import report names
     * every premises it created.
     *
     * The invented name is never written over a real one, and neither
     * is a use, a zoning or a telephone the register already holds.
     * Only what the sheet actually knows is filled in, and only where
     * the record has nothing.
     */
    private static function matchOnParcelAlone($query, array $data, string $upi): self
    {
        $candidates = (clone $query)->where('upi', $upi)->get();

        $found = $candidates->count() === 1
            ? $candidates->first()
            : $candidates->first(fn ($e) => self::identityKey($e->owner, null)
                === self::identityKey($data['owner'] ?? null, null));

        if (! $found) {
            return static::create($data)->recordPrimaryParcel()->recordPrimaryZoning();
        }

        /* Only the gaps. The sheet is a payment record, not a survey:
           where it disagrees with what an inspector recorded on the
           premises, the inspector is the one who stood in front of it. */
        foreach ($data as $column => $value) {
            if ($column === 'name' || $column === 'type_code') {
                continue;
            }
            if (trim((string) $value) !== '' && trim((string) $found->{$column}) === '') {
                $found->{$column} = $value;
            }
        }

        $found->save();

        return $found->recordPrimaryParcel()->recordPrimaryZoning();
    }

    /**
     * Keep entity_upis in step with the primary UPI.
     *
     * Three paths create a premises - the inspection form, the legacy
     * import and the fine import - and only the form wrote the parcel
     * into entity_upis. So 1,598 of the 1,930 premises carrying a UPI
     * had no row there, and anything reading parcels from that table -
     * the parcel page, the neighbour lookup on this record, the form's
     * warning that a parcel already carries buildings - could not see
     * them. Done here, every path records it.
     *
     * Additive and idempotent: it inserts the row where it is missing
     * and touches nothing else. The primary flag is left alone where a
     * row already exists, because the inspection form sets it from the
     * order the officer listed the parcels in and knows better than
     * this does.
     */
    public function recordPrimaryParcel(): self
    {
        $upi = trim((string) $this->upi);

        if ($upi === '') {
            return $this;
        }

        EntityUpi::firstOrCreate(
            ['entity_id' => $this->getKey(), 'upi' => $upi],
            ['is_primary' => ! $this->upis()->where('is_primary', true)->exists()],
        );

        return $this;
    }
}
