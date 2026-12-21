<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the Summary goes out automatically, and who else it reaches.
 *
 * The weekly send began life in config/reports.php, and the offices it
 * is addressed to still live there: who the City writes to is a decision
 * of the City's, made once, and a config file is the right place for a
 * decision nobody should be able to change at four o'clock on a Friday.
 *
 * What does not belong there is everything an officer legitimately needs
 * to change without a deployment:
 *
 *   WHETHER IT SENDS AT ALL  a quiet fortnight, a mail server being
 *                            moved, a Monday the office is shut
 *
 *   WHEN                     the Monday meeting moves to Tuesday, or to
 *                            seven o'clock
 *
 *   WHO ELSE                 a consultant on a project, a committee
 *                            sitting this quarter, a colleague covering
 *                            an office - addresses that are nobody's
 *                            role and will not be next month
 *
 * Those three are this table. Editing config and redeploying to skip one
 * week is not a workflow anybody follows; they would turn the cron off
 * at the server instead, where nothing in the platform can see that they
 * did, and the figures would simply stop arriving with nothing on any
 * screen saying why.
 *
 * One row per report, keyed by name. There is one report today - the
 * Summary - and the table is keyed rather than single-row so the next
 * one needs no migration of its own.
 *
 * Deliberately NOT a general settings table. A key/value store would
 * take any key at all, which means the schedule's own shape would be
 * enforced nowhere: a day of 9, a time of "later", a To list that is a
 * string. Here the columns say what the thing is, and
 * App\Models\ReportSchedule is the one place that reads them.
 *
 * The extra addresses are plain text, and that is the whole of what they
 * are: an address typed by an officer is not an account, holds no
 * permission, and gets a PDF and nothing else. Nothing here can be used
 * to reach a screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();

            /* Which report. 'summary' is the only one today; see
               App\Models\ReportSchedule::SUMMARY. */
            $table->string('report', 40)->unique();

            /* Whether the automatic send runs at all. The button on the
               screen is unaffected either way - an officer may always
               send by hand, and turning the schedule off is not meant to
               take away the act, only its automation. */
            $table->boolean('enabled')->default(true);

            /* 0 Sunday to 6 Saturday, as Carbon and cron both count
               them, and HH:MM on the clock the report is read on - see
               ReportSchedule::zone(). Stored rather than a cron string:
               a cron expression is five fields of which this uses two,
               and the other three would be free to say something the
               screen has no way to show. */
            $table->unsignedTinyInteger('day_of_week')->default(1);
            $table->string('time_of_day', 5)->default('08:00');

            /* Addresses added on top of whatever the roles in
               config/reports.php resolve to. Never instead of: the
               offices the City named are always written to, and these
               are additions an officer is answerable for. */
            $table->json('extra_to')->nullable();
            $table->json('extra_cc')->nullable();

            /* Who last changed any of the above. A schedule that stopped
               sending is the first thing somebody asks about, and "it
               was off" is only half an answer. */
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            /* What actually went out last, and who sent it - null where
               it was the schedule rather than a person. Read by the
               panel so an officer can see whether this week's has
               already gone before sending a second copy. */
            $table->timestamp('last_sent_at')->nullable();
            $table->foreignId('last_sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('last_sent_to')->nullable();

            $table->timestamps();
        });

        /* The Summary's own row, carrying what config/reports.php has
           been saying all along, so nothing changes the day this runs -
           the schedule an installation already has is the schedule it
           keeps. */
        DB::table('report_schedules')->insert([
            'report'      => 'summary',
            'enabled'     => (bool) config('reports.summary.weekly', true),
            'day_of_week' => match (strtolower((string) config('reports.summary.day', 'monday'))) {
                'sunday'    => 0,
                'tuesday'   => 2,
                'wednesday' => 3,
                'thursday'  => 4,
                'friday'    => 5,
                'saturday'  => 6,
                default     => 1,
            },
            'time_of_day' => substr((string) config('reports.summary.at', '08:00'), 0, 5),
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedules');
    }
};
