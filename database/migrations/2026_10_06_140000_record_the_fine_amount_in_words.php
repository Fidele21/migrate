<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The fine, written out in words.
 *
 * The unit's fine notice for an occupied building states the amount twice,
 * as a legal instrument does - once in words and once in figures:
 *
 *   "amande angana n'amafaranga y'u Rwanda ${money_wordsi}
 *    (${fineamount} Frw)"
 *
 * The figures the platform has. The words it does not, and it is not going
 * to invent them: rendering a number into Kinyarwanda is a question of
 * grammar, and a platform that gets it slightly wrong prints a mis-stated
 * sum on a signed notice of fine - a document that may be read in court
 * and that nobody would think to check, because the figures beside it are
 * right.
 *
 * So the officer writes the words, on the letter's own form, beside the
 * amount they are writing them for. It is their letter and their
 * accountability, and the reviewers read both halves before signing.
 *
 * Held on the letter rather than on the fine because it is wording, and
 * wording belongs to the document that carries it. The same fine cited in
 * two letters may well be written out differently in each.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('fine_amount_words', 255)->nullable()->after('deadline_date');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('fine_amount_words');
        });
    }
};
