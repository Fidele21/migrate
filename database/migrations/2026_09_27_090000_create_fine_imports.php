<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an imported fine came from.
 *
 * Seventeen hundred fines raised on paper are about to sit in the same
 * register as the handful raised in the platform, and they must stay
 * distinguishable for good. Three reasons:
 *
 *   A batch loaded wrongly has to be identifiable to be undone. Picking
 *   rows out by hand afterwards is not a recovery plan.
 *
 *   Collection figures mean different things for a fine served on paper
 *   two years ago and one raised here last week. Reporting them together
 *   without being able to separate them produces numbers nobody can
 *   explain.
 *
 *   An auditor asking where a figure came from deserves an answer better
 *   than "it was in the spreadsheet".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fine_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('filename', 200);
            /* The file's own fingerprint, so the same spreadsheet loaded
               twice by mistake is recognisable. */
            $table->string('file_hash', 64)->index();

            $table->unsignedInteger('rows_read')->default(0);
            $table->unsignedInteger('fines_created')->default(0);
            $table->unsignedInteger('rows_skipped')->default(0);
            $table->unsignedInteger('entities_created')->default(0);

            $table->decimal('total_amount', 14, 2)->default(0);

            /* What the run decided and what it could not: unmatched faults,
               amounts that disagreed with the schedule, rows refused. Held
               as JSON because it is read by people, not queried. */
            $table->json('report')->nullable();
            $table->text('note')->nullable();

            $table->timestamps();
        });

        Schema::table('fines', function (Blueprint $table) {
            $table->foreignId('import_id')->nullable()->after('id')
                  ->constrained('fine_imports')->nullOnDelete();
        });

        /* The stub inspection a paper fine hangs from is marked too, so
           seventeen hundred of them are never mistaken for field work. */
        Schema::table('inspections', function (Blueprint $table) {
            $table->foreignId('import_id')->nullable()->after('id')
                  ->constrained('fine_imports')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inspections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_id');
        });

        Schema::table('fines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_id');
        });

        Schema::dropIfExists('fine_imports');
    }
};
