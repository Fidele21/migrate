<?php

namespace App\Console\Commands;

use App\Models\ReportSchedule;
use App\Services\SummaryReport;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Sending the inspection Summary to the offices config/reports.php names.
 *
 * What the week's send and the month's send have in common, which is
 * everything except the period they cover and the schedule row they
 * belong to. Two commands rather than one with a --monthly flag, because
 * the scheduler registers each on its own cron and an operator sending a
 * missed one by hand should not have to remember which flag makes it the
 * right kind of report:
 *
 *   php artisan reports:weekly-summary
 *   php artisan reports:monthly-summary
 *
 * Both take the same options, and both are runnable by hand - which is
 * how a period that was missed gets sent:
 *
 *   php artisan reports:weekly-summary --from=2026-12-01 --to=2026-12-07
 *   php artisan reports:monthly-summary --district=Gasabo
 *   php artisan reports:monthly-summary --dry
 *
 * City-wide by default, because the offices this is addressed to read the
 * city rather than a district. A district may be named all the same: the
 * same sheet narrowed, for a meeting that is about one of them.
 *
 * Who it reaches is the offices named in config/reports.php plus whatever
 * addresses are saved on this send's own schedule row - see
 * App\Models\ReportSchedule and the Transmit panel that writes them. An
 * address added there is added for the automatic send as much as for a
 * send by hand; a box that only worked when somebody pressed a button
 * would be a box that does nothing on the one send nobody is watching.
 *
 * --dry builds nothing and sends nothing: it names the recipients and the
 * window, so a change made on the screen can be checked without putting a
 * mail in the City Manager's inbox to find out whether it worked.
 */
abstract class TransmitSummary extends Command
{
    /**
     * The period this command reports on, where none is given.
     *
     * @return array{from: string, to: string, label: string}
     */
    abstract protected function period(): array;

    /** Which schedule row carries this send's addresses and its record. */
    abstract protected function scheduleReport(): string;

    public function handle(SummaryReport $report): int
    {
        $period = $this->period();

        $from = $this->option('from') ?: $period['from'];
        $to   = $this->option('to')   ?: $period['to'];

        /* Said the way a reader says it, because this string is printed
           on the file and read out at a meeting. Only the default period
           gets the label already worked out; a window given on the
           command line is stated from its own two dates. */
        $periodLabel = ($from === $period['from'] && $to === $period['to'])
            ? $period['label']
            : Carbon::parse($from)->format('j M Y') . ' to ' . Carbon::parse($to)->format('j M Y');

        $district = $this->option('district') ?: null;

        $filters = array_filter([
            'district' => $district,
            'from'     => $from,
            'to'       => $to,
        ]);

        $scopeLine = ($district ?: 'All districts') . ' · ' . $periodLabel;

        $this->line('Summary for <info>' . $scopeLine . '</info>');

        /* The addresses an officer has added for this automatic send,
           read here and handed to the service, so the schedule's own
           settings govern the schedule's own send. */
        $schedule = ReportSchedule::for($this->scheduleReport());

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
            $this->scheduleReport(),
        );

        if (! $result['sent']) {
            /* A failure, and reported as one: the scheduler's own log
               shows a non-zero exit, and an operator reading it is told
               what to fix rather than that something went wrong. */
            $this->error('  ' . $result['reason']);

            return self::FAILURE;
        }

        $this->info('  Sent — ' . $result['tables'] . ' '
                    . Str::plural('table', $result['tables'])
                    . ' to ' . count($result['to']) . ' '
                    . Str::plural('recipient', count($result['to']))
                    . (count($result['cc']) ? ', ' . count($result['cc']) . ' copied' : ''));

        return self::SUCCESS;
    }
}
