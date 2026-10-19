<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The one sector a sector-bound role is confined to, within their own
 * district - a Sector Revenue Officer or a Hygiene and Sanitation
 * Officer, as opposed to a city-wide or district-wide account.
 *
 * Free text against config('kigali'), the same way entities.sector
 * already is - there is no sectors table, only the nested
 * district => sector => [cells] list every other screen reads from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'sector')) {
                $table->string('sector', 100)->nullable()->after('district_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('sector');
        });
    }
};
