<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every premises records its parcel in entity_upis.
 *
 * Parcels live in entity_upis, because a premises may span more than
 * one. But only the inspection form ever wrote there: the legacy import
 * and the fine import both set entities.upi alone, so 1,598 of the
 * 1,930 premises carrying a UPI had no row in that table.
 *
 * That mattered the moment anything read parcels from it - the parcel
 * page, the neighbours named on a premises record, the warning the
 * inspection form shows when a parcel already carries buildings. Those
 * premises were invisible to all three, which is the opposite of what
 * is wanted: a parcel carrying several buildings is exactly the case
 * they exist to show.
 *
 * Purely additive. It inserts the rows that are missing and changes
 * nothing that is already there - no column is rewritten and nothing is
 * removed, so a premises already carrying its parcels keeps them
 * exactly as the officer listed them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $inserted = 0;

        DB::table('entities')
            ->whereNotNull('upi')
            ->where('upi', '<>', '')
            ->orderBy('id')
            ->select(['id', 'upi'])
            ->chunk(500, function ($rows) use (&$inserted) {
                foreach ($rows as $row) {
                    $upi = trim((string) $row->upi);

                    if ($upi === '') {
                        continue;
                    }

                    /* Already recorded, by the inspection form or by an
                       earlier run of this migration. Left as it is. */
                    $exists = DB::table('entity_upis')
                        ->where('entity_id', $row->id)
                        ->where('upi', $upi)
                        ->exists();

                    if ($exists) {
                        continue;
                    }

                    /* Primary only where the premises has no primary
                       parcel yet. A premises the form has already dealt
                       with keeps whichever parcel the officer listed
                       first. */
                    $hasPrimary = DB::table('entity_upis')
                        ->where('entity_id', $row->id)
                        ->where('is_primary', true)
                        ->exists();

                    DB::table('entity_upis')->insert([
                        'entity_id'  => $row->id,
                        'upi'        => $upi,
                        'is_primary' => ! $hasPrimary,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $inserted++;
                }
            });

        if ($inserted) {
            echo "  Recorded the parcel of {$inserted} premises in entity_upis.\n";
        }
    }

    /**
     * Nothing to undo.
     *
     * The rows this added are the parcels those premises stand on, read
     * from their own entities.upi. Removing them would take the parcel
     * off a premises that has one, and there is no record of which rows
     * this migration put there as against which the form did. Leaving
     * them costs nothing: a premises recording the parcel it stands on
     * is correct whether this migration ran or not.
     */
    public function down(): void
    {
        //
    }
};
