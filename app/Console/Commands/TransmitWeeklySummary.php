<?php

namespace App\Console\Commands;

use App\Models\ReportSchedule;
use App\Services\SummaryReport;
use Illuminate\Console\Command;

/**
 * The week's inspection Summary, sent to the offices named in
 * config/reports.php.
 *
 * Run by the scheduler on Monday morning Kigali time for the week that
 * has just closed — see routes/console.php — and runnable by hand, which
 * is how a week that was missed gets sent:
 *
 *   php artisan reports:weekly-summary
 *   php artisan reports:weekly-summary --from=2026-12-01 --to=2026-12-07
 *   php artisan reports:weekly-summary --district=Gasabo
 *   php artisan reports:weekly-summary --dry
 *
 * City-wide by default, because the offices this is addressed to read
 * the city rather than a district. A district may be named all the same:
 * the same sheet narrowed, for a meeting that is about one of them.
 *
 * Who it reaches is the offices named in config/reports.php plus whatever
 * addresses are saved on the schedule - see App\Models\ReportSchedule and
 * the Transmit panel that writes them. An address added there is added
 * for the automatic send as much as for a send by hand; a box that only
 * worked when somebody pressed a button would be a box that does nothing
 * on the one send nobody is watching.
 *
 * --dry builds nothing and sends nothing: it names the recipients and
 * the window, so a change made on the screen can be checked without
 * putting a mail in the City Manager's inbox to find out whether it
 * worked.
 */
class TransmitWeeklySummary extends Command
{
    protected $signature = 'reports:weekly-summary
                            {--from= : First day of the window (YYYY-MM-DD). Defaults to last Monday}
                            {--to= : Last day of the window (YYYY-MM-DD). Defaults to last Sunday}
                            {--district= : Narrow to one district. City-wide by default}
                            {--dry : Build it and name the recipients, but send nothing}';

    protected $description = "Send the inspection Summary for a week to the City's named offices";

    public function handle(SummaryReport $report): int
    {
        $week = SummaryReport::lastWeek();

        $from = $this->option('from') ?: $week['from'];
        $to   = $this->option('to')   ?: $week['to'];

        /* Said the way a reader says it, because this string is printed
           on the file and read out at a meeting. Only the default week
           gets the label already worked out; a window given on the
           command line is stated from its own two dates. */
        $periodLabel = ($from === $week['from'] && $to === $week['to'])
            ? $week['label']
            : \Illuminate\Support\Carbon::parse($from)->format('j M Y')
              . ' to ' . \Illuminate\Support\Carbon::parse($to)->format('j M Y');

        $district = $this->option('district') ?: null;

        $filters = array_filter([
            'district' => $district,
            'from'     => $from,
            'to'       => $to,
        ]);

        $scopeLine = ($district ?: 'All districts') . ' · ' . $periodLabel;

        $this->line('Summary for <info>' . $scopeLine . '</info>');

        /* The addresses an officer has added for the automatic send,
           read here and handed to the service, so the schedule's own
           settings govern the schedule's own send. */
        $schedule = ReportSchedule::for();

        /* Named before anything is built, so a misconfigured role or an
           empty seat shows up as the first line of output rather than
           after a PDF has been written for nobody. */
        $addressed = $report->addresses(
            (array) config('reports.summary.to', []),
            $schedule->extraTo(),
        );

        $copied = $report->addresses(
            (array) config('reports.summary.cc', []),
            $schedule->extraCc(),
        );

        $this->line('  To: ' . ($addressed ? implode(', ', $addressed) : '(nobody)'));
        $this->line('  Cc: ' . ($copied    ? implode(', ', $copied)    : '(nobody)'));

        if ($this->option('dry')) {
            $this->comment('  Dry run — nothing sent.');

            return self::SUCCESS;
        }

        $result = $report->send(
            $filters,
            $periodLabel,
            $scopeLine,
            null,
            $schedule->extraTo(),
            $schedule->extraCc(),
        );

        if (! $result['sent']) {
            /* A failure, and reported as one: the scheduler's own log
               shows a non-zero exit, and an operator reading it is told
               what to fix rather than that something went wrong. */
            $this->error('  ' . $result['reason']);

            return self::FAILURE;
        }

        $this->info('  Sent — ' . $result['tables'] . ' '
                    . \Illuminate\Support\Str::plural('table', $result['tables'])
                    . ' to ' . count($result['to']) . ' '
                    . \Illuminate\Support\Str::plural('recipient', count($result['to']))
                    . (count($result['cc']) ? ', ' . count($result['cc']) . ' copied' : ''));

        return self::SUCCESS;
    }
}
