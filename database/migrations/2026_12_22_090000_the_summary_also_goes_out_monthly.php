<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Summary goes out monthly as well as weekly, and neither goes out
 * until somebody says so.
 *
 * Three changes, and the third is the one worth reading twice.
 *
 *   FREQUENCY   report_schedules gains a column saying what kind of send
 *               a row is. It is not a setting: the week's row is weekly
 *               and the month's row is monthly, for as long as either
 *               exists. It is written down so that nothing has to infer
 *               the shape of a schedule from the name of its report —
 *               see App\Models\ReportSchedule::isMonthly(), and the cron
 *               expression that reads it.
 *
 *   THE MONTH   a second row, for the last day of each month at 18:00.
 *               A row and not a frequency on the first row, because the
 *               two are not alternatives: a unit that wants a Friday
 *               sheet for itself and a month-end sheet for the City
 *               Manager's file wants both, and one row would make
 *               turning on the second turn off the first.
 *
 *   OFF         the automatic send starts switched off, and the weekly
 *               row that has been enabled since the table was created
 *               is switched off here — but ONLY where nobody has ever
 *               touched it.
 *
 * That last carve-out is the whole of the care in this migration. The
 * weekly row was created enabled, from a config default of true, by a
 * migration that ran before any screen could set it; on most
 * installations nobody has since opened the panel, so "enabled" there
 * records a default and not a decision. Those rows are turned off.
 *
 * A row with updated_by set, or one that has actually sent something, is
 * a row somebody chose, and it is left exactly as it is. Switching off a
 * send an officer deliberately switched on — silently, in a deployment —
 * would be this platform deciding something on their behalf, which is
 * the very thing the new default exists to avoid.
 *
 * The same test decides whether the day and hour are moved to Friday
 * 18:00, for the same reason: Monday 08:00 on an untouched row is a
 * default to be replaced, and on a row somebody set it is an arrangement
 * with a meeting behind it.
 *
 * The enabled column keeps its default of true, deliberately untouched.
 * Every insert into this table states the value — this migration's does,
 * and ReportSchedule::for() does — so the column default is reachable
 * only from a database console, where a person is already stating what
 * they mean. Rewriting a column default across MySQL and SQLite to guard
 * against nobody is not worth a table rebuild.
 *
 * Idempotent. Safe to run twice, and safe on a database where the panel
 * has already created the monthly row by asking for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_schedules')) {
            return;
        }

        if (! Schema::hasColumn('report_schedules', 'frequency')) {
            Schema::table('report_schedules', function (Blueprint $table) {
                /* 'weekly' or 'monthly'. A string and not an enum: the
                   two values are read by one class and adding a third
                   should not need a column rebuilt on a live table. */
                $table->string('frequency', 10)->default('weekly')->after('report');
            });

            /* Every row that existed before this column is the weekly
               send, because it was the only send there was. */
            DB::table('report_schedules')->update(['frequency' => 'weekly']);
        }

        /* ---- The weekly row, where nobody has chosen anything ---- */
        $untouched = DB::table('report_schedules')
            ->where('report', 'summary')
            ->whereNull('updated_by')
            ->whereNull('last_sent_at')
            ->update([
                'enabled'     => false,
                'day_of_week' => 5,        // Friday
                'time_of_day' => '18:00',
                'updated_at'  => now(),
            ]);

        echo $untouched
            ? "  The weekly send is off until somebody switches it on, and now falls on Friday at 18:00.\n"
            : "  The weekly send was already somebody's own decision - left as it is.\n";

        /* ---- The monthly row ---- */
        $exists = DB::table('report_schedules')->where('report', 'summary-monthly')->exists();

        if (! $exists) {
            DB::table('report_schedules')->insert([
                'report'      => 'summary-monthly',
                'frequency'   => 'monthly',
                'enabled'     => (bool) config('reports.summary.monthly', false),

                /* Carried but not read. The last day of the month is not
                   a weekday, and the month's send takes its date from the
                   calendar rather than from this column - see
                   ReportSchedule::cronExpression(). Set to the weekly
                   default rather than left at the column's, so a row read
                   by something that does not know about frequency yet
                   says something sensible rather than "Monday". */
                'day_of_week' => 5,
                'time_of_day' => substr((string) config('reports.summary.monthly_at', '18:00'), 0, 5),
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            echo "  The monthly send is registered, off, for the last day of each month at 18:00.\n";
        } else {
            echo "  The monthly send already exists - left as it is.\n";
        }
    }

    /**
     * The monthly row goes; the weekly row stays as it is.
     *
     * Rolling back restores the column, not the decision. Whether the
     * weekly send is on, and on which day, is something an officer may
     * have set since this ran, and a down() that put Monday 08:00 back
     * would be undoing their work rather than this migration's.
     */
    public function down(): void
    {
        if (! Schema::hasTable('report_schedules')) {
            return;
        }

        DB::table('report_schedules')->where('report', 'summary-monthly')->delete();

        if (Schema::hasColumn('report_schedules', 'frequency')) {
            Schema::table('report_schedules', function (Blueprint $table) {
                $table->dropColumn('frequency');
            });
        }
    }
};
