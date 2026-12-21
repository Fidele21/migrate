<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * When a report goes out on its own, and who else it reaches.
 *
 * The half of the arrangement an officer may change from the screen. The
 * other half — which offices the City addresses the report to — stays in
 * config/reports.php, where a decision made once belongs. See the
 * the_summary_transmission_is_set_from_the_screen migration for why the
 * line falls there.
 *
 * One row per report. Asked for by name through for(), which creates the
 * row on first use, so nothing anywhere has to check whether it exists —
 * a fresh installation, a database restored from before this table, and
 * a row somebody deleted by hand all behave the same way.
 *
 * Nothing here is cached. It is read once per scheduler tick and once per
 * screen, and a cached schedule is a schedule that goes on sending after
 * somebody turned it off.
 */
class ReportSchedule extends Model
{
    /** The one report there is. */
    public const SUMMARY = 'summary';

    protected $fillable = [
        'report', 'enabled', 'day_of_week', 'time_of_day',
        'extra_to', 'extra_cc', 'updated_by',
        'last_sent_at', 'last_sent_by', 'last_sent_to',
    ];

    protected function casts(): array
    {
        return [
            'enabled'      => 'boolean',
            'day_of_week'  => 'integer',
            'extra_to'     => 'array',
            'extra_cc'     => 'array',
            'last_sent_to' => 'array',
            'last_sent_at' => 'datetime',
        ];
    }

    /** The days, as the screen names them and cron counts them. */
    public const DAYS = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        0 => 'Sunday',
    ];

    /**
     * The schedule for one report, made on first use.
     *
     * Defaults come from config/reports.php, so an installation that has
     * never opened the screen behaves exactly as it did before this table
     * existed.
     */
    public static function for(string $report = self::SUMMARY): self
    {
        return static::firstOrCreate(
            ['report' => $report],
            [
                'enabled'     => (bool) config("reports.{$report}.weekly", true),
                'day_of_week' => self::dayNumber((string) config("reports.{$report}.day", 'monday')),
                'time_of_day' => substr((string) config("reports.{$report}.at", '08:00'), 0, 5),
            ],
        );
    }

    /** A day named in config, as a number. Monday where it cannot be read. */
    public static function dayNumber(string $name): int
    {
        return match (strtolower(trim($name))) {
            'sunday'    => 0,
            'tuesday'   => 2,
            'wednesday' => 3,
            'thursday'  => 4,
            'friday'    => 5,
            'saturday'  => 6,
            default     => 1,
        };
    }

    /** The clock this report is read on — Kigali, never the server's. */
    public static function zone(): string
    {
        return (string) config('reports.summary.zone', 'Africa/Kigali');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function lastSentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_sent_by');
    }

    /* ==============================================================
       When
       ============================================================== */

    /** 'HH:MM', whatever is in the column. */
    public function timeOfDay(): string
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $this->time_of_day)
            ? $this->time_of_day
            : '08:00';
    }

    public function dayName(): string
    {
        return self::DAYS[$this->day_of_week] ?? 'Monday';
    }

    /**
     * The cron expression the scheduler registers this under.
     *
     * Minute, hour, day-of-month, month, day-of-week — the two fields
     * this screen sets and wildcards for the three it does not. Handed
     * to Laravel with ->timezone() beside it, so the hour is read on
     * Kigali's clock and not the server's.
     */
    public function cronExpression(): string
    {
        [$hour, $minute] = explode(':', $this->timeOfDay());

        return sprintf('%d %d * * %d', (int) $minute, (int) $hour, $this->day_of_week);
    }

    /**
     * The next time it is due, on the reader's own clock.
     *
     * Worked out here rather than asked of the scheduler, because the
     * screen wants it whether or not a scheduler is running at all —
     * "next Monday at 08:00" is the answer to "when will this go", and a
     * platform whose cron is not wired up should still be able to say
     * what it would do.
     */
    public function nextRunAt(?Carbon $from = null): Carbon
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->timeOfDay()));

        $at = ($from ? $from->copy() : Carbon::now())
            ->setTimezone(self::zone())
            ->setTime($hour, $minute, 0);

        /* Today if today is the day and the hour has not passed;
           otherwise the next one of that weekday. next() on the day it
           already is would skip a whole week. */
        if ($at->dayOfWeek !== $this->day_of_week || $at->isPast()) {
            $at = $at->next($this->day_of_week)->setTime($hour, $minute, 0);
        }

        return $at;
    }

    /** When it last actually went, on the reader's clock. */
    public function lastSentAtLocal(): ?Carbon
    {
        return $this->last_sent_at?->copy()->setTimezone(self::zone());
    }

    /* ==============================================================
       Who else
       ============================================================== */

    /** @return list<string> */
    public function extraTo(): array
    {
        return self::clean($this->extra_to);
    }

    /** @return list<string> */
    public function extraCc(): array
    {
        return self::clean($this->extra_cc);
    }

    /**
     * A list of addresses, as addresses.
     *
     * Read on the way out as well as validated on the way in: this
     * column is JSON and a row written by an earlier version, a restore,
     * or somebody at a database console is not something to hand to a
     * mail server. Anything that is not a plausible address is dropped
     * rather than carried, and the list is de-duplicated case-insensitively
     * because One@x and one@x are one inbox.
     *
     * @return list<string>
     */
    public static function clean(mixed $addresses): array
    {
        $seen = [];
        $out  = [];

        foreach (is_array($addresses) ? $addresses : [] as $address) {
            if (! is_string($address)) {
                continue;
            }

            $address = trim($address);

            if ($address === '' || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $key = strtolower($address);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[]      = $address;
        }

        return $out;
    }

    /* ==============================================================
       Recording what happened
       ============================================================== */

    /**
     * Note that it went, and to whom.
     *
     * Saved without touching updated_at, which is why withoutTimestamps()
     * is here rather than a plain save(): that column answers "when was
     * this schedule last changed", and a send is not a change to it. A
     * schedule reporting it was edited every Monday morning would make
     * updated_by unreadable - the name beside it would be whoever last
     * edited, against a date nobody edited on.
     *
     * @param  list<string>  $to
     */
    public function recordSend(array $to, ?User $by = null): void
    {
        static::withoutTimestamps(fn () => $this->forceFill([
            'last_sent_at' => now(),
            'last_sent_by' => $by?->id,
            'last_sent_to' => array_values($to),
        ])->saveQuietly());
    }
}
