<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The decision the inspection team actually made, as its own fact.
 *
 * Compliance was judged by score alone until now - a percentage banded
 * into compliant, improvement, temporary or permanent closure. A score
 * is still recorded, but the team may now say directly what they
 * decided, after their own recommendations, rather than have it
 * inferred from the mark. Where they have, Inspection::band() reads
 * this instead of the score; where they have not - every inspection
 * recorded before this migration, and any since where the team left
 * it unset - the score still decides, exactly as it always has.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            if (! Schema::hasColumn('inspections', 'decision')) {
                $table->string('decision', 30)->nullable()->after('recommendations');
            }
        });
    }

    public function down(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            $table->dropColumn('decision');
        });
    }
};
