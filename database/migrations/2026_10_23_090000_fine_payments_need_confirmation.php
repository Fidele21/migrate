<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An Assistant Recovery Officer records a payment the same way a
 * Recovery Officer does, but is not yet trusted to make it count on
 * its own - it sits unconfirmed until a Recovery Officer reviews it.
 * confirmed_at is the single marker for both cases: the three existing
 * recorders stamp it at the moment they record (see
 * FineController::pay()), so nothing changes for them, while an
 * Assistant Recovery Officer's entry waits with it null until someone
 * does. See Fine::refreshSettlement(), which now only counts what is
 * confirmed.
 *
 * A Recovery Officer may also correct any payment, whoever recorded
 * it - edited_by/edited_at/edit_reason keep that correction on record,
 * with the reason required whenever it was not their own entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fine_payments', function (Blueprint $table) {
            $table->foreignId('confirmed_by')->nullable()->after('recorded_by')->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');

            $table->foreignId('edited_by')->nullable()->after('confirmed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('edited_at')->nullable()->after('edited_by');
            $table->text('edit_reason')->nullable()->after('edited_at');
        });
    }

    public function down(): void
    {
        Schema::table('fine_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn('confirmed_at');
            $table->dropConstrainedForeignId('edited_by');
            $table->dropColumn(['edited_at', 'edit_reason']);
        });
    }
};
