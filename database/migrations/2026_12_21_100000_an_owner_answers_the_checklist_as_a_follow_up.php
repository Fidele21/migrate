<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner answers the checklist itself, the way a follow-up visit does.
 *
 * WHAT CHANGED AND WHY
 *
 * The portal first asked the owner to answer only the findings that went
 * against them, on a vocabulary of its own - "put right", "being put
 * right", "disputed". That reads well and cannot produce a mark. A
 * compliance percentage is earned weight over possible weight across the
 * whole checklist, so a form that only ever shows the failures has no
 * denominator: a premises that failed three items of seventy would score
 * 100% or 0% and nothing in between, whatever the owner answered.
 *
 * The Unit asked for the owner to see their compliance mark after
 * submitting. That requires the whole checklist, and the whole checklist
 * answered the way an inspector answers it on a follow-up visit: Yes, No
 * or Not applicable against each item, with the previous visit's answers
 * carried in so the owner is correcting a position rather than starting
 * from nothing.
 *
 * So `status` joins the table, holding exactly what inspection_answers
 * holds, and the owner's checklist rows are keyed to checklist_items
 * rather than to inspection_answers - see OwnerResponse::SUBJECT_ITEM.
 * Two reasons for that re-keying:
 *
 *   An item the inspector never answered has no inspection_answers row to
 *   point at, and the owner is now offered every item on the template.
 *
 *   A checklist item is the stable identity of a requirement. It is what
 *   the inspector's own follow-up form keys its fields on, so the two
 *   forms now name the same things in the same way.
 *
 * `compliance` stays, and is not redundant. It still carries the owner's
 * position on a recorded FAULT, which is not a checklist item, carries no
 * weight, and is answered by agreeing or disputing rather than by Yes or
 * No. See OwnerResponse::CLAIMS.
 *
 * NOTHING HERE MAKES A VISIT. The owner's answers live in this table and
 * are scored in it; they never reach inspection_answers and never create
 * an inspections row. A visit is something an inspector carried out, and
 * only an inspector records one. What the owner produces is a
 * self-assessment, labelled as such on every screen that shows it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_responses', function (Blueprint $table) {
            /* yes | no | na - the same three an inspector gives, and the
               same prohibition rule applies: an item that asks whether
               something forbidden is present complies on "no". See
               OwnerResponse::complied(), which states it once for both. */
            $table->string('status', 10)->nullable()->after('subject_id');

            /* The self-assessed mark is read for a whole invitation at a
               time, over its item rows. */
            $table->index(['owner_invitation_id', 'subject_type']);
        });
    }

    public function down(): void
    {
        Schema::table('owner_responses', function (Blueprint $table) {
            $table->dropIndex(['owner_invitation_id', 'subject_type']);
            $table->dropColumn('status');
        });
    }
};
