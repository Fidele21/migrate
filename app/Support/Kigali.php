<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The civil date in Kigali.
 *
 * The application runs in UTC - see config/app.php - and Kigali is two
 * hours ahead of it. A timestamp can live in UTC perfectly well and be
 * converted on its way to a screen, which is what TableExport does with
 * its own copy of this zone. A date boundary cannot: between midnight
 * and 02:00 Kigali the server is still on the day before, so a period
 * asked to end "on the 30th" would read as still running for the first
 * two hours of the 1st.
 *
 * Two hours is nothing in a report's date and is not nothing in a
 * handover of authority, where it would leave an acting officer holding
 * a signature into a day they have none - and holding it unnoticed,
 * since nothing visibly changes at the boundary. Anything deciding
 * whether a day falls inside a period asks here.
 */
class Kigali
{
    public const ZONE = 'Africa/Kigali';

    /** Today, in Kigali, with no time of day attached. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONE)->startOfDay();
    }
}
