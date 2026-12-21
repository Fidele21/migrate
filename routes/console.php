<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| What the platform does without being asked
|--------------------------------------------------------------------------
|
| Needs one of these running, or nothing here ever fires:
|
|   php artisan schedule:work          in development - one process, and
|                                      it spawns schedule:run each minute
|
|   * * * * * php artisan schedule:run  in production, from cron or the
|                                       Windows Task Scheduler
|
| Every entry is also runnable by hand - see each command's own docblock -
| so a week that was missed can always be sent without waiting for the
| next one.
|
| `php artisan schedule:list` prints what is registered and when each is
| next due, which is the quickest way to check that a change made on the
| screen actually reached the scheduler.
|
*/

/*
 | The week's inspection Summary to the offices named in
 | config/reports.php - the City Manager, with the Vice Mayor and the
 | Director of Inspection copied in.
 |
 | WHEN it goes is not decided here. It is read from report_schedules,
 | which the Transmit panel on the executive dashboard writes - see
 | App\Models\ReportSchedule and DashboardController::saveSummarySchedule().
 | An officer moving the send to Tuesday at seven, or switching it off for
 | a fortnight, is a thing that has to be doable without a deployment.
 |
 | Reading the database here works because of how the scheduler runs: both
 | `schedule:work` and a cron entry invoke `schedule:run` afresh every
 | minute, and each invocation boots the application and evaluates this
 | file again. So a change saved on the screen is in force within the
 | minute, with nothing to restart. That is also why the row is read
 | rather than cached.
 |
 | Guarded three ways, because this file is evaluated by every artisan
 | command there is - `migrate` on a database that has no such table yet
 | included:
 |
 |   hasTable   the table may not exist. Before it does, the schedule
 |              falls back to config, which is what it was before the
 |              screen could set it
 |
 |   try/catch  the database may not be reachable at all. `artisan` has to
 |              keep working when it is not, or a platform with a stopped
 |              database could not run the very commands that diagnose it
 |
 |   ->when()   the switch is re-read at the moment the job would fire, so
 |              turning it off takes effect on the next tick rather than
 |              at the next boot
 |
 | The timezone is stated rather than left to the application's, which is
 | UTC: a job set for 08:00 without it fires at ten in Kigali, by which
 | time the Monday meeting has had to do without it.
 |
 | withoutOverlapping() because a city-wide quarter is a real query and a
 | second run starting on top of the first would send the report twice.
 | onOneServer() is deliberately not asked for: it needs a shared cache
 | lock the single-server deployment has no use for, and a platform told
 | to require one would silently stop scheduling if that cache were ever
 | swapped for an array driver.
 */
$summary = (function () {
    try {
        if (! Schema::hasTable('report_schedules')) {
            return null;
        }

        return \App\Models\ReportSchedule::for();
    } catch (\Throwable) {
        /* No database, or one mid-migration. Said nowhere and thrown
           nowhere: an artisan command must not fail because a scheduled
           job could not be worked out, and nothing is scheduled rather
           than something being scheduled wrongly. */
        return null;
    }
})();

if ($summary) {
    Schedule::command('reports:weekly-summary')
        ->cron($summary->cronExpression())
        ->timezone(\App\Models\ReportSchedule::zone())
        ->when(fn () => \App\Models\ReportSchedule::for()->enabled)
        ->withoutOverlapping()
        ->description(
            "The week's inspection Summary to the City's named offices"
            . ' (' . $summary->dayName() . ' ' . $summary->timeOfDay() . ', '
            . \App\Models\ReportSchedule::zone() . ')'
        );
}
