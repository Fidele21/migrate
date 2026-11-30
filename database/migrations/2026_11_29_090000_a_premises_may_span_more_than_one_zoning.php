<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A premises may span more than one zoning.
 *
 * A plot is zoned by the Master Plan, and a single premises can sit
 * across a boundary: a commercial frontage on a residential street, a
 * yard that reaches into a wetland buffer. One code could not say so,
 * and the officer had to pick whichever seemed to matter most.
 *
 * Which mattered because zoning is not only displayed. A petrol station
 * in a wetland zoning is a siting violation, and a siting violation
 * means permanent closure whatever the station scores elsewhere - see
 * Inspection::PETROL_WETLAND_ZONING_CODES. Three places tested the one
 * recorded code against that list, so a station whose wetland zoning
 * was the officer's second choice read as correctly sited. That is an
 * enforcement finding being missed, not a display nicety.
 *
 * Held in their own table for the same reason parcels are: each code
 * stays whole and searchable rather than concatenated into a field that
 * then has to be matched with LIKE. entities.zoning stays as the
 * primary code, exactly as entities.upi stays beside entity_upis, so
 * every existing reader - the reports, the letters, the registers, the
 * exports, the legacy import - keeps working untouched.
 *
 * Nothing is removed and nothing is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entity_zonings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['entity_id', 'code']);
            $table->index('code');
        });

        /* Every zoning already recorded becomes that premises' primary,
           so a premises reads exactly as it did before until someone
           adds a second code to it. */
        $inserted = 0;

        DB::table('entities')
            ->whereNotNull('zoning')
            ->where('zoning', '<>', '')
            ->orderBy('id')
            ->select(['id', 'zoning'])
            ->chunk(500, function ($rows) use (&$inserted) {
                $now  = now();
                $rows = $rows->map(fn ($r) => [
                    'entity_id'  => $r->id,
                    'code'       => trim((string) $r->zoning),
                    'is_primary' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->filter(fn ($r) => $r['code'] !== '')->values()->all();

                if ($rows) {
                    DB::table('entity_zonings')->insert($rows);
                    $inserted += count($rows);
                }
            });

        if ($inserted) {
            echo "  Recorded the zoning of {$inserted} premises in entity_zonings.\n";
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('entity_zonings');
    }
};
