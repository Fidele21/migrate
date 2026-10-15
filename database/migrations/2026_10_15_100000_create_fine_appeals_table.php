<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An owner's appeal against a fine that was already served.
 *
 * Distinct from the pre-signing adjustment Fine already carries
 * (original_amount/adjusted_by/adjusted_at/adjust_reason, gated by
 * Fine::isAdjustable() to close the moment the letter is signed): an
 * appeal is the one deliberate route past that gate, because it exists
 * for exactly the case isAdjustable() was written to close off. What
 * the response proposes is kept here, separately, until the response
 * letter is approved - so the fine the register shows never disagrees
 * with the letter that was last served, for the whole time the appeal
 * is open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fine_appeals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('fine_id')->constrained()->cascadeOnDelete();

            /* Copied from the fine at filing time, so scoping who may
               respond never needs a join back through it. */
            $table->foreignId('district_id')->nullable()->constrained()->nullOnDelete();

            $table->string('appellant_name', 160)->nullable();
            $table->string('appellant_contact', 60)->nullable();
            $table->text('grounds');
            $table->date('filed_on');

            $table->string('evidence_path')->nullable();
            $table->string('evidence_name')->nullable();
            $table->timestamp('evidence_uploaded_at')->nullable();
            $table->foreignId('evidence_uploaded_by')->nullable()->constrained('users')->nullOnDelete();

            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamp('recorded_at')->useCurrent();

            // open | responded | withdrawn
            $table->string('status', 20)->default('open');

            $table->foreignId('response_document_id')->nullable()
                ->constrained('documents')->nullOnDelete();

            $table->decimal('proposed_amount', 12, 2)->nullable();
            $table->json('proposed_decision')->nullable();
            $table->text('proposal_reason')->nullable();
            $table->timestamp('applied_at')->nullable();

            $table->timestamps();

            $table->index(['fine_id', 'status']);
            $table->index(['district_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fine_appeals');
    }
};
