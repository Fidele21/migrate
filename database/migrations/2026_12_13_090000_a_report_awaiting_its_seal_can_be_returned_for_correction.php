<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A report awaiting its seal can be returned for correction.
 *
 * Opening a report for signature was a one-way door. Editing stopped
 * there - it has to, or a signature would not fix the content - and the
 * only ways out were the seal or deleting the report outright. So an
 * officer who found a wrong UPI, a missing photograph or a figure typed
 * twice had two choices, both bad: seal findings known to be wrong, or
 * destroy the report and draw it up again from nothing, which the
 * platform refuses the moment anybody has signed.
 *
 * There is a third, and every other document on this platform already
 * has it: send it back to be corrected, with a reason. A letter does
 * this at every review stage - see LetterWorkflowController::
 * returnForRevision(). A report could not, because a report is not
 * reviewed in stages; it is signed, and what has to be undone is the
 * signatures.
 *
 * That is what these two sets of columns are.
 *
 * On documents: the fact of the return, who sent it back, and why. The
 * reason is held on the row as well as in the insert-only transition
 * log, because the screen the team comes back to has to say what is
 * wrong with the report without reading a history to find out, and
 * because My Box lists returned work from a column rather than by
 * parsing comments. The log stays the record of every return; this is
 * the current one.
 *
 * On document_signatures: voided_at and voided_by. A signature is a
 * statement about content - content_hash is what it covers - so a
 * signature given before a correction says nothing about the report
 * after it. Deleting the rows would be the easy answer and the wrong
 * one: an officer did sign, and the record should show that they signed
 * and that their signature was set aside when the report went back,
 * rather than quietly showing nothing. So the rows stay and are marked.
 *
 * Document::signatures() reads only the live ones, which is what makes
 * a returned report ask for every signature again - and
 * ::allSignatures() reads them all, which is what keeps a report that
 * has ever been signed out of reach of deletion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            if (! Schema::hasColumn('documents', 'returned_at')) {
                $table->timestamp('returned_at')->nullable()->after('signatures_opened_at');
            }

            if (! Schema::hasColumn('documents', 'returned_by')) {
                $table->foreignId('returned_by')->nullable()->after('returned_at')
                      ->constrained('users')->nullOnDelete();
            }

            /* Long enough for an officer to say what is actually wrong
               and where. The same ceiling the signing remark takes. */
            if (! Schema::hasColumn('documents', 'returned_reason')) {
                $table->string('returned_reason', 500)->nullable()->after('returned_by');
            }
        });

        Schema::table('document_signatures', function (Blueprint $table) {
            if (! Schema::hasColumn('document_signatures', 'voided_at')) {
                $table->timestamp('voided_at')->nullable()->after('signed_at');
            }

            if (! Schema::hasColumn('document_signatures', 'voided_by')) {
                $table->foreignId('voided_by')->nullable()->after('voided_at')
                      ->constrained('users')->nullOnDelete();
            }
        });

        echo "  Reports awaiting a seal can now be sent back for correction.\n";
    }

    public function down(): void
    {
        Schema::table('document_signatures', function (Blueprint $table) {
            if (Schema::hasColumn('document_signatures', 'voided_by')) {
                $table->dropConstrainedForeignId('voided_by');
            }

            if (Schema::hasColumn('document_signatures', 'voided_at')) {
                $table->dropColumn('voided_at');
            }
        });

        Schema::table('documents', function (Blueprint $table) {
            if (Schema::hasColumn('documents', 'returned_by')) {
                $table->dropConstrainedForeignId('returned_by');
            }

            foreach (['returned_at', 'returned_reason'] as $column) {
                if (Schema::hasColumn('documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
