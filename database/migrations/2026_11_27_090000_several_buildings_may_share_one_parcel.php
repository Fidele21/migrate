<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Several buildings may stand on one parcel.
 *
 * A UPI identifies a parcel of land, not a building. One parcel often
 * carries several buildings in separate occupancy - three houses behind
 * one gate, each with its own owner - and each is inspected and served
 * its own letter. Parcel 1/01/09/03/000 carries three such buildings.
 *
 * Until now a premises was identified by its UPI alone, so the second
 * building recorded on a parcel was taken for the first and overwrote
 * its name, owner, telephone and use. This adds the field that tells
 * the buildings apart: whatever the inspector uses on the ground - a
 * house number, a block, a floor, a shop number, a building name.
 *
 * Nothing is removed and nothing is rewritten. The column is nullable,
 * so every premises already recorded stays exactly as it is and reads
 * as the only building on its parcel until someone says otherwise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            if (! Schema::hasColumn('entities', 'unit_label')) {
                $table->string('unit_label', 120)->nullable()->after('name');
            }
        });

        /* Finding the buildings on a parcel is now something both the
           inspection form and the parcel page do on every load. */
        Schema::table('entities', function (Blueprint $table) {
            $table->index(['upi', 'type_code'], 'entities_upi_type_index');
        });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table) {
            $table->dropIndex('entities_upi_type_index');
        });

        Schema::table('entities', function (Blueprint $table) {
            $table->dropColumn('unit_label');
        });
    }
};
