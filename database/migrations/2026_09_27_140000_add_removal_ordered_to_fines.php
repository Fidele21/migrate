<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks an enforcement record whose remedy is demolition, not money.
 *
 * A good part of the paper register carries no fine at all: the building is
 * ordered removed, or the works stopped. Those are the most serious findings
 * in the book, and leaving them out because nothing is owed would lose them.
 *
 * Held as a column rather than found by searching the action text, because a
 * list of premises to be demolished has to be exact. "Remove of building",
 * "removal at cost of defaulter" and "to remove the structure" all appear in
 * the register, and a LIKE query over free text is not a basis for sending
 * anyone to knock a house down.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            $table->boolean('removal_ordered')->default(false)->after('status')->index();
        });
    }

    public function down(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            $table->dropColumn('removal_ordered');
        });
    }
};
