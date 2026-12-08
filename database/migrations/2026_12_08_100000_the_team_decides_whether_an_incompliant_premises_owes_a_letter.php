<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an incompliant premises is answered by a letter is now the
 * inspection team's to say, not a thing read off the decision.
 *
 * It used to follow from the finding alone: anything short of compliant
 * owed a letter, with no way to record that the premises did not need
 * one - the fault was put right while the officers stood there, or it
 * was already covered by a letter served the month before. The team had
 * to draft a letter nobody needed in order to get the report sealed.
 *
 * So the question is asked of them. Null where it was never asked, and
 * Inspection::letterIsRequired() reads null as "required" - so every
 * inspection already on the record, and every one where the question
 * does not arise, behaves exactly as it did before this migration.
 *
 * The question only arises for a plain Incompliant finding on a
 * category a letter can answer. A compliant finding owes nothing; a
 * desk review and a substructure visit are never answered by a letter
 * whatever they decided (Inspection::letterNeverApplies()); and a
 * finding that names a sanction - a fine, a closure, a removal order -
 * is served by the letter and so cannot waive it. See
 * Inspection::letterIsOptional().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            $table->boolean('letter_required')->nullable()->after('decided_by');
        });
    }

    public function down(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            $table->dropColumn('letter_required');
        });
    }
};
