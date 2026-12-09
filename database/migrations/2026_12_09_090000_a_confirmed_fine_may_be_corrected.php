<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fine corrected after it was confirmed, and the reason given.
 *
 * Until now a confirmed fine was final in every direction. That is the
 * right instinct for the Secretary who merely checks a figure against a
 * letter, and the wrong rule for the office that answers for the figure
 * itself: seventeen hundred rows were typed off paper books, and a
 * confirmed row with the wrong premises name, the wrong paid figure or
 * the wrong status had no remedy at all - not an adjustment, which may
 * only ever reduce and only before the letter is signed, and not a
 * re-load, which would take the whole register with it.
 *
 * So the Senior Inspector may correct one, and the correction is made
 * expensive rather than impossible: it takes fine.override, which that
 * office alone holds, it takes a written reason, and it writes a row
 * here for every field it touched.
 *
 * The rows are insert-only - no updated_at, no soft delete, deliberately,
 * exactly as letter_amendments and document_transitions - because a
 * record that can itself be edited answers nothing. Each keeps the value
 * that was replaced, so the register can always show what the fine said
 * before, who changed it, from which address, and why. A fine deleted
 * outright writes one too, carrying what it was worth when it went, so
 * the removal is not simply a row that stopped appearing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fine_amendments', function (Blueprint $table) {
            $table->id();

            /* Cascading matters only for a forced delete - a fine the
               Senior Inspector removes is soft-deleted and keeps its
               history. FineImportController::destroy() force-deletes a
               whole register, and the corrections to its rows should go
               with it rather than outlive the fines they describe. */
            $table->foreignId('fine_id')->constrained()->cascadeOnDelete();

            /* Which entry was corrected - 'amount', 'status',
               'premises_name' and so on, or 'deleted' for the fine
               itself. See FineAmendment::label(). */
            $table->string('field', 30);

            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();

            /* Not nullable. A correction with no stated reason is the
               thing this table exists to prevent. */
            $table->text('reason');

            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_role', 60);
            $table->string('ip_address', 45)->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['fine_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fine_amendments');
    }
};
