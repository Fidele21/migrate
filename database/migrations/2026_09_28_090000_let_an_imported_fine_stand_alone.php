<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A fine loaded from the paper register carries its own facts.
 *
 * Importing used to create a stub inspection for every row, because the
 * building category and the date had nowhere else to live. That made the
 * platform claim seventeen hundred inspections nobody carried out: the
 * dashboard counted them, the district totals counted them, and an officer
 * reading "buildings inspected" was reading paper fines.
 *
 * So the three facts the register actually records move onto the fine, and
 * no inspection is created at all. An inspection now means what it says -
 * somebody went and looked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            /* When the enforcement letter was issued. The deadline runs from
               this, and it is what the business will quote back. */
            $table->date('issued_on')->nullable()->after('case_reference');

            /* When the premises was looked at, as written in the register.
               Not an inspection in this platform's sense - a date on paper. */
            $table->date('inspected_on')->nullable()->after('issued_on');

            /* Category 1 to 5, or "public use". Kept because it is what
               prices the fault in the sanction schedule. */
            $table->string('building_category', 40)->nullable()->after('inspected_on');
        });

        /* Anything already imported: keep the fine, take back the inspection.
           Scoped strictly to rows carrying an import_id, so nothing an
           inspector recorded in the field is touched. */
        if (! Schema::hasColumn('inspections', 'import_id')) {
            return;
        }

        $imported = DB::table('inspections')->whereNotNull('import_id')->pluck('id');

        if ($imported->isEmpty()) {
            return;
        }

        /* Move the facts across before the inspections go, so an existing
           import keeps its dates and category rather than losing them. */
        DB::table('fines as f')
            ->join('inspections as i', 'i.id', '=', 'f.inspection_id')
            ->whereNotNull('i.import_id')
            ->update([
                'f.inspected_on'      => DB::raw('i.inspection_date'),
                'f.building_category' => DB::raw('i.building_category'),
            ]);

        DB::table('fines')->whereIn('inspection_id', $imported)->update(['inspection_id' => null]);

        foreach (['inspection_answers', 'inspection_faults', 'inspection_photos',
                  'inspection_team', 'wastewater_inspections'] as $child) {
            if (Schema::hasTable($child)) {
                DB::table($child)->whereIn('inspection_id', $imported)->delete();
            }
        }

        DB::table('inspections')->whereIn('previous_inspection_id', $imported)
            ->update(['previous_inspection_id' => null]);

        DB::table('inspections')->whereIn('id', $imported)->delete();
    }

    public function down(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            $table->dropColumn(['issued_on', 'inspected_on', 'building_category']);
        });
    }
};
