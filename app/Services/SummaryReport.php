<?php

namespace App\Services;

use App\Mail\SummaryReportTransmitted;
use App\Models\ReportSchedule;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * The Summary, as a PDF in somebody's inbox.
 *
 * The Summary panel answers the unit's own sheet on screen — a card per
 * activity, then one table per inspection type read through its own named
 * findings. The offices above the unit do not open it. They are handed
 * figures at a Monday meeting, and until now somebody had to open the
 * dashboard, narrow it, export a PDF and attach it to a mail by hand
 * every week.
 *
 * So the same sheet is built server-side and sent: weekly, and on demand
 * from the panel's own Transmit button.
 *
 * What is sent is built from the register, not from the screen
 * -------------------------------------------------------------
 * The panel's Export posts the rows up from the browser, deliberately —
 * what leaves is what the reader had narrowed it to, and a fresh query
 * would not know what that was. See DashboardController::exportPane().
 *
 * This is the other case and takes the other decision. A weekly send has
 * no reader and no screen to read off, and a report going out under the
 * City's name to an office that will quote it may not carry figures that
 * arrived from a browser. So the tables are asked of TypeSummary here,
 * the same service the panel itself draws from, under a scope stated in
 * this file. The on-demand send takes the reader's scope — the district,
 * the activity, the dates — but recounts every figure under it rather
 * than trusting what was on screen.
 *
 * Who it goes to, in two halves
 * -----------------------------
 * The offices the City addresses it to are config/reports.php's: roles
 * there, holders resolved here. Nothing is sent at all where the
 * addressed office has nobody in it - a report mailed into the dark is
 * worse than one that was not sent, because nothing says it failed.
 *
 * On top of those, addresses an officer adds: a consultant on a project,
 * a committee sitting this quarter, a colleague covering a desk. They are
 * additions and never substitutions, so the named offices are written to
 * whatever anybody types, and they are kept on App\Models\ReportSchedule
 * rather than in config because they change month to month. An address
 * typed into that screen is a mail address and nothing more: it holds no
 * permission, reaches no screen, and receives a PDF.
 *
 * And the mail carries a link back to the Summary under the very scope it
 * was built from, so a figure in the attachment can be opened and worked
 * from rather than only read. That is the difference between a report and
 * a statement: the reader can check it.
 */
class SummaryReport
{
    public function __construct(
        private TypeSummary $summary,
        private TableExport $export,
    ) {
    }

    /* ==============================================================
       The period a send covers
       ============================================================== */

    /**
     * The hour after which today's figures are in.
     *
     * A send at 18:00 is a send at the end of the working day, and the
     * day it goes out is a day it can speak for. A send at 08:00 is a
     * send before anybody has been anywhere, and the last day it can
     * speak for is yesterday. One number decides which of the two a
     * given run is, and both windows below read it.
     */
    private const CLOSE_OF_DAY = 17;

    /**
     * The week that has just ended, as the scope keys the dashboard
     * narrows by.
     *
     * Seven days ending on the last day the send can speak for, rather
     * than a fixed Monday-to-Sunday. The difference is the whole reason
     * the weekly send can be moved to a Friday evening at all: a
     * calendar week would have a Friday 18:00 send report the week that
     * closed the Sunday before, which is five days of work the reader
     * did and the report does not mention. This way every day is
     * reported exactly once, whichever day the schedule falls on, and
     * the figures are current to the hour the mail goes out.
     *
     *   Friday  18:00  →  Saturday to Friday, this week
     *   Monday  08:00  →  Monday to Sunday, the week just closed
     *
     * The second of those is what this method has always returned, and
     * still does: at 08:00 the last day it can speak for is yesterday,
     * Sunday, and seven days back from a Sunday is a Monday.
     *
     * On Kigali's clock and not the application's — the platform reckons
     * in UTC, and a report sent at eight on Monday morning in Kigali is
     * still Sunday evening in UTC. Taking the week off the UTC clock
     * would hand the City Manager a window that ends two hours before
     * the week did.
     *
     * Returns the dates as plain strings because that is what every
     * reader of a scope here takes: InspectionStats, OscRegister and
     * TypeSummary all read 'from' and 'to' as days.
     *
     * @return array{from: string, to: string, label: string}
     */
    public static function lastWeek(?Carbon $asOf = null): array
    {
        $now = self::nowInKigali($asOf);

        $to   = $now->hour >= self::CLOSE_OF_DAY ? $now->copy() : $now->copy()->subDay();
        $from = $to->copy()->subDays(6);

        return [
            'from'  => $from->toDateString(),
            'to'    => $to->toDateString(),
            'label' => $from->format('j M Y') . ' to ' . $to->format('j M Y'),
        ];
    }

