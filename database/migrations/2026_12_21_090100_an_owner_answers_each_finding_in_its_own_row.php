<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the premises owner says about one finding.
 *
 * A table of its own, beside inspection_answers and inspection_faults and
 * never inside them. That separation is the whole security model of this
 * module expressed as a schema: the official record of what an inspector
 * found is written by inspectors, and there is no column on it that an
 * owner's request can reach. An owner who disputes a finding does not
 * edit the finding - they write a row here saying they dispute it, and an
 * officer decides what that is worth.
 *
 * The subject is a polymorphic pair rather than two nullable foreign keys
 * because the three kinds of thing an owner answers are not alike:
 *
 *   answer   a checklist item that did not comply, by inspection_answers
 *            id. The self-inspection checklist: the owner says, item by
 *            item, what is now in place.
 *   fault    a fault recorded against the premises, by inspection_faults
 *            id. Heavier than a checklist item - a fault carries a figure.
 *   overall  the response as a whole. One per invitation, no subject id:
 *            the covering statement, which is what a business actually
 *            wants to write and what the itemised rows are read against.
 *
 * Deliberately not constrained to those tables by foreign key. An
 * inspection_answer can be rewritten when an inspector corrects a visit,
 * and a cascade from that would silently delete the owner's reply to it.
 * The reply must outlive the correction: an officer reading the review
 * screen needs to see that an owner answered something that has since
 * changed. The subject is resolved when it is displayed, and a subject
 * that no longer resolves is shown as such rather than hidden.
 *
 * The inspector's half of each row - accepted, rejected, or sent back for
 * clarification - sits beside the owner's. One row, both voices, so the
 * review screen is a read of this table and not a join of two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_responses', function (Blueprint $table) {
            $table->id();

            $table->foreignId('owner_invitation_id')->constrained()->cascadeOnDelete();
            /* Carried as well as reachable through the invitation: the
               review screens read responses for an inspection, and this
               keeps that a query rather than a join. */
            $table->foreignId('inspection_id')->constrained()->cascadeOnDelete();

            $table->string('subject_type', 20);              // answer | fault | overall
            $table->unsignedBigInteger('subject_id')->nullable();

            /*
             | What the owner says of this finding:
             |
             |   complied      put right, and here is what shows it
             |   in_progress   being put right, with a date
             |   not_complied  accepted and not yet done
             |   disputed      the finding itself is contested
             |   na            does not apply to this premises
             |
             | Never written by the City and never read as a compliance
             | status: it is the owner's claim. The official status stays
             | where it was, on the inspection, and only changes when an
             | inspector changes it through the inspection workflow.
             */
            $table->string('compliance', 20)->nullable();

            /* The owner's own words. The reason this module exists. */
            $table->text('explanation')->nullable();

            /* Where "being put right" is the claim, by when. */
            $table->date('expected_by')->nullable();

            /* ---- The inspector's decision on this response ---- */

            /* accepted | rejected | clarify - null while undecided. */
            $table->string('decision', 20)->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();

            $table->timestamps();

            /* One row per finding per invitation. An owner editing their
               draft updates the row; they never accumulate rows, and a
               replayed save cannot make two answers to one finding. */
            $table->unique(['owner_invitation_id', 'subject_type', 'subject_id'], 'owner_responses_subject_unique');
            $table->index(['inspection_id', 'decision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_responses');
    }
};
