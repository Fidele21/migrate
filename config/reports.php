<?php

/*
|--------------------------------------------------------------------------
| Reports the platform sends out of its own accord
|--------------------------------------------------------------------------
|
| The dashboard is read by whoever opens it. A report that is *sent* is a
| different thing: it arrives in an office that did not ask for it that
| morning, under the City's name, carrying figures somebody will quote.
| So who it goes to is stated here rather than decided inside a service,
| and it is stated as roles rather than as addresses.
|
| Roles and not addresses on purpose. An address in a config file is a
| person, and people move desks; the City Manager's office does not. Every
| holder of the role, active and with an address on the account, is a
| recipient — see App\Services\SummaryReport::holders(). A role nobody
| holds simply yields nobody, which is why the service refuses to send a
| report with an empty To list rather than mailing it into the dark.
|
| Who may press Send is a separate question and is not answered here. That
| is report.summary.transmit, granted in RolePermissionSeeder to the Chief
| Inspector and the Senior Inspector. Being sent a report and being able
| to send one are different rights, and an office named below holds no
| part of the second by appearing there.
|
| Addresses an officer adds on top of these offices are not here either.
| They change month to month — a consultant, a committee sitting this
| quarter — so they live on the schedule row with the timing. See
| App\Models\ReportSchedule.
|
| One more thing this file cannot answer for: the mail's link back to the
| live Summary is built from APP_URL, because a scheduled command has no
| request to infer the address from. An APP_URL still pointing at
| localhost sends a link nobody outside the server can follow.
|
*/

return [

    /*
    |----------------------------------------------------------------------
    | The Summary
    |----------------------------------------------------------------------
    |
    | The inspection Summary sheet — every activity's own table, read
    | through its own named findings — as a PDF. Sent weekly, and on
    | demand from the Summary panel's own Transmit button.
    |
    */
    'summary' => [

        /*
         | The office the report is addressed to: the City Manager.
         |
         | A role created for this — see RolePermissionSeeder and the
         | the_city_manager_reads_the_city migration beside it, which
         | carries the role to an installation the seeder has already run
         | on. It reads the executive dashboard these figures are drawn
         | from, so a report arriving on a Monday can be opened rather
         | than only read.
         */
        'to' => ['City Manager'],

        /*
         | Copied in: the Vice Mayor and the Director of Inspection.
         |
         | Several roles, and every active holder of each. The Director
         | of Inspection is one per district, so a city-wide send copies
         | all three — which is the intent: each of them answers for
         | their district's share of what the sheet reports.
         |
         | Nobody here needs to hold report.summary.transmit, and none of
         | them does. Being sent a report and being able to send one are
         | different rights.
         */
        'cc' => ['Vice Mayor', 'Director of Inspection'],

        /*
         |--------------------------------------------------------------
         | The two automatic sends — FIRST-RUN DEFAULTS ONLY
         |--------------------------------------------------------------
         |
         | These five are not what governs the automatic sends. They are
         | the values each schedule row is created with the first time it
         | is asked for, and after that the row is the authority:
         | see App\Models\ReportSchedule and the Transmit panel on the
         | executive dashboard, which an officer uses to turn the send on
         | or off and to move it.
         |
         | Editing them here changes nothing on an installation that has
         | already run — to change a live schedule, use the panel, or:
         |
         |   php artisan tinker --execute="App\Models\ReportSchedule::for()
         |       ->update(['enabled' => false]);"
         |
         | The split is deliberate. Who the City addresses the report to
         | stays above, in a file nobody can edit at four o'clock on a
         | Friday. When it goes, and whether it goes this week, is an
         | operational decision an officer must be able to make without a
         | deployment — so it lives in the database.
         |
         | OFF to begin with, both of them, and that is the one default
         | here that is not merely a sensible value. An installation that
         | starts posting documents to the City Manager in the week it is
         | commissioned is posting them because nobody decided not to.
         | Switching an automatic send on is an act with a name against
         | it — see report_schedules.updated_by — and it is made on the
         | screen. The Transmit button is unaffected either way: turning
         | the schedule off was never meant to take the act away.
         |
         | THE WEEK  Friday at 18:00, the close of the working week. The
         |           window the send covers follows the hour it goes out
         |           rather than being fixed to a calendar week — see
         |           SummaryReport::lastWeek() — so a Friday evening send
         |           reports the week the reader has just worked, and a
         |           morning send reports the one that closed yesterday.
         |
         | THE MONTH The last day of each month at 18:00, covering that
         |           month. Same reasoning, a month over: it goes out at
         |           the hour the period it reports on ends.
         */
        'weekly' => env('REPORT_SUMMARY_WEEKLY', false),
        'day'    => 'friday',
        'at'     => '18:00',

        /* The monthly send. No day of its own: the last day of the month
           is not a choice, it is what "monthly" means here, and a screen
           offering the 29th would be offering a date three months of the
           year do not have. */
        'monthly'    => env('REPORT_SUMMARY_MONTHLY', false),
        'monthly_at' => '18:00',

        /* Kigali, not UTC. See App\Services\TableExport::ZONE — every
           time this platform prints is stated on this clock. */
        'zone' => 'Africa/Kigali',
    ],

];
