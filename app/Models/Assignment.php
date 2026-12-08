<?php

namespace App\Models;

use App\Services\TableExport;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Work given out: so many inspections of one category, by a date, by
 * named officers.
 *
 * Progress is counted rather than recorded. Nothing marks an inspection
 * as belonging to an assignment — the inspections that satisfy it are
 * ordinary records, counted by category, officer and date. An officer
 * who inspects a petrol station during the period of their petrol
 * assignment has advanced it by doing their job, not by also telling
 * the platform they did.
 *
 * That is why one officer may not hold two assignments of the same
 * category over the same period: a single inspection would count toward
 * both, and neither figure would mean anything.
 *
 * An assignment may be passed down a share at a time. Thirty stations
 * to three Directors is ten each, owned separately; a Director's ten may
 * go to the inspectors of their district, whole or in parts. Work done
 * on a share counts toward the share above it, so a Director whose
 * inspectors finish their ten has finished their ten.
 *
 * Work given to a team is the team's, not so many each. One member's
 * visit advances the target for all of them, and every one of them is
 * credited with what they achieve together - the target is not divided
 * between them and no member is measured against a part of it. And a
 * visit belongs to everyone who conducted it rather than to whichever
 * account happened to record it: they went together and they sign one
 * report between them. See doneFor(), doneBy() and sealedFor().
 */
class Assignment extends Model
{
    use HasFactory, SoftDeletes;

    public const ACTIVE    = 'active';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';

    /** Holders work one shared target between them. */
    public const TEAM = 'team';

    /** Each holder owns an equal share and answers for it alone. */
    public const INDIVIDUAL = 'individual';

    protected $fillable = [
        'parent_id',
        'type_code',
        'quantity',
        'sharing',
        'starts_on',
        'due_on',
        'instructions',
        'assigned_by',
        'acted_by',
        'assigned_at',
        'district_id',
        'sectors',
        'status',
    ];

    protected function casts(): array
    {
        return [
            /* A plain 'date' cast does not truncate the time of day on
               the way back to the database - only on the way out, as a
               Carbon object - so a stored value kept its "00:00:00" and
               a whereBetween bound on the bare date it was given came
               out lexicographically smaller than it, on SQLite's text
               comparison. A real DATE column hides this on MySQL; the
               explicit format makes what is actually stored match what
               a date boundary is compared against on either. */
            'starts_on'   => 'date:Y-m-d',
            'due_on'      => 'date:Y-m-d',
            'assigned_at' => 'datetime',
            'sectors'     => 'array',
        ];
    }

