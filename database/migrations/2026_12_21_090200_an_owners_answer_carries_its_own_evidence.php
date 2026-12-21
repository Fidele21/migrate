<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A photograph or document the premises owner uploaded.
 *
 * Held exactly as inspection photographs are held, and for the same
 * reason: this is evidence about a named business, and it is on the
 * private disk, served by a controller that asks who is looking before it
 * sends a byte. There is no public URL for any of it. See
 * App\Services\OwnerEvidenceStore for what is accepted and how, and
 * OwnerEvidenceController for who may read it back.
 *
 * Two columns here are not storage bookkeeping and are worth saying why:
 *
 *   sha256 is the file's content digest, taken on receipt. An owner who
 *   says "I sent you the service contract" and a Unit that says "this is
 *   the file you sent" need to be talking about the same bytes two years
 *   later, in front of somebody who trusts neither of them. It also makes
 *   a duplicate upload visible as a duplicate.
 *
 *   scan_verdict records what the content check concluded - that the
 *   bytes decoded as the image or the PDF they claimed to be, and what
 *   was done to them. Images are re-encoded, which is the cheapest
 *   defence there is against a file that is a picture to a viewer and
 *   something else to a parser; the column says so, per file, rather
 *   than leaving it to be inferred from the date against a deployment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_evidence', function (Blueprint $table) {
            $table->id();

            $table->foreignId('owner_invitation_id')->constrained()->cascadeOnDelete();

            /* Attached to one finding, or to the response as a whole
               where it is null - a single photograph of a repaired
               forecourt can answer four checklist items at once, and
               making the owner upload it four times would be absurd. */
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

    public function down(): void
    {
        Schema::dropIfExists('owner_evidence');
    }
};
