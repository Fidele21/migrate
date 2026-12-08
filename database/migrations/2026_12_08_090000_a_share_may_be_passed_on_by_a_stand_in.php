<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who placed a share, where that was not the officer whose share it was.
 *
 * A Director holds ten petrol stations for their district and is away
 * for a fortnight. The work is the district's, not the person's, so the
 * officer standing in for them has to be able to put those ten with the
 * district's inspectors - otherwise handing over the office hands over
 * everything except the one thing a Director's desk actually holds.
 *
 * That raises a question assignments have not had to answer before:
 * assigned_by has carried two meanings at once, and they come apart
 * here. Every figure on the assignment page reads it as "out of whose
 * share did this come" - Assignment::delegatedBy(), doneFor() and
 * sealedFor() all find a holder's delegated work by it, and passableBy()
 * is built on sealedFor(). The page's own buttons read it as "who gave
 * this out", which is who may edit or cancel it.
 *
 * So assigned_by keeps the first meaning and stays pointed at the holder
 * - the absent Director - and the share goes on being counted against
 * them, because it is still their ten that is being worked. acted_by
 * carries the second: the officer who actually placed it, recorded only
 * where the two differ, which is what lets the stand-in manage what they
 * gave and what keeps the record able to say who did it.
 *
 * Null for every assignment placed by the officer whose own share it
 * was, which is all of them up to now and most of them after.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            /* nullOnDelete rather than cascade: an account removed years
               later must not take the assignment with it. The share was
               still placed, the work was still done, and assigned_by -
               the holder it counted against - is the column the figures
               actually need. */
            $table->foreignId('acted_by')->nullable()->after('assigned_by')
                  ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->dropForeign(['acted_by']);
            $table->dropColumn('acted_by');
        });
    }
};
