<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an assignment's work is actually meant to happen.
 *
 * An assignment carried one district already, but only as a label
 * worked out from whoever gave it or held it - never a place the person
 * giving it out actually chose, and never a sector at all. "Ten petrol
 * stations" said nothing about where, so a Director could not point an
 * assignment at a sector that needed attention, and progress counted
 * every matching inspection regardless of where it fell.
 *
 * district_id - the single column already there - is kept exactly as
 * it was: the primary district, read by the district-scoped checks
 * that already ask it. assignment_districts adds the rest where more
 * than one is chosen; sectors holds the sector names chosen alongside
 * them, as a plain list - a sector is not a table of its own anywhere
 * in this platform, only a name under a district in config('kigali').
 *
 * Both are optional. An assignment naming neither is scoped exactly as
 * before - by type, officer and date alone - so nothing already given
 * out needs to change to keep meaning what it meant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->json('sectors')->nullable()->after('district_id');
        });

        Schema::create('assignment_districts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('district_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['assignment_id', 'district_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assignment_districts');

        Schema::table('assignments', function (Blueprint $table) {
            $table->dropColumn('sectors');
        });
    }
};
