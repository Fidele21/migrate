<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The letter's own file.
 *
 * A letter was data and nothing else: letter_body held the paragraphs, the
 * facts came off the inspection, and the Word file was built from scratch
 * on every download and thrown away again. Nothing was kept, so there was
 * nothing to open, nothing to edit in place, and no way to accept a letter
 * the unit had written outside the platform.
 *
 * So a letter now has a file, and that file is held. It comes into being
 * one of three ways, recorded in letter_origin:
 *
 *   'template'  the approved .docx for this inspection type and letter
 *               type, filled with the letter's body and facts
 *
 *   'rendered'  written out by the platform from the clauses in
 *               config/letters.php, where the inspection type has no
 *               approved form yet
 *
 *   'imported'  a .docx the officer supplied. It is the letter as it
 *               stands and nothing regenerates it
 *
 * The first two are derived, so they are rebuilt whenever the letter or
 * the approved form it came from changes - which is what letter_file_at
 * and letter_source_hash are for. The third is not derived from anything,
 * which is the point of it, and is therefore never rebuilt.
 *
 * Kept apart from is_manual and imported_from, which say that a document's
 * link to its inspection has been broken in the old free editor. An
 * imported letter here is still this inspection's letter, still travels
 * the approval chain, and still carries the facts - only its wording came
 * from a file rather than from a form.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            /* Which of the three ways this letter's file was made. Null
               until a file has been made at all. */
            $table->string('letter_origin', 12)->nullable()->after('letter_body');

            /* The file itself, relative to the local disk, and its digest.
               The digest is what lets a reviewer be told that the letter
               they are approving is the file that is held, rather than
               something a later download might rebuild differently. */
            $table->string('letter_file_path')->nullable()->after('letter_origin');
            $table->string('letter_file_hash', 64)->nullable()->after('letter_file_path');
            $table->timestamp('letter_file_at')->nullable()->after('letter_file_hash');

            /* The approved form this letter was born from, and a digest of
               everything the held file was made from - the form itself and
               the whole assembly that went into it.

               The digest is what says whether the held file is still the
               letter. Comparing write times instead would miss an edit
               landing in the same second as the last write, and it could
               never notice an administrator replacing an approved .docx
               underneath letters not yet issued. See LetterFile::isStale. */
            $table->string('letter_source_template')->nullable()->after('letter_file_at');
            $table->string('letter_source_hash', 64)->nullable()->after('letter_source_template');

            /* An imported letter keeps the name it arrived under and the
               reason it was imported at all. An import bypasses the
               approved wording, so the record has to say who decided that
               and why - the reason is read by the reviewers, not stored
               for its own sake. */
            $table->string('letter_import_name')->nullable()->after('letter_source_hash');
            $table->text('letter_import_reason')->nullable()->after('letter_import_name');
            $table->foreignId('letter_imported_by')->nullable()->after('letter_import_reason')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('letter_imported_by');
            $table->dropColumn([
                'letter_origin', 'letter_file_path', 'letter_file_hash',
                'letter_file_at', 'letter_source_template', 'letter_source_hash',
                'letter_import_name', 'letter_import_reason',
            ]);
        });
    }
};
