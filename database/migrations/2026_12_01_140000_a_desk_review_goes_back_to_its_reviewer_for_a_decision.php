<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A desk review goes back to its reviewer for a decision.
 *
 * Two things the One Stop Center's portal made visible and could not
 * answer.
 *
 * A desk review that decided nothing. 180 of the production register's
 * 644 are sealed, completed and record no finding either way, so the
 * Center cannot act and the owner cannot be told anything. Somebody has
 * to decide, and the only office that may is the one that read the file.
 *
 * And a desk review the Center has answered. The Unit refused a file,
 * the Center withheld the permit or sent it back and recorded what it
 * did, and there the matter stopped: nothing asked the reviewer to look
 * again and say whether the submission now complies. The loop had no
 * closing side.
 *
 * Both are the same state - this review is waiting on a decision from
 * its reviewer - and both are derivable from what is already stored,
 * except for one missing fact: WHEN the current decision was recorded.
 * Without it there is no way to tell an OSC report that answers the
 * finding in front of it from one recorded against a finding since
 * revised, so a review once answered would read as answered for ever
 * however many times the reviewer changed their mind.
 *
 * decided_at is that fact. The Center's report counts as answering the
 * review only where it was acted on after the decision it answers; a
 * reviewer recording a fresh decision moves this forward, which puts
 * the file back on the Center's worklist if the finding is still
 * incompliant and closes it out if it is not.
 *
 * Backfilled rather than left null, and from the review's own dates
 * rather than from created_at where better is available: a desk review
 * records reviewed_on, and that is the day the decision on it was made.
 * Left null, every existing resolved OSC action would read as predating
 * its decision and 152 answered files would reappear as unanswered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            if (! Schema::hasColumn('inspections', 'decided_at')) {
                $table->timestamp('decided_at')->nullable()->after('decision');
            }

            /* Who recorded the decision standing on the row now, which
               is not always the officer named on the inspection: a
               review sent back is decided by whoever answers it, and
               the Unit's own record of that is this column and the
               audit trail, not the inspector_id the visit was created
               with. */
            if (! Schema::hasColumn('inspections', 'decided_by')) {
                $table->foreignId('decided_by')->nullable()->after('decided_at')
                      ->constrained('users')->nullOnDelete();
            }
        });

        /* Every desk review that has decided something is treated as
           having decided it on the day it was reviewed. Reviews with no
           decision are left null, which is correct: nothing has been
           decided on them, and that is the whole reason they are going
           back. */
        $filled = DB::table('inspections')
            ->where('type_code', 'desk_review')
            ->whereNull('decided_at')
            ->whereNotNull('decision')
            ->where('decision', 'like', '%compliant%')
            ->update([
                'decided_at' => DB::raw('COALESCE(reviewed_on, inspection_date, created_at)'),
            ]);

        echo "  Dated the decision on {$filled} desk reviews from the day they were reviewed.\n";
    }

    public function down(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            if (Schema::hasColumn('inspections', 'decided_by')) {
                $table->dropConstrainedForeignId('decided_by');
            }

            if (Schema::hasColumn('inspections', 'decided_at')) {
                $table->dropColumn('decided_at');
            }
        });
    }
};