    /**
     * The month the monthly send reports on.
     *
     * The month now ending where the send is going out at the end of its
     * last day — which is what the schedule arranges — and otherwise the
     * month that has closed. The same rule as the week above: a period
     * ends on the day the mail goes out, and a send before the close of
     * day cannot speak for the day it is sent on, which on the first of
     * the month means it cannot speak for that month at all.
     *
     *   31 December 18:00  →  December, the month just finishing
     *   5 January  10:00   →  December, the month that closed
     *   31 December 09:00  →  November, because December is not over
     *
     * Labelled by name rather than as two dates. "December 2026" is what
     * a monthly report is called in the meeting it is read at, and a
     * calendar month needs no window spelled out to be understood.
     *
     * @return array{from: string, to: string, label: string}
     */
    public static function lastMonth(?Carbon $asOf = null): array
    {
        $now = self::nowInKigali($asOf);

        $month = ($now->day === $now->copy()->endOfMonth()->day && $now->hour >= self::CLOSE_OF_DAY)
            ? $now->copy()
            : $now->copy()->startOfMonth()->subDay();   // into the month before

        return [
            'from'  => $month->copy()->startOfMonth()->toDateString(),
            'to'    => $month->copy()->endOfMonth()->toDateString(),
            'label' => $month->format('F Y'),
        ];
    }

    /** Now, on the clock every period here is reckoned on. */
    private static function nowInKigali(?Carbon $asOf = null): Carbon
    {
        return ($asOf ? $asOf->copy() : Carbon::now())
            ->setTimezone((string) config('reports.summary.zone', 'Africa/Kigali'));
    }

    /* ==============================================================
       Sending
       ============================================================== */

    /**
     * Build the sheet under one scope and send it.
     *
     * @param  array<string, mixed>  $filters  the dashboard's own scope keys
     * @param  string  $scopeLine  what the figures were read under, printed
     *                             on the file and said in the mail
     * @param  User|null  $by  who pressed Transmit, where somebody did;
     *                         null for the weekly send, which nobody did
     * @param  list<string>  $extraTo  addresses added on top of the offices
     * @param  list<string>  $extraCc
     * @param  string  $record  which schedule row this send is noted
     *                          against — the week's by default, which is
     *                          also where a send by hand is noted
     *
     * @return array{sent: bool, to: list<string>, cc: list<string>,
     *               tables: int, reason: ?string}
     */
    public function send(
        array $filters,
        string $periodLabel,
        string $scopeLine,
        ?User $by = null,
        array $extraTo = [],
        array $extraCc = [],
        string $record = ReportSchedule::SUMMARY,
    ): array {
        $to = $this->addresses((array) config('reports.summary.to', []), $extraTo);
        $cc = $this->addresses((array) config('reports.summary.cc', []), $extraCc);

        /* Addressed to nobody is not sent. Said back to the caller in
           words it can show a reader or print in a console, rather than
           thrown: a Transmit button that reports "no City Manager account
           has an email address" is actionable, and an exception is not. */
        if (! $to) {
            return [
                'sent'   => false,
                'to'     => [],
                'cc'     => [],
                'tables' => 0,
                'reason' => 'No active account holding '
                          . $this->roleWords((array) config('reports.summary.to', []))
                          . ' has an email address, and no address was added, '
                          . 'so there is nobody to send this to.',
            ];
        }

        $tables = $this->summary->tables($filters);

        /* Nothing inspected in the window is a finding of its own and is
           still sent — an office that hears nothing cannot tell a quiet
           week from a mail that failed. The tables simply read zero, and
           the mail says as much in so many words. */
        $pdf = $this->export->buildSections(
            'pdf',
            'Inspection Summary',
            $scopeLine,
            $this->sections($tables),
        );

        /* Copies dropped where they are also addressed: a reader on both
           lists would otherwise get the report twice, and a City Manager
           who also holds one of the copied roles - or whom somebody typed
           into the "also copy to" box - is still one person. */
        $addressed = array_map('strtolower', $to);

        $cc = array_values(array_filter(
            $cc,
            fn (string $a) => ! in_array(strtolower($a), $addressed, true)
        ));

        $mail = new SummaryReportTransmitted(
            periodLabel: $periodLabel,
            scopeLine:   $scopeLine,
            tables:      $this->figuresFor($tables),
            sentBy:      $by?->name,
            pdf:         $pdf,
            fileName:    $this->fileName($periodLabel),
            summaryUrl:  self::summaryUrl($filters),
        );

        Mail::to($to)->cc($cc)->send($mail);

        /* What went out, noted against the schedule this send belongs to,
           so the panel can say whether the period's has already gone
           before somebody sends a second copy of it. The month's send
           notes itself on the month's row; everything else, a send by
           hand included, is noted on the week's. */
        ReportSchedule::for($record)->recordSend($to, $by);

        return [
            'sent'   => true,
            'to'     => $to,
            'cc'     => $cc,
            'tables' => count($tables),
            'reason' => null,
        ];
    }

