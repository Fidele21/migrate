<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A registry entry corrected after the fact, and the reason given.
 *
 * The registry used to be one-way: a reference, once recorded, could not
 * be changed, and a scanned copy could only be replaced before dispatch.
 * That is the right instinct and the wrong rule. The reference comes off
 * a paper book kept outside this platform and is typed by hand, so a
 * mistyped number is a real and ordinary thing; so is a scan that turns
 * out to be the wrong page, or unreadable, discovered only after the
 * letter went out. With no way to correct either, the Secretary's only
 * remedy was to have the whole letter redrafted and re-approved, which
 * is why wrong numbers were instead being left standing.
 *
 * So a correction is allowed, and made expensive instead of impossible:
 * it takes the letter.amend permission, it takes a written reason, and
 * it writes a row here. The row is insert-only - no updated_at, no soft
 * delete, deliberately, exactly as document_transitions - and it keeps
 * the value that was replaced, so the registry can always show what the
 * entry said before, who changed it, from which address, and why.
 *
 * superseded_path is the same idea applied to a file: a replaced scan is
 * never deleted from the disk, only displaced, so the copy that was on
 * file when the letter was dispatched stays retrievable. An owner who
 * disputes a notice two years from now is entitled to see the document
 * that was actually served on them, not only the one that replaced it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('letter_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();

            /* Which entry was corrected: 'reference' or 'scan'. */
            $table->string('field', 20);

            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();

            /* Where the displaced scan still sits, for a 'scan' correction. */
            $table->string('superseded_path')->nullable();

            /* Not nullable. A correction with no stated reason is the
               thing this table exists to prevent. */
            $table->text('reason');

            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_role', 60);
            $table->string('ip_address', 45)->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['document_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('letter_amendments');
    }
};
