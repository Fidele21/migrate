<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The scanned letter that proves a fine was served.
 *
 * A fine loaded from the paper register rests on a letter somebody signed and
 * delivered. Until that letter is attached there is nothing in the platform
 * to show a business, or a court, that the debt was ever served - only a row
 * somebody typed. So the scan is what turns a proposal into money owed.
 *
 * Kept on the private disk, reachable only through a route that checks who is
 * asking: an enforcement letter names a person, their premises and what they
 * were accused of.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            $table->string('evidence_path')->nullable()->after('building_category');

            /* The name the officer uploaded it under. A stored path is a
               hash nobody recognises; this is what goes on screen. */
            $table->string('evidence_name')->nullable()->after('evidence_path');

            $table->timestamp('evidence_uploaded_at')->nullable()->after('evidence_name');

            $table->foreignId('evidence_uploaded_by')->nullable()->after('evidence_uploaded_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('evidence_uploaded_by');
            $table->dropColumn(['evidence_path', 'evidence_name', 'evidence_uploaded_at']);
        });
    }
};