    /**
     * The link the mail carries back to the Summary.
     *
     * The executive dashboard under the very scope the attachment was
     * built from, with the Summary panel already open - see the ?open=
     * handling in dashboard/partials/full-view-script. A reader who
     * follows it lands on the same figures, live, and can open any of them
     * down to the inspections behind it.
     *
     * Absolute, because it is read in a mail client, and built from
     * APP_URL - which is the only thing that knows this platform's public
     * address from inside a scheduled command, where there is no request
     * to infer it from.
     *
     * 'period' => 'custom' rides along for the same reason the panel's own
     * filter row carries it: executiveScope() reads the two dates as a
     * range of their own only when it is told to, and without it a link
     * carrying from/to would be read as a named period and land on a
     * different window from the one in the attachment.
     *
     * Whoever follows it still has to sign in, and still sees only what
     * their own account may see. The link carries a scope, not an
     * entitlement - an address typed into the copy box does not become a
     * reader of the dashboard by being sent a link to it.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function summaryUrl(array $filters): string
    {
        $carry = array_filter([
            'district' => $filters['district'] ?? null,
            'sector'   => $filters['sector'] ?? null,
            'cell'     => $filters['cell'] ?? null,
            'from'     => $filters['from'] ?? null,
            'to'       => $filters['to'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        if (isset($carry['from']) || isset($carry['to'])) {
            $carry['period'] = 'custom';
        }

        return route('dashboard', $carry + ['open' => 'summary'], absolute: true);
    }

    /* ==============================================================
       Who
       ============================================================== */

    /**
     * Every active account holding one of these roles, with an address
     * to send to.
     *
     * Deactivated accounts are skipped: an officer who has left the
     * City still holds their role rows until somebody tidies them, and
     * a report of the city's inspections is not something to post to a
     * former address. An account with no email is skipped for the
     * obvious reason, and counted as nobody — which is what makes the
     * empty-To refusal above fire rather than Laravel throwing on an
     * empty recipient list.
     *
     * @param  list<string>  $roles
     * @return Collection<int, User>
     */
    public function holders(array $roles): Collection
    {
        $roles = array_values(array_filter(array_map('strval', $roles)));

        if (! $roles) {
            return collect();
        }

        return User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', $roles))
            ->where('is_active', true)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('name')
            ->get()
            ->unique('email')
            ->values();
    }

