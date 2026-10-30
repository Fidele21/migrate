<?php

namespace App\Services;

/**
 * Grouped entries on the Activity filter.
 *
 * A dashboard filter normally offers one entry per inspection type. That
 * stops working once a group holds a lot of them: Hygiene Inspection
 * carries the six chapters of the City of Kigali hygiene instructions
 * and wastewater management beside them, and seven more buttons on the
 * Activity row crowd out the four choices that were already there.
 *
 * So the group gets one entry standing for all of its types at once.
 * Choosing it narrows the page to every hygiene activity together, and
 * the members are then offered underneath it for anyone who wants just
 * one of them.
 *
 * A group token is not a type_code and is never stored on an inspection.
 * It travels in the URL and decides which button is lit; the query sees
 * the list of real codes it expands to. The same arrangement the
 * dashboard already uses for Main Corridor, which is a flag on
 * construction rather than a type of its own — see InspectionStats::base().
 *
 * Only hygiene is grouped. Every other activity stays a plain entry,
 * because none of the other groups holds enough types to need it.
 */
class ActivityFilter
{
    /** The token the URL carries for the whole hygiene group at once. */
    public const HYGIENE = 'hygiene';

    /**
     * Hygiene activities that are not chapters of the instructions.
     *
     * A wastewater inspection belongs to the hygiene group — it is in
     * that group in the sidebar, and an officer asking "how does hygiene
     * stand" means it too — but it is not a chapter: it predates the
     * chapters, carries its own engineering checklist, and is inspected
     * by the type of system found on site rather than by the kind of
     * premises. So it joins the group here rather than in
     * config/hygiene.php, which holds chapters and nothing else.
     */
    private const EXTRA = ['waste_water'];

    /**
     * The grouped entries, each naming the types it stands for.
     *
     * The chapters are read from config/hygiene.php rather than listed
     * again here, so adding a chapter is one entry in that file and
     * shows up on the filter with no further change.
     */
    public static function all(): array
    {
        return [
            self::HYGIENE => [
                'label' => 'Hygiene Inspection',
                'short' => 'Hygiene',
                'blurb' => 'Every hygiene activity — the chapters of the City of '
                         . 'Kigali hygiene instructions and wastewater management',
                'types' => array_merge(
                    array_keys(config('hygiene.chapters', [])),
                    self::EXTRA,
                ),
            ],
        ];
    }

    /** Is this token a grouped entry rather than a type code? */
    public static function isGroup(?string $token): bool
    {
        return $token !== null && array_key_exists($token, static::all());
    }

    /**
     * The type codes a grouped token stands for.
     *
     * An unknown token expands to nothing, and a filter of nothing is
     * no filter — the caller is expected to have checked isGroup()
     * first, and a stale link naming a retired group then widens the
     * page rather than emptying it.
     */
    public static function expand(string $token): array
    {
        return static::all()[$token]['types'] ?? [];
    }

    /** What to call a grouped token on the page. */
    public static function label(string $token): ?string
    {
        return static::all()[$token]['label'] ?? null;
    }

    /** The members of a group, as code => name, for a second-level filter. */
    public static function members(string $token): array
    {
        $names = [];

        foreach (config('inspection_types.groups') as $group) {
            foreach ($group['types'] as $code => $type) {
                $names[$code] = $type['short'] ?? $type['name'];
            }
        }

        return collect(static::expand($token))
            ->mapWithKeys(fn ($code) => [$code => $names[$code] ?? $code])
            ->all();
    }

    /**
     * Which group a type code belongs to, if any.
     *
     * So that a page opened on one member still lights its group's
     * button, and can offer the rest of the group beside it.
     */
    public static function groupOf(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        foreach (static::all() as $token => $group) {
            if (in_array($code, $group['types'], true)) {
                return $token;
            }
        }

        return null;
    }

    /**
     * The types a plain Activity filter should offer: every live type,
     * less the ones a grouped entry already covers.
     */
    public static function ungrouped(array $liveTypes): array
    {
        $covered = collect(static::all())->flatMap(fn ($g) => $g['types'])->all();

        return collect($liveTypes)
            ->reject(fn ($name, $code) => in_array($code, $covered, true))
            ->all();
    }
}
