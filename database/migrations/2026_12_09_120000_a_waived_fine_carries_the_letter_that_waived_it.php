<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The letter that waived a fine, kept with the fine.
 *
 * Waiving is the one correction that gives money away. Every other one
 * restates what was already true - the premises name was misspelt, the
 * paid figure was typed from the wrong line - and a written reason is
 * enough to stand behind it. A waiver is a decision the City has to be
 * able to produce on paper: somebody signed something saying this
 * business no longer owes six million francs, and "the reason was
 * recorded in the platform" is not that paper.
 *
 * So a fine cannot be waived through FineOverrideController without the
 * signed letter attached. These columns are where it lives, and they
 * deliberately repeat the shape of evidence_path/evidence_name/
 * evidence_uploaded_at/evidence_uploaded_by rather than inventing a
 * second one: the two files answer different questions - the served
 * letter that created the debt, and the letter that lifted it - and
 * neither should overwrite the other.
 *
 * On the private 'local' disk, as the served letters are: a waiver names
 * a business and what it was accused of, and is served through a route
 * that asks fine.view rather than sitting under public/.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            if (! Schema::hasColumn('fines', 'waiver_path')) {
                $table->string('waiver_path')->nullable()->after('evidence_uploaded_by');
            }
            if (! Schema::hasColumn('fines', 'waiver_name')) {
                $table->string('waiver_name')->nullable()->after('waiver_path');
            }
            if (! Schema::hasColumn('fines', 'waiver_uploaded_at')) {
                $table->timestamp('waiver_uploaded_at')->nullable()->after('waiver_name');
            }
            if (! Schema::hasColumn('fines', 'waiver_uploaded_by')) {
                $table->foreignId('waiver_uploaded_by')->nullable()->after('waiver_uploaded_at')
                    ->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            if (Schema::hasColumn('fines', 'waiver_uploaded_by')) {
                $table->dropConstrainedForeignId('waiver_uploaded_by');
            }

            $table->dropColumn(array_values(array_filter(
                ['waiver_path', 'waiver_name', 'waiver_uploaded_at'],
                fn ($column) => Schema::hasColumn('fines', $column)
            )));
        });
    }
};