    /* ==============================================================
       Relations
       ============================================================== */

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'assignment_members')
                    ->withTimestamps();
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * The officer who actually placed this, where that was not the
     * holder whose share it came out of - a stand-in passing on the
     * share of a Director who is away. Null otherwise, which is the
     * ordinary case; see the migration for why the two are separate
     * columns.
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /**
     * The districts this assignment was explicitly given more than
     * one of. Empty for an assignment that only ever had the single
     * district() above - almost every one given out before this
     * existed, and any given to one district since.
     */
    public function districts(): BelongsToMany
    {
        return $this->belongsToMany(District::class, 'assignment_districts')
                    ->withTimestamps();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** Shares carved out of this one and passed further down. */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * Where this assignment actually names a place - every district it
     * was given across, the single one on district_id, or nowhere at
     * all if it was never given one. "Area" rather than "district"
     * because this is read for display, where district() alone would
     * silently drop every district beyond the first.
     */
    public function areaLabel(): string
    {
        $districts = $this->districts->pluck('name');

        if ($districts->isEmpty() && $this->district) {
            $districts = collect([$this->district->name]);
        }

        $sectors = collect($this->sectors ?? []);

        if ($districts->isEmpty() && $sectors->isEmpty()) {
            return '—';
        }

        return collect([$districts->implode(', '), $sectors->implode(', ')])
            ->filter()->implode(' · ');
    }

    /**
     * Narrow a query of inspections to the districts and sectors this
     * assignment actually names, if it names any - asked wherever work
     * is matched to this assignment, so area targeting cannot drift
     * between progress, marks and the work plan. An assignment naming
     * neither is left exactly as it has always been: matched by type,
     * officer and date alone.
     */
    public function narrowToArea($query)
    {
        $districtNames = $this->districts->pluck('name')->all();

        if ($districtNames) {
            $query->whereHas('entity', fn ($e) => $e->whereIn('district', $districtNames));
        }

        if (! empty($this->sectors)) {
            $query->whereHas('entity', fn ($e) => $e->whereIn('sector', $this->sectors));
        }

        return $query;
    }

    /* ==============================================================
       Shares
       ============================================================== */

    /**
     * Whose share this officer is working when they open this
     * assignment - their own, or that of somebody they are standing in
     * for.
     *
     * Every per-holder figure below takes a user id and means "this
     * holder's share of it". For a holder reading their own assignment
     * that is simply themselves. For an officer covering an absent
     * Director it has to be the Director: the ten petrol stations are
     * the district's work, placed against the Director's share, and
     * answered for by whoever holds that office today. Asking these
     * figures about the stand-in instead would find a share of nothing
     * - they are not a member - and the page would show a holder with
     * no holding.
     *
     * Null where the officer neither holds this nor stands in for
     * anybody who does, which is what the pass-on guard refuses on.
     */
    public function holderIdFor(User $user): ?int
    {
        if ($this->members->contains('id', $user->id)) {
            return $user->id;
        }

        $absent = $user->standingInFor();

        return $absent && $this->members->contains('id', $absent->id)
            ? $absent->id
            : null;
    }

    /**
     * Whether this officer may change or cancel this assignment.
     *
     * The officer who gave it, for as long as they are the one who gave
     * it. Also the stand-in who placed it on an absent holder's behalf,
     * who would otherwise be unable to correct a date on work they had
     * just given out; and, while the handover runs, the stand-in of the
     * officer whose share it came out of, because the office answers
     * for what was given in its name whichever of them pressed the
     * button.
     */
    public function mayBeManagedBy(User $user): bool
    {
        if ($this->assigned_by === $user->id || $this->acted_by === $user->id) {
            return true;
        }

        $absent = $user->standingInFor();

        return $absent !== null && $this->assigned_by === $absent->id;
    }

    /**
     * What one holder owns of this assignment.
     *
     * Where holders work as a team the target is theirs together, so
     * each one's share is the whole of it. Where they hold it
     * individually it divides by however many there are — thirty to
     * three Directors is ten each. An uneven split is two assignments,
     * not one: the officer giving out the work says so plainly rather
     * than the platform guessing at a remainder.
     */
    public function shareEach(): int
    {
        if ($this->sharing === self::TEAM) {
            return $this->quantity;
        }

        $count = max(1, $this->members->count());

        return (int) ceil($this->quantity / $count);
    }

    /**
     * Of one holder's share, how much they have already passed on.
     *
     * A Director with ten who has given four to one team and three to
     * another has seven out and three still their own to do.
     */
    public function delegatedBy(int $userId): int
    {
        return (int) $this->children()
            ->where('assigned_by', $userId)
            ->where('status', '!=', self::CANCELLED)
            ->sum('quantity');
    }

    /** What a holder has left to give out of their own share. */
    public function undelegatedBy(int $userId): int
    {
        return max(0, $this->shareEach() - $this->delegatedBy($userId));
    }

    /**
     * What a holder may still pass on: their share, less the part of it
     * that is actually finished.
     *
     * Not what they have yet to carve out. A share handed to an
     * inspector is not work settled - it is work someone has been asked
     * to do, and until it is sealed the officer who answers for it still
     * has a job to place. An inspector falls ill, is moved to another
     * district, or simply does not get to it; a second one has to be
     * given the same stations, and a Director who had already passed the
     * whole share down once could not do it. Worse, a share of one - what
     * an assignment given with no target of its own comes to - could be
     * passed on exactly once and then never again for the rest of its
     * period.
     *
     * So the ceiling is the work outstanding, and it closes on its own:
     * once the share is sealed there is nothing left to place, and
     * mayPassOn() says no. Passing the same stations to two inspectors
     * does not count them twice either - a target is judged on sealed
     * visits, and clashesFor() still keeps one inspector from holding two
     * assignments of a kind over one period.
     */
    public function passableBy(int $userId): int
    {
        return max(0, $this->shareEach() - $this->sealedFor($userId));
    }

    /**
     * Whether this officer may pass a share of this on today.
     *
     * Three things can stop them, and nothing else: the assignment is no
     * longer active, its period has run out, or their share is met. Read
     * both by the guard on the form and by the button that leads to it,
     * so the button is shown exactly when the form will accept it.
     */
    public function mayPassOn(int $userId): bool
    {
        return $this->status === self::ACTIVE
            && ! $this->outOfTime()
            && $this->passableBy($userId) > 0;
    }

    /**
     * Whether the period this assignment covers has run out.
     *
     * The due date is a day the work may still be done on, so time is up
     * the day after it - isOverdue() asks the same question of a target
     * that was missed, this one of a period that is simply over.
     */
    public function outOfTime(): bool
    {
        return now()->startOfDay()->greaterThan($this->due_on);
    }

    /** The hour on the due date by which the day's work has to be in. */
    public const DEADLINE_HOUR = 18;

    /**
     * The moment the due date closes - six in the evening, Kigali time.
     *
     * A due date used to run to midnight, which is nobody's working
     * day: a report handed over at two minutes to twelve scored exactly
     * what one handed over at noon scored, and the desk it was handed to
     * had been shut for six hours either way. The day ends at 18:00, the
     * hour the unit closes.
     *
     * Built on the city's clock and returned as UTC, because UTC is what
     * the timestamps compared against it are stored in - config/app.php
     * is still UTC, and TableExport::ZONE holds the one statement of
     * which clock Kigali reads.
     *
     * Read by App\Services\InspectorMarks. isOverdue() and outOfTime()
     * are left on the calendar day on purpose: they ask whether a
     * quantity of work was delivered within the period, which is a
     * question about days rather than about the hour of one.
     */
    public function deadlineAt(): Carbon
    {
        return $this->due_on->copy()
            ->setTimezone(TableExport::ZONE)
            ->setTime(self::DEADLINE_HOUR, 0)
            ->utc();
    }

    /* ==============================================================
       Progress
       ============================================================== */

    /**
     * Inspections a given officer has carried out toward this
     * assignment themselves, within its period.
     *
     * Carried out, not typed in. Two officers who visit a site together
     * sign one report between them and only one of them saves it; both
     * were there, and the one who did not press Save was being credited
     * with nothing. Who conducted an inspection is
     * Inspection::scopeForOfficer(), the same definition the listings,
     * the dashboards and the signature rules all read.
     */
    public function doneBy(int $userId): int
    {
        $officer = $this->officer($userId);

        if (! $officer) {
            return 0;
        }

        return $this->narrowToArea(
            Inspection::where('type_code', $this->type_code)
                ->where('status', 'completed')
                ->forOfficer($officer)
                ->whereBetween('inspection_date', [$this->starts_on, $this->due_on])
        )->count();
    }

    /**
     * What has been done toward one holder's share — their own
     * inspections, plus everything done on the shares they passed down.
     *
     * A Director who gave their ten to inspectors and did none
     * themselves has still met their ten when those inspectors finish.
     * The work was theirs to see done, not theirs to do personally.
     *
     * Where the work is held as a team there is no "their own" to
     * answer with: the target is the team's, to meet between them, and
     * every member is credited with the whole of what they achieve
     * together rather than with the part they personally recorded. One
     * member's visit advances the target for all of them. progressFor()
     * and sealedFor() have always split this way; this did not, so a
     * team of two where one typed the records in read as that one
     * officer doing all of it and the other doing none.
     */
    public function doneFor(int $userId): int
    {
        if ($this->sharing === self::TEAM) {
            return $this->done();
        }

        $own = $this->doneBy($userId);

        $delegated = $this->children()
            ->where('assigned_by', $userId)
            ->where('status', '!=', self::CANCELLED)
            ->get()
            ->sum(fn ($child) => $child->done());

        return $own + $delegated;
    }

    /**
     * The officer a per-holder figure is being asked about.
     *
     * Taken from the members already loaded where it is one of them,
     * which is every case these two are asked in - the holder's own
     * dashboard, and the row per member on the assignment page - rather
     * than fetching the same account again for each figure on the page.
     */
    private function officer(int $userId): ?User
    {
        return $this->members->firstWhere('id', $userId) ?? User::find($userId);
    }

    /**
     * What has been done toward the whole assignment.
     *
     * For a team, that is what the team has done between them. For
     * individually-held work it is every holder's progress added
     * together, since each is working their own share of the same job.
     */
    public function done(): int
    {
        if ($this->sharing === self::TEAM) {
            $own = $this->narrowToArea(
                Inspection::where('type_code', $this->type_code)
                    ->where('status', 'completed')
                    ->forAnyOfficer($this->members)
                    ->whereBetween('inspection_date', [$this->starts_on, $this->due_on])
            )->count();

            $delegated = $this->children()
                ->where('status', '!=', self::CANCELLED)
                ->get()
                ->sum(fn ($child) => $child->done());

            return $own + $delegated;
        }

        return (int) $this->members->sum(fn ($m) => $this->doneFor($m->id));
    }

    /**
     * How far along the whole assignment is.
     *
     * Where holders work as a team every one of them is credited with
     * this same figure: eight of ten is eighty per cent for each of
     * them, not eighty divided among them. They worked it together.
     */
    public function progress(): float
    {
        if ($this->quantity < 1) {
            return 0.0;
        }

        return round(100 * min($this->done(), $this->quantity) / $this->quantity, 1);
    }

    /**
     * How far along one holder is against their own share.
     *
     * For a team this is the team's figure, the same for everyone on
     * it. For individually-held work it is that officer's own share and
     * whatever was done on it, theirs alone.
     */
    public function progressFor(int $userId): float
    {
        if ($this->sharing === self::TEAM) {
            return $this->progress();
        }

        $share = $this->shareEach();

        if ($share < 1) {
            return 0.0;
        }

        return round(100 * min($this->doneFor($userId), $share) / $share, 1);
    }

    /**
     * How many of the matched visits have gone all the way to a sealed
     * report - the only count a target is actually judged against.
     * "Completed" alone is not finished: nothing is settled until the
     * Director has signed it, the same rule workStatus() reads the
     * work plan by.
     *
     * Counts the shares passed further down as well, the way done()
     * does: a Director whose inspectors sealed their ten has met their
     * ten. See planStanding(), where both are worked out together.
     */
    public function sealedCount(): int
    {
        return $this->planStanding()['sealed'];
    }

    /**
     * Of one holder's share, how much has been sealed.
     *
     * sealedCount() answers for the whole assignment, which is the
     * figure the assignment itself is judged by. This answers the
     * question an officer's own dashboard asks instead - "how much of
     * what I hold is finished" - and it splits exactly the way
     * progressFor() splits, because the two have to agree:
     *
     *  - held as a team, the target is theirs together and every one of
     *    them is credited with the whole of it. Eight sealed of ten is
     *    eight for each of them, not eight divided among them.
     *  - held individually, each officer owns their own share and
     *    answers for it alone, so only their own sealed work counts -
     *    plus whatever was sealed on the shares they passed down, the
     *    way doneFor() already counts those. A Director whose
     *    inspectors sealed their ten has sealed their ten.
     *
     * Sealed and not merely completed, for the reason stated on
     * sealedCount(): nothing is settled until the Director has signed.
     */
    public function sealedFor(int $userId): int
    {
        if ($this->sharing === self::TEAM) {
            return $this->planStanding()['sealed'];
        }

        $officer = $this->officer($userId);

        if (! $officer) {
            return 0;
        }

        $own = $this->narrowToArea(
            Inspection::where('type_code', $this->type_code)
                ->where('status', 'completed')
                ->forOfficer($officer)
                ->whereBetween('inspection_date', [$this->starts_on, $this->due_on])
        )
            ->with(['documents' => fn ($q) => $q->where('type', 'report')])
            ->get()
            ->filter(fn (Inspection $i) => self::stageOf($i) === self::WORK_SEALED)
            ->count();

        $delegated = $this->children()
            ->where('assigned_by', $userId)
            ->where('status', '!=', self::CANCELLED)
            ->get()
            ->sum(fn ($child) => $child->sealedCount());

        return $own + $delegated;
    }

    public function isMet(): bool
    {
        return $this->sealedCount() >= $this->quantity;
    }

    public function isOverdue(): bool
    {
        return $this->status === self::ACTIVE
            && $this->due_on->isPast()
            && ! $this->isMet();
    }

    public function daysLeft(): int
    {
        return (int) now()->startOfDay()->diffInDays($this->due_on, false);
    }

    /** ['8 of 10', 'weak'] — a short verdict and a tone for it. */
    public function standing(): array
    {
        if ($this->status === self::CANCELLED) {
            return ['Cancelled', 'muted'];
        }

        if ($this->isMet()) {
            return ['Met', 'good'];
        }

        if ($this->isOverdue()) {
            return ['Overdue', 'poor'];
        }

        return [$this->done() . ' of ' . $this->quantity, 'weak'];
    }

    /* ==============================================================
       Where this stands today - the Work Plan's own question
       ============================================================== */

    public const WORK_PENDING   = 'pending';
    public const WORK_COMPLETED = 'completed';
    public const WORK_SUBMITTED = 'submitted';
    public const WORK_SEALED    = 'sealed';

    /** How far along the stage furthest behind, 1 for pending, 4 for sealed. */
    private const STAGE_ORDER = [
        self::WORK_PENDING   => 1,
        self::WORK_COMPLETED => 2,
        self::WORK_SUBMITTED => 3,
        self::WORK_SEALED    => 4,
    ];

    /**
     * Every inspection that counts toward this assignment, whatever
     * stage it has reached - the same officers, type, date window and
     * area narrowToArea() already asks for progress, asked here
     * without requiring "completed" so a visit still in draft is seen
     * too, rather than looking like nothing has started at all.
     *
     * "The same officers" is the team each visit was conducted by, not
     * the account that recorded it - see doneBy(). A visit a colleague
     * saved on the team's behalf is the assignment's work either way,
     * and reading it by the recorder alone left a task that was done
     * and sealed sitting at pending.
     */
    public function matchedInspections()
    {
        return $this->narrowToArea(
            Inspection::where('type_code', $this->type_code)
                ->forAnyOfficer($this->members)
                ->whereBetween('inspection_date', [$this->starts_on, $this->due_on])
        )
            ->with(['entity', 'documents' => fn ($q) => $q->where('type', 'report')])
            ->get();
    }

    /**
     * Where one matched inspection stands: a report sealed, a report
     * every team member has signed and only the Director has not,
     * an inspection finished with nothing signed yet, or nothing
     * recorded at all.
     */
    public static function stageOf(Inspection $inspection): string
    {
        if ($inspection->status !== 'completed') {
            return self::WORK_PENDING;
        }

        $report = $inspection->documents->firstWhere('type', 'report');

        if (! $report) {
            return self::WORK_COMPLETED;
        }

        if ($report->sealed_at) {
            return self::WORK_SEALED;
        }

        if ($report->signatureProgress()['awaiting'] === 0) {
            return self::WORK_SUBMITTED;
        }

        return self::WORK_COMPLETED;
    }

    /**
     * The one status shown for the whole assignment: the earliest
     * stage any of its matched work has reached, since the work plan
     * is not finished until every piece of it is - the same way a
     * report is not sealed until every signature is on it.
     *
     * Pending where nothing has been recorded yet, whether or not the
     * due date has passed - that is what isOverdue() is for, asked
     * alongside this rather than folded into it.
     */
    public function workStatus(): string
    {
        return $this->planStanding()['status'];
    }

    /**
     * Where this assignment stands, read in a single pass: the stage
     * furthest behind, how many of its visits are sealed, and how many
     * have been recorded at all.
     *
     * Asked for by the Work Plan, which wants all three of a row at
     * once and would otherwise go back for the matched visits three
     * times over - once for the status, once for the sealed count and
     * once to see whether anything had been recorded - for every task
     * in a quarter. workStatus() and sealedCount() are the same answer
     * read one field at a time, so they are stated in terms of this
     * rather than beside it.
     *
     * The shares passed further down are counted in, which is what
     * done() and doneFor() have always done and what this did not: a
     * Director who gave their whole ten to inspectors records no visit
     * personally, so read on its own visits alone their task sat at
     * "pending, 0 sealed" however much of it those inspectors had
     * finished and sealed. The work was theirs to see done, not theirs
     * to do, and the figure has to say so.
     */
    public function planStanding(): array
    {
        $visits = $this->matchedInspections();

        /* toBase(): mapping an Eloquent collection keeps it one, and
           merging plain stage strings into an Eloquent collection has
           it ask each of them for a model key. */
        $stages = $visits->map(fn ($i) => self::stageOf($i))->toBase();

        $ownSealed = $stages->filter(fn ($s) => $s === self::WORK_SEALED)->count();

        $sealed   = $ownSealed;
        $recorded = $visits->count();

        foreach ($this->children->where('status', '!=', self::CANCELLED) as $child) {
            $below = $child->planStanding();

            /* A share with nothing recorded against it yet is a piece of
               this assignment that has not started, and counts as one -
               otherwise a Director who gave out two shares and saw the
               first sealed read as sealed overall while the second had
               not been begun. */
            $stages = $stages->merge(
                $below['stages']->isEmpty() ? [self::WORK_PENDING] : $below['stages']
            );

            $sealed   += $below['sealed'];
            $recorded += $below['recorded'];
        }

        return [
            'status'   => $stages->isEmpty()
                ? self::WORK_PENDING
                : $stages->sortBy(fn ($s) => self::STAGE_ORDER[$s])->first(),
            'sealed'   => $sealed,
            'recorded' => $recorded,

            /* The same two figures counting only this assignment's own
               visits, for a reader adding up a list that already has
               the shares on it as rows of their own - see the note on
               counting once in WorkPlanController. */
            'ownSealed'   => $ownSealed,
            'ownRecorded' => $visits->count(),

            'stages'   => $stages,
            'visits'   => $visits,
        ];
    }

    /* ==============================================================
       Scopes and guards
       ============================================================== */

    public function scopeActive($query)
    {
        return $query->where('status', self::ACTIVE);
    }

    public function scopeFor($query, int $userId)
    {
        return $query->whereHas('members', fn ($q) => $q->where('users.id', $userId));
    }

    /**
     * Whether this officer already holds an assignment of this category
     * over a period that overlaps the one proposed.
     *
     * One inspection cannot honestly count toward two targets, so the
     * platform does not let two exist to count it toward. This holds
     * however the second assignment arises — passed down from above, or
     * given directly.
     */
    public static function clashesFor(int $userId, string $typeCode, $startsOn, $dueOn, ?int $ignoreId = null): bool
    {
        return self::overlapping($startsOn, $dueOn)
            ->where('type_code', $typeCode)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->whereHas('members', fn ($q) => $q->where('users.id', $userId))
            ->exists();
    }

    /**
     * Whether this officer already holds an assignment of a different
     * category over a period that overlaps the one proposed.
     *
     * A day is one activity, not two competing for it - an inspector
     * sent to a petrol station cannot be sent to a building on the
     * same day as well, whichever was given first.
     */
    public static function otherActivityClashFor(int $userId, string $typeCode, $startsOn, $dueOn, ?int $ignoreId = null): bool
    {
        return self::overlapping($startsOn, $dueOn)
            ->where('type_code', '!=', $typeCode)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->whereHas('members', fn ($q) => $q->where('users.id', $userId))
            ->exists();
    }

    /**
     * When each of these officers is already spoken for.
     *
     * clashesFor() and otherActivityClashFor() answer "is this one
     * officer free on these dates" after the dates have been chosen, and
     * refuse the form if not. This answers it for a whole list at once
     * and before the fact, so the officer giving out work is offered the
     * people who are actually free on the day rather than finding out at
     * the bottom of the form that two of them were not.
     *
     * Only the windows - which officer, which category, which dates.
     * Whether a window actually bars an officer is the same two rules as
     * ever and is applied where it is asked: a clash of category bars
     * anybody, a clash of any activity at all bars only those who do the
     * visit themselves. See AssignmentController::diaryFor().
     *
     * @param  iterable<int>  $userIds
     * @return array<int, list<array{from: string, to: string, type: string}>>
     */
    public static function busyWindowsFor($userIds, ?int $ignoreId = null): array
    {
        $ids = collect($userIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $windows = [];

        static::query()
            ->where('status', self::ACTIVE)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->whereHas('members', fn ($q) => $q->whereIn('users.id', $ids))
            ->with(['members' => fn ($q) => $q->whereIn('users.id', $ids)])
            ->orderBy('starts_on')
            ->get(['id', 'type_code', 'starts_on', 'due_on'])
            ->each(function (self $assignment) use (&$windows) {
                foreach ($assignment->members as $member) {
                    $windows[$member->id][] = [
                        'from' => $assignment->starts_on->toDateString(),
                        'to'   => $assignment->due_on->toDateString(),
                        'type' => $assignment->type_code,
                    ];
                }
            });

        return $windows;
    }

    /** Every active assignment whose own period overlaps the one given. */
    private static function overlapping($startsOn, $dueOn)
    {
        return static::query()
            ->where('status', self::ACTIVE)
            ->where(fn ($q) => $q
                ->whereBetween('starts_on', [$startsOn, $dueOn])
                ->orWhereBetween('due_on', [$startsOn, $dueOn])
                ->orWhere(fn ($inner) => $inner
                    ->where('starts_on', '<=', $startsOn)
                    ->where('due_on', '>=', $dueOn)));
    }
}