<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A target is however many visits the period actually calls for, and a
 * district-wide sweep names a number no arbitrary ceiling should be
 * deciding for it. The 500 cap is gone from the form and from
 * validation, so the column has to stop being the next one: a small
 * integer runs out at 65,535 and would fail as a database error rather
 * than a message anyone could read. What still bounds a quantity is
 * the real constraint - a delegated share can never exceed what its
 * parent has left undelegated, checked in AssignmentController.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->change();
        });
    }

    public function down(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->unsignedSmallInteger('quantity')->change();
        });
    }
};
