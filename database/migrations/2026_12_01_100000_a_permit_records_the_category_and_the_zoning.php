<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A permit records the building category and the zoning it was given in.
 *
 * Both are facts about the permitted plot that the Center's own file
 * already carries, and both are things the office is asked to report
 * by: how many Category 1 permits went out this quarter, how much of
 * what we permitted sits in a commercial zoning.
 *
 * The portal could not answer either. The desk review has carried a
 * building category since the beginning - thirty-nine of the fifty-two
 * sanctions in the fault schedule are priced by it - and the premises
 * register has carried zoning codes since entity_zonings. The permit
 * register had neither, so a filter on either would have narrowed the
 * reviews and left the permits untouched beside them, which is a
 * dashboard whose two halves answer different questions under one
 * heading.
 *
 * Both nullable. The Center's older files do not always state them, and
 * a register that refused a permit for want of a zoning code is a
 * register that would be kept somewhere else instead.
 *
 * The vocabularies are the platform's own and are not repeated here:
 * App\Support\BuildingCategory::all() for the five categories, and
 * config('zoning') for the Master Plan codes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('osc_permits', function (Blueprint $table) {
            $table->string('building_category', 40)->nullable()->after('use_type');
            $table->string('zoning', 20)->nullable()->after('building_category');

            /* Both are filtered on and grouped by, never searched for
               as text. */
            $table->index('building_category');
            $table->index('zoning');
        });
    }

    public function down(): void
    {
        Schema::table('osc_permits', function (Blueprint $table) {
            $table->dropIndex(['building_category']);
            $table->dropIndex(['zoning']);
            $table->dropColumn(['building_category', 'zoning']);
        });
    }
};
