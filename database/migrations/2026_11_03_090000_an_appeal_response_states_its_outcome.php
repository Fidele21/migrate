<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the Director found, said plainly, and what the sealed report said
 * before them.
 *
 * Two things were being inferred that should never have been inferred.
 *
 * The first is the outcome itself. Until now "was this appeal allowed"
 * was read off FineAppeal::proposesChange() - whether a figure or a
 * decision moved. That misreads the two cases it matters most for: an
 * appeal allowed in principle where the fine was nonetheless correct
 * reads as refused, and an appeal allowed in part reads as allowed
 * outright. The Director now says which it is, and the response letter
 * takes its wording from that rather than from the arithmetic.
 *
 * The second is the inspection's decision. applyAppealDecision()
 * overwrote inspections.decision with no record of what it replaced,
 * while the sealed report - a PDF carrying a certificate signature that
 * anyone can check offline, with this platform switched off - still
 * states the original. Every fresh rendering of that inspection then
 * disagreed with the signed artefact and gave the reader no way to tell
 * why. The seal is not reopened to fix that: a report is a statement of
 * what was found on a date, not a running balance. What the original
 * said is kept alongside instead, with the appeal that amended it, so
 * any later rendering can say so in as many words - the same thing
 * fines.original_amount has always done for the figure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fine_appeals', function (Blueprint $table) {
            // upheld | partly_upheld | rejected. Null until a response is started.
            $table->string('outcome', 16)->nullable()->after('status');
        });

        Schema::table('inspections', function (Blueprint $table) {
            /* The decision as the sealed report states it. Written once,
               the first time an appeal amends it, and never overwritten
               again - a second appeal amends the current decision, but
               what the signed report says is still what it always said. */
            $table->json('original_decision')->nullable()->after('decision');

            $table->foreignId('decision_appeal_id')->nullable()->after('original_decision')
                ->constrained('fine_appeals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decision_appeal_id');
            $table->dropColumn('original_decision');
        });

        Schema::table('fine_appeals', function (Blueprint $table) {
            $table->dropColumn('outcome');
        });
    }
};
