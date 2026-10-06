<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The letter's own body.
 *
 * A letter had no body of its own. The screen assembled one from the
 * clauses in config/letters.php and the Word export filled the approved
 * .docx, which carried its own wording - two documents for one letter, and
 * they disagreed. A permanent closure read on screen as a suspension until
 * the requirements were met and printed as a closure for good.
 *
 * Once set, this is the letter: the screen, the print view, the reviewer's
 * copy and the export all render these paragraphs. Until then the body
 * comes from the approved form, or from the clauses where no form exists -
 * and the first edit freezes whichever applied into the letter.
 *
 * Kept apart from body_html and content_html, which belong to the old free
 * editor and are read by nothing for a letter drafted from an inspection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->longText('letter_body')->nullable()->after('content_html');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('letter_body');
        });
    }
};
