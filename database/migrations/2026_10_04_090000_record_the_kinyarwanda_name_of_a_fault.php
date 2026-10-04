<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fault's name in Kinyarwanda.
 *
 * The unit's own schedule carries both — "Ikosa" beside "Fault" — and the
 * letters that impose these fines are written in Kinyarwanda. The fault
 * name reached those letters in English, because English was the only name
 * the platform held.
 *
 * Nullable: a fault with no translation yet falls back to its English name,
 * which is what happened to every one of them before this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faults', function (Blueprint $table) {
            $table->string('title_rw', 400)->nullable()->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('faults', function (Blueprint $table) {
            $table->dropColumn('title_rw');
        });
    }
};
