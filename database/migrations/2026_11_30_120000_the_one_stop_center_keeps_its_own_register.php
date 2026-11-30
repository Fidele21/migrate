<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The One Stop Center's own two records.
 *
 * The One Stop Center grants the permit; the Inspection Unit reads the
 * file afterwards and says whether what was submitted holds up. Both
 * halves of that already existed on this platform and neither could see
 * the other. A desk review records the permit number it examined - see
 * resources/views/partials/desk-review-fields.blade.php - but nothing
 * held the permit itself, so there was no way to ask the only two
 * questions the Center actually asks: which of the permits we gave have
 * been reviewed, and what became of the ones the review refused.
 *
 * Two tables, because they are two different kinds of fact.
 *
 * osc_permits is a permit as it was granted. It is loaded by the Center
 * from its own files, against a UPI, and it is not derived from anything
 * here - an inspection may never follow, and a permit must stand in the
 * register whether one does or not. The parcel is held as typed as well
 * as resolved to a premises where one is known: the Center issues
 * against a plot, and the building on it may not be in this platform's
 * register at all yet. So entity_id is nullable and upi never is.
 *
 * osc_actions is what the Center did about a desk review that came back
 * incompliant. A review is the Inspection Unit's finding and is never
 * written to from here; the answer to it is a separate row with its own
 * author, date and reason, which is why this is a table and not three
 * more columns on inspections. Several rows may hang off one review -
 * the applicant is told, corrections arrive, the permit is withheld -
 * and the last of them says where the matter now stands.
 *
 * Nothing in either table is ever rewritten by the platform, and neither
 * touches a column the Inspection Unit owns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('osc_permits', function (Blueprint $table) {
            $table->id();

            /* The parcel the permit was given for, as the permit itself
               states it. Indexed because this is the one thing every
               screen in the portal is searched by. */
            $table->string('upi', 32)->index();

            /* The premises in this platform's register, where the parcel
               is already known to it. Nullable on purpose: a permit for
               a plot nothing stands on yet is the ordinary case, not an
               exception. nullOnDelete rather than cascade - a premises
               record being removed must not take the permit with it. */
            $table->foreignId('entity_id')->nullable()
                  ->constrained()->nullOnDelete();

            /* The number on the permit. Unique: the same permit loaded
               twice is the one defect this register has to prevent, and
               a duplicate here would double every figure drawn from it. */
            $table->string('permit_number', 60)->unique();

            /* Which of the seven applications it answers. The keys are
               config('construction.desk_review_kinds'), the same ones a
               desk review is scored under, so a permit and the review
               of it speak one vocabulary rather than two. */
            $table->string('kind', 20)->index();

            $table->string('application_number', 60)->nullable()->index();

            $table->string('applicant')->nullable();
            $table->string('telephone', 40)->nullable();
            $table->string('email')->nullable();

            /* What was permitted, in words - "four-storey commercial
               block", "boundary wall". The Center's own file says it in
               a line and the portal shows that line. */
            $table->string('project')->nullable();
            $table->string('use_type', 80)->nullable();

            $table->string('district', 60)->nullable()->index();
            $table->string('sector', 60)->nullable();
            $table->string('cell', 60)->nullable();

            $table->date('issued_on')->index();

            /* A permit runs out. Nullable because not every kind carries
               an expiry, and because the Center's older files do not
               always record one. */
            $table->date('expires_on')->nullable();

            /* The permit as a file, on the local (private) disk and
               served through the application - never off the public
               disk. A permit names an owner and a plot. */
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();

            $table->text('note')->nullable();

            $table->foreignId('loaded_by')->constrained('users');
            $table->timestamps();
        });

        Schema::create('osc_actions', function (Blueprint $table) {
            $table->id();

            /* The desk review being answered. Cascade: an action is only
               ever about one review and means nothing without it. */
            $table->foreignId('inspection_id')->constrained()->cascadeOnDelete();

            /* The permit the review examined, where the register holds
               it. Nullable - the Center may have to answer for a review
               of an application whose permit was never loaded. */
            $table->foreignId('permit_id')->nullable()
                  ->constrained('osc_permits')->nullOnDelete();

            /* Copied from the review's premises when the row is written,
               so the UPI search reaches an action directly instead of
               through two joins. */
            $table->string('upi', 32)->nullable()->index();

            /* What was done - one of OscAction::ACTIONS. */
            $table->string('action', 30);

            /* Not nullable. An action with nothing said about it is a
               tick box, and a tick box is not a report. */
            $table->text('detail');

            $table->date('acted_on');

            /* Whether this closes the matter. The Center's own judgement,
               not a figure read off the review: a review stays
               incompliant for ever, and what changes is whether anything
               is still owed on it. */
            $table->boolean('resolved')->default(false);

            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_role', 60);

            $table->timestamps();

            $table->index(['inspection_id', 'acted_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('osc_actions');
        Schema::dropIfExists('osc_permits');
    }
};
