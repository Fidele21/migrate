<?php

namespace App\Services;

use App\Models\Entity;

/**
 * What is known about a parcel.
 *
 * One place answers the question "what stands on this UPI, and what do
 * we know about it" - for the inspection form, which asks as the
 * officer types the parcel, and for anything else that comes to ask
 * later.
 *
 * It reads this platform's own register today. The shape it answers in
 * is the point: when the unit is given a feed from the land registry or
 * another City system, that source is added here and every caller gets
 * it without changing - the form, the controller and the tests all
 * speak to this, not to Entity. A record's `source` says where it came
 * from, so a screen can show the officer whether they are looking at
 * our own register or somebody else's.
 *
 * Nothing here writes. A lookup that corrected the register as a side
 * effect of being read is how the overwriting defect got in: a second
 * building on a parcel was taken for the first and saved over it. What
 * is found is offered to the officer, who decides.
 */
class PremisesLookup
{
    /** This platform's own register. */
    public const SOURCE_REGISTER = 'register';

    /** A whole Kigali UPI: province / district / sector / cell / parcel. */
    public const UPI_PATTERN = '/^[1-5]\/\d{2}\/\d{2}\/\d{2}\/\d+(-\d+)?$/';

    public static function isWholeUpi(string $upi): bool
    {
        return (bool) preg_match(self::UPI_PATTERN, trim($upi));
    }

    /**
     * Everything standing on one parcel.
     *
     * Ordered for the officer who is recording an inspection of a given
     * kind: the premises already inspected under that kind come first,
     * because that is almost always the one meant. The rest follow
     * rather than being hidden - a hotel inspected for hygiene and for
     * wastewater is one building, and an officer who cannot see the
     * other record will make a second one.
     *
     * A partial UPI returns nothing. Half a parcel number matches a
     * good part of the city, and offering those as candidates would
     * invite the officer to pick a premises on another plot.
     */
    public function onParcel(string $upi, ?string $typeCode = null): array
    {
        $upi = trim($upi);

        if (! self::isWholeUpi($upi)) {
            return [];
        }

        return Entity::onParcel($upi)
            ->sortBy([
                /* The kind being recorded first, then by name so the
                   order is stable from one lookup to the next. */
                fn (Entity $a, Entity $b) => ($b->type_code === $typeCode ? 1 : 0)
                                           <=> ($a->type_code === $typeCode ? 1 : 0),
                fn (Entity $a, Entity $b) => strcasecmp($a->name, $b->name),
            ])
            ->map(fn (Entity $e) => $this->describe($e, $typeCode))
            ->values()
            ->all();
    }

    /**
     * One premises as the form reads it.
     *
     * The particulars the form fills in from a chosen building, and the
     * facts the officer needs in order to choose: who owns it, what it
     * is used for, how often it has been inspected and when it was last
     * seen.
     */
    private function describe(Entity $entity, ?string $typeCode): array
    {
        $last = $entity->inspections()->first();

        return [
            'id'         => $entity->id,
            'source'     => self::SOURCE_REGISTER,

            /* Named with its unit, because the whole reason this lookup
               exists is parcels carrying more than one building. */
            'full_name'  => $entity->fullName(),
            'name'       => $entity->name,
            'unit_label' => $entity->unit_label,

            'owner'      => $entity->owner,
            'telephone'  => $entity->telephone,
            'email'      => $entity->email,
            'use_type'   => $entity->use_type,
            /* The primary code, and the whole set beside it. A premises
               may span more than one zoning, and the form ticks a box
               per code rather than filling a single field. */
            'zoning'     => $entity->zoning,
            'zonings'    => $entity->zoningList(),
            'district'   => $entity->district,
            'sector'     => $entity->sector,
            'cell'       => $entity->cell,
            'village'    => $entity->village,
            'latitude'   => $entity->latitude,
            'longitude'  => $entity->longitude,

            'type_code'  => $entity->type_code,

            /* Whether this record is of the kind being recorded now.
               The form says so on the row, so an officer picking a
               hygiene record while recording a wastewater visit knows
               that is what they are doing. */
            'same_type'  => $typeCode !== null && $entity->type_code === $typeCode,

            'upis'        => $entity->upiList(),
            'inspections' => $entity->inspections()->count(),
            'last_seen'   => $last?->inspection_date?->format('j M Y'),
            'url'         => route('entity.show', $entity),
        ];
    }
}
