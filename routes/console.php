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
 | The inspection Summary to the offices named in config/reports.php - the
 | City Manager, with the Vice Mayor and the Director of Inspection copied
 | in. Twice over: the week's send and the month's, each with a row of its
 | own in report_schedules and each registered here on its own cron.
 |
 | BOTH ARE OFF until somebody switches them on. A new installation
 | schedules nothing, because `enabled` on both rows starts false - see
 | config/reports.php on why that is the one default there that is not
 | merely a sensible value. ->when() below is what reads the switch, and
 | it reads it at the moment the job would fire.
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
$summaries = (function () {
    try {
        if (! Schema::hasTable('report_schedules')) {
            return [];
        }

        return [
            'reports:weekly-summary'  => \App\Models\ReportSchedule::for(),
            'reports:monthly-summary' => \App\Models\ReportSchedule::monthly(),
        ];
    } catch (\Throwable) {
        /* No database, or one mid-migration. Said nowhere and thrown
           nowhere: an artisan command must not fail because a scheduled
           job could not be worked out, and nothing is scheduled rather
           than something being scheduled wrongly. */
        return [];
    }
})();

foreach ($summaries as $command => $summary) {
    /* The row is read again inside when(), by name, rather than the one
       closed over above being asked: that object was built when this file
       was evaluated, and the switch has to be read at the moment the job
       would fire. Within the minute, with nothing to restart. */
    $report = $summary->report;

    Schedule::command($command)
        ->cron($summary->cronExpression())
        ->timezone(\App\Models\ReportSchedule::zone())
        ->when(fn () => \App\Models\ReportSchedule::for($report)->enabled)
        ->withoutOverlapping()
        ->description(
            'The inspection Summary to the City\'s named offices - '
            . $summary->whenInWords() . ', ' . \App\Models\ReportSchedule::zone()
            . ($summary->enabled ? '' : ' (OFF)')
        );
}

/*
 | The premises owner portal's daily sweep: one reminder to each owner
 | whose response period is nearly over, and the status written down on
 | the ones that have run out. See App\Console\Commands\RemindPremisesOwners.
 |
 | Fixed at 08:00 Kigali rather than read from a table, unlike the Summary
 | above. The Summary goes to the City's own offices and the Unit asked to
 | be able to move it from the screen; this goes to businesses, once per
 | invitation, and there is nothing about the hour that any office has a
 | view on. A setting nobody will ever change is a setting that only adds
 | a way for the job to be switched off by accident.
 |
 | The timezone is stated, as it is for the Summary: 08:00 without it
 | fires at ten in Kigali, which is not when somebody reads a deadline
 | reminder.
 |
 | withoutOverlapping() because a sweep that is still sending when the next
 | one starts would remind the same owner twice - the reminded_at stamp is
 | written before the mail is attempted precisely so that cannot happen,
 | and this is the belt beside that brace.
 |
 | Expiry does NOT depend on this running. Every guard in
 | App\Models\OwnerInvitation asks the clock rather than the status column,
 | so a scheduler that has stopped leaves nothing accessible that should
 | not be - only lists that say "opened" where the screen will correct
 | them to "expired" anyway.
 */
Schedule::command('owners:remind')
    ->dailyAt('08:00')
    ->timezone(\App\Support\Kigali::ZONE)
    ->withoutOverlapping()
    ->description('Remind premises owners before their response deadline, and close expired invitations');
