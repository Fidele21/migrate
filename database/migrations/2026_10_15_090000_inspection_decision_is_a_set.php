<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * More than one decision may apply to the same inspection - a fine
 * alongside a removal order, say - where before the team could record
 * only one. The column held a single code in 30 characters; it now
 * holds a JSON array of them, read and written through Inspection's
 * 'decision' => 'array' cast.
 *
 * What was already recorded is not lost: each existing single code is
 * wrapped into a one-element array, so every inspection reads exactly
 * as it did before this migration, through the same cast.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            $table->string('decision', 255)->nullable()->change();
        });

        DB::table('inspections')
            ->whereNotNull('decision')
            ->where('decision', '!=', '')
            ->orderBy('id')
            ->each(function ($row) {
                DB::table('inspections')
                    ->where('id', $row->id)
                    ->update(['decision' => json_encode([$row->decision])]);
            });
    }

    public function down(): void
    {
        DB::table('inspections')
            ->whereNotNull('decision')
            ->where('decision', '!=', '')
            ->orderBy('id')
            ->each(function ($row) {
                $codes = json_decode($row->decision, true);

                DB::table('inspections')
                    ->where('id', $row->id)
                    ->update(['decision' => is_array($codes) ? ($codes[0] ?? null) : $row->decision]);
            });

        Schema::table('inspections', function (Blueprint $table) {
            $table->string('decision', 30)->nullable()->change();
        });
    }
};
