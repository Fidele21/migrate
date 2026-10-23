<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Recovery Officer may remove a payment that should never have been
 * recorded - typed against the wrong fine, or for an amount that was
 * never actually received. Soft-deleted rather than gone outright, the
 * same choice Fine itself already makes for a cancelled fine: what was
 * typed and why it was undone stays on record, it simply stops
 * counting. Fine::refreshSettlement() sums payments() as it always
 * has, and the trashed row is excluded from that by the trait alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fine_payments', function (Blueprint $table) {
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->after('deleted_at')->constrained('users')->nullOnDelete();
            $table->text('delete_reason')->nullable()->after('deleted_by');
        });
    }

    public function down(): void
    {
        Schema::table('fine_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropColumn(['deleted_at', 'delete_reason']);
        });
    }
};
