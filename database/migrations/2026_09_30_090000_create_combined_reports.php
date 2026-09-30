<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A report covering many premises over a period.
 *
 * Built on documents rather than beside it, so a combined report signs,
 * seals, verifies and is served exactly as a single report does. The whole
 * machinery - certificate signing, the frozen PDF, the public verification
 * page - applies without being written twice, and there is one set of rules
 * about what a signature means rather than two that could drift apart.
 *
 * What a combined report needs that a single one does not is the period it
 * covers and the several inspections it draws on, which is what these add.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            /* The window the report covers. Printed on it, because "the
               inspections we had at the time" is not a period anybody can
               check afterwards. */
            $table->date('period_from')->nullable()->after('letter_type');
            $table->date('period_to')->nullable()->after('period_from');

            /* Which kind of inspection it draws together - construction,
               petrol, wastewater. A combined report mixes premises, never
               inspection types: the findings would not be comparable. */
            $table->string('subject_type_code', 40)->nullable()->after('period_to');
        });

        /* Which inspections a report covers.
           A pivot rather than a column, because one report covers many
           inspections and one inspection may appear in several reports -
           a monthly report and a quarterly one over the same visit. */
        Schema::create('combined_report_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inspection_id')->constrained()->cascadeOnDelete();

            /* Where it sits in the table. The order an officer put them in
               is part of the document once it is signed. */
            $table->unsignedInteger('position')->default(0);

            $table->timestamps();

            $table->unique(['document_id', 'inspection_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('combined_report_inspections');

        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['period_from', 'period_to', 'subject_type_code']);
        });
    }
};