    /**
     * Every address the report goes to on one list: the offices the City
     * named, then whatever was added.
     *
     * Addresses and not accounts, because half of them are not accounts.
     * The named offices come first so the To line reads as the City's own
     * addressing with additions after it, and the whole list is
     * de-duplicated case-insensitively - an officer who types in an
     * address the role already resolved to has not asked for two copies.
     *
     * @param  list<string>  $roles
     * @param  list<string>  $extra
     * @return list<string>
     */
    public function addresses(array $roles, array $extra = []): array
    {
        return ReportSchedule::clean(array_merge(
            $this->holders($roles)->pluck('email')->all(),
            ReportSchedule::clean($extra),
        ));
    }

    /** "the City Manager role", or "any of the A, B roles". */
    private function roleWords(array $roles): string
    {
        $roles = array_values(array_filter(array_map('strval', $roles)));

        return match (count($roles)) {
            0       => 'the addressed role',
            1       => 'the ' . $roles[0] . ' role',
            default => 'any of the ' . implode(', ', $roles) . ' roles',
        };
    }

    /* ==============================================================
       The sheet, as a file
       ============================================================== */

    /**
     * TypeSummary's tables in the shape the writers take.
     *
     * One section per table, each with its own column titles, because
     * no two of them share a set — see TableExport::buildSections().
     * The tone travels with the cell so the file carries the same green
     * and red the screen does.
     *
     * The place column is written as a plain cell and the figures as
     * numbers with thousands separators, exactly as the panel prints
     * them: the PDF the City Manager reads and the panel the unit reads
     * are meant to be one document, and a figure formatted two ways in
     * two places invites somebody to ask which is right.
     *
     * @param  list<array<string, mixed>>  $tables
     * @return list<array{heading: string, cols: list<string>, rows: list<list<array>>}>
     */
    private function sections(array $tables): array
    {
        return collect($tables)->map(fn (array $table) => [
            'heading' => $table['label'] . ' — ' . number_format($table['total']) . ' '
                       . \Illuminate\Support\Str::plural('inspection', $table['total']),
            'cols'    => array_merge(
                [$table['levelLabel']],
                collect($table['columns'])->pluck('label')->map(fn ($l) => (string) $l)->all(),
            ),
            'rows'    => collect($table['rows'])->map(fn (array $row) => array_merge(
                [$this->cell($row['label'], null)],
                collect($row['figures'])
                    ->map(fn (array $fig) => $this->cell(
                        number_format($fig['count']),
                        /* A zero carries no colour. "0" in green reads
                           as a good figure, and on the Non Comply
                           column it is; on Comply it is the opposite,
                           and the file has no way to say which. The
                           screen has the same rule - see .sum-nil. */
                        $fig['count'] ? ($fig['tone'] ?? null) : null,
                    ))
                    ->all(),
            ))->all(),
        ])->all();
    }

    /**
     * One cell, as the three writers understand one: a list of lines,
     * each with a tone or none.
     *
     * A tone the platform does not have is dropped rather than written
     * into a document — the same rule DashboardController::exportCell()
     * applies to a posted cell, kept here because a column declared with
     * a tone of its own invention would otherwise reach TCPDF.
     *
     * @return array{lines: list<array{text: string, tone: ?string, kind: string}>}
     */
    private function cell(string $text, ?string $tone): array
    {
        return ['lines' => [[
            'text' => $text,
            'tone' => $tone !== null && isset(TableExport::TONES[$tone]) ? $tone : null,
            'kind' => 'item',
        ]]];
    }

    /**
     * The headline figure of each table, for the mail's own body.
     *
     * The mail carries the attachment and a few totals, not the sheet:
     * an inbox is not where a summary is read, and a mail that reprints
     * eleven columns of it gives a reader no reason to open the file
     * that says which places they fell in.
     *
     * @param  list<array<string, mixed>>  $tables
     * @return list<array{label: string, total: int}>
     */
    private function figuresFor(array $tables): array
    {
        return collect($tables)
            ->map(fn (array $t) => ['label' => $t['label'], 'total' => (int) $t['total']])
            ->all();
    }

    /** What the attachment is called in the inbox it lands in. */
    private function fileName(string $periodLabel): string
    {
        $stem = \Illuminate\Support\Str::slug('inspection summary ' . $periodLabel);

        return ($stem ?: 'inspection-summary') . '.pdf';
    }
}
