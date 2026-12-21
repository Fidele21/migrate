<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The premises owner uploads nothing. Evidence is the inspector's.
 *
 * The portal shipped with an upload: photographs of what had been put
 * right, and documents that showed it. The Unit's answer is that evidence
 * of the state of a premises is recorded by the officer who stood in
 * front of it, and by nobody else. A photograph taken by the business
 * being inspected, of the thing it is being inspected about, is not
 * evidence of the same kind as one taken on a visit - and an inspector who
 * has to weigh it is being asked to do the premises' verification for it.
 *
 * So the owner's half of the portal now takes words and answers and no
 * files at all, and owner_evidence goes with it. Dropped rather than left
 * standing empty: an unused table is a table somebody will one day write
 * to, and the private disk directory it indexed would have gone on
 * accumulating files nothing read.
 *
 * The owner can still say what they have done, item by item, and an
 * inspector who wants to see it goes and looks - which is the follow-up
 * visit this portal exists to prepare, not replace.
 *
 * Reversible. down() rebuilds the table exactly as
 * an_owners_answer_carries_its_own_evidence created it, so a rollback
 * past this point lands on a schema the earlier migration recognises.
 * The files themselves are not restored; there is nothing to restore
 * them from, and on any installation reaching this there were none.
 */
return new class extends Migration
{
    public function up(): void
    {
        /* The foreign key from owner_responses is held on this table, so
           dropping it here takes the constraint with it. */
        Schema::dropIfExists('owner_evidence');
    }

    public function down(): void
    {
        if (Schema::hasTable('owner_evidence')) {
            return;
        }

        Schema::create('owner_evidence', function (Blueprint $table) {
            $table->id();

            $table->foreignId('owner_invitation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_response_id')->nullable()
                  ->constrained('owner_responses')->nullOnDelete();

            $table->string('disk', 20)->default('local');
            $table->string('path', 255);
            $table->string('original_name', 200)->nullable();
            $table->string('mime', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('scan_verdict', 60)->nullable();
            $table->string('caption', 200)->nullable();

            $table->timestamps();

            $table->index(['owner_invitation_id', 'created_at']);
            $table->index('owner_response_id');
        });
    }
};
