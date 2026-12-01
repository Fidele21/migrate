<?php

namespace App\Services;

use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\OscAction;
use App\Models\OscPermit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use App\Support\BuildingCategory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the One Stop Center portal reads.
 *
 * Every figure, chart, list and parcel file on the portal is answered
 * here, so the dashboard's tiles and the lists they open cannot disagree
 * about what they counted - which is the fault the executive dashboard
 * was built with and spent a release having taken out of it.
 *
 * Three facts make up the whole of it:
 *
 *   PERMITS       what the Center gave out, from its own register
 *   DESK REVIEWS  what the Inspection Unit made of the files afterwards
 *   ISSUES        what is outstanding on a parcel - a confirmed fine not
 *                 yet settled, a removal ordered, a fault on the record
 *
 * The three meet on the UPI and nowhere else, which is why the portal is
 * searched by UPI and why every list here carries one.
 *
 * On how a decision is matched. inspections.decision holds a JSON array
 * in a varchar - see the inspection_decision_is_a_set migration - so
 * there is no clean way to ask the database for one code. LIKE is used
 * for 'incompliant' only, where it is safe: no other decision code
 * contains that string. It is deliberately NOT used for 'compliant',
 * which is a substring of 'incompliant' and would match the very rows it
 * was meant to exclude. Compliant reviews are counted as "completed, and
 * not incompliant" instead.
 */
class OscRegister
{
    /** A fine that is real and not yet settled: what the city is owed. */
    public const OWED = [Fine::CONFIRMED, Fine::PART_PAID];

    /**
     * The three things that put a parcel on the issue register, as the
     * filter offers them.
     *
     * The same three issueQuery() looks for, named once so the filter
     * and the query cannot come to mean different things.
     */
    public const ISSUE_KINDS = [
        'fines'    => 'A fine not yet settled',
        'removals' => 'A removal ordered',
        'faults'   => 'A fault on the record',
    ];

    /* ==============================================================
       Narrowing
       ============================================================== */

    /**
     * The filters every screen in the portal accepts, read off the
     * request in one place so each screen narrows by the same words and
     * the links between them can carry the narrowing along.
     */
    public static function filters(Request $request): array
    {
        return [
            'q'        => trim((string) $request->query('q', '')),
            'district' => $request->query('district') ?: null,
            /* Sector and cell narrow inside the district. The cascading
               selects that offer them are the layout's own - they bind
               to the ids 'district', 'sector' and 'cell' inside #fpanel
               and fill each other from config('kigali') - so nothing
               here has to know the city's administrative tree. */
            'sector'   => $request->query('sector') ?: null,
            'cell'     => $request->query('cell') ?: null,
            /* Two dates and nothing else. A named-period dropdown read
               well on a dashboard and answered badly at a counter: the
               office is asked for a window somebody else chose - a
               council meeting, a quarter that is not the fiscal one -
               far more often than for "this month". Either may be given
               alone: a from with no to runs to today, a to with no from
               runs from the beginning of the register. */
            'from'     => self::asDate($request->query('from')),
            'to'       => self::asDate($request->query('to')),
            /* Both facts about the permitted plot, and both now carried
               by the permit as well as by the review - see the
               a_permit_records_the_category_and_the_zoning migration -
               so narrowing by either narrows both halves of the
               dashboard rather than one. */
            'category' => in_array((string) $request->query('category'), BuildingCategory::all(), true)
                ? $request->query('category')
                : null,
            'zoning'   => array_key_exists((string) $request->query('zoning'), OscPermit::zonings())
                ? $request->query('zoning')
                : null,
            'kind'     => array_key_exists((string) $request->query('kind'), OscPermit::kinds())
                ? $request->query('kind')
                : null,
            /* Each meaningful on one screen only - a permit's validity
               on the permit register, a kind of issue on the issue
               register - but read here with the rest, so every screen
               carries the whole narrowing in its links and a reader who
               sets one does not lose it by moving tab.

               'validity' and not 'standing': the review list already
               spends ?standing= on its own four tabs, and two filters
               sharing one key in a query string the tabs carry between
               them would silently narrow each other. */
            'validity' => array_key_exists((string) $request->query('validity'), OscPermit::STANDINGS)
                ? $request->query('validity')
                : null,
            'issue'    => array_key_exists((string) $request->query('issue'), self::ISSUE_KINDS)
                ? $request->query('issue')
                : null,
        ];
    }

    /**
     * A typed date, or null where nothing usable was given.
     *
     * A date input hands back 'YYYY-MM-DD' and an edited address hands
     * back anything at all, so what cannot be read as a date narrows
     * nothing rather than throwing a parse error at somebody who
     * mistyped a bookmark.
     */
    private static function asDate(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The window the two dates ask for, as [from, to].
     *
     * Either end may be open: a from with no to runs to today, a to with
     * no from runs from the beginning of the register. Resolved once
     * rather than per screen, so the permits, the reviews and every
     * figure drawn from both mean the same thing by the same two dates.
     */
    private function window(array $f): array
    {
        $from = $f['from'] ?? null;
        $to   = $f['to']   ?? null;

        if (! $from && ! $to) {
            return [null, null];
        }

        /* Given back to front, they are read as the window the reader
           plainly meant rather than as an empty one. */
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [$from ?: '1900-01-01', $to ?: now()->toDateString()];
    }

    private function permitQuery(array $f): Builder
    {
        return OscPermit::query()
            ->when($f['district'] ?? null, fn ($q, $v) => $q->where('district', $v))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['sector'] ?? null, fn ($q, $v) => $q->where('sector', $v))
            ->when($f['cell'] ?? null, fn ($q, $v) => $q->where('cell', $v))
            ->when($f['category'] ?? null, fn ($q, $v) => $q->where('building_category', $v))
            ->when($f['zoning'] ?? null, fn ($q, $v) => $q->where('zoning', $v))
            ->when($f['validity'] ?? null, fn ($q, $v) => $q->atStanding($v))
            ->tap(function (Builder $q) use ($f) {
                /* The day the permit was given is the date a window
                   means here. */
                [$from, $to] = $this->window($f);
                if ($from) {
                    $q->whereBetween('issued_on', [$from, $to]);
                }
            })
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn (Builder $w) => $w
                ->where('upi', 'like', "%{$v}%")
                ->orWhere('permit_number', 'like', "%{$v}%")
                ->orWhere('application_number', 'like', "%{$v}%")
                ->orWhere('applicant', 'like', "%{$v}%")
                ->orWhere('project', 'like', "%{$v}%")));
    }

    /**
     * Desk reviews, narrowed the same way.
     *
     * A review carries no district of its own that a reader would
     * recognise - inspections.district_id is the officer's district, not
     * the plot's - so the narrowing goes through the premises, exactly
     * as the registry desk's own district filter does.
     *
     * Sealed, or it is not here at all. A desk review the Center can
     * read is one whose report the Director of Inspection has closed;
     * until then the finding is the reviewer's working draft, it can
     * still change, and the Center has nothing it can act on - a permit
     * withheld on the strength of a draft that is then signed the other
     * way is the Center answering for a decision the Unit never made.
     *
     * This sits at the root of every desk review figure in the portal
     * rather than on the list that shows them, so the dashboard's
     * tiles, its charts, the review list and the parcel page all count
     * the same reviews. A portal where the tile says eleven and the
     * list it opens shows nine is the whole class of defect this
     * service exists to prevent.
     *
     * The seal is asked of the documents rather than of the latest one
     * - Inspection::hasSealedReport() reads report(), the newest row -
     * so a review that was sealed and then had a further report started
     * on it stays visible. That is the right way round: what was sealed
     * was sealed, and the Center was already entitled to read it.
     */
    private function reviewQuery(array $f): Builder
    {
        return Inspection::query()
            ->where('type_code', 'desk_review')
            ->whereHas('documents', fn ($d) => $d
                ->where('type', 'report')
                ->whereNotNull('sealed_at'))
            ->when($f['district'] ?? null, fn ($q, $v) => $q->whereHas(
                'entity', fn ($e) => $e->where('district', $v)
            ))
            ->when($f['sector'] ?? null, fn ($q, $v) => $q->whereHas(
                'entity', fn ($e) => $e->where('sector', $v)
            ))
            ->when($f['cell'] ?? null, fn ($q, $v) => $q->whereHas(
                'entity', fn ($e) => $e->where('cell', $v)
            ))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('stage', $v))
            /* The category the reviewer recorded on the review itself. */
            ->when($f['category'] ?? null, fn ($q, $v) => $q->where('building_category', $v))
            /* Zoning belongs to the plot, not to the review, and a
               premises may span more than one - so a review counts if
               any of its premises' zonings is the one asked for. See
               entity_zonings. */
            ->when($f['zoning'] ?? null, fn ($q, $v) => $q->whereHas(
                'entity', fn ($e) => $e
                    ->where('zoning', $v)
                    ->orWhereHas('zonings', fn ($z) => $z->where('code', $v))
            ))
            ->tap(function (Builder $q) use ($f) {
                /* The day the review was carried out. */
                [$from, $to] = $this->window($f);
                if ($from) {
                    $q->whereBetween('inspection_date', [$from, $to]);
                }
            })
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn (Builder $w) => $w
                ->where('permit_number', 'like', "%{$v}%")
                ->orWhere('application_number', 'like', "%{$v}%")
                ->orWhere('case_reference', 'like', "%{$v}%")
                ->orWhereHas('entity', fn ($e) => $e
                    ->where('upi', 'like', "%{$v}%")
                    ->orWhere('name', 'like', "%{$v}%")
                    ->orWhere('owner', 'like', "%{$v}%"))));
    }

    /** Completed reviews that found the submission wanting. */
    private function incompliant(array $f): Builder
    {
        return $this->reviewQuery($f)
            ->where('status', Inspection::COMPLETED)
            ->where('decision', 'like', '%' . Inspection::DECISION_INCOMPLIANT . '%');
    }

    /* ==============================================================
       The dashboard
       ============================================================== */

    /**
     * The six figures the portal opens on.
     *
     * Each is a question the Center is asked rather than a number that
     * happened to be available: how much have we given out, how much of
     * it has been read, how much of it failed, how much of that is still
     * on our desk, how many parcels are carrying something, and what is
     * about to run out.
     */
    public function figures(array $f): array
    {
        return [
            'permits'      => $this->permitQuery($f)->count(),
            'reviewed'     => $this->reviewQuery($f)->where('status', Inspection::COMPLETED)->count(),
            'incompliant'  => $this->incompliant($f)->count(),
            'owed'         => $this->reportsOwedQuery($f)->count(),
            'issues'       => $this->issueQuery($f)->count(),
            'expiring'     => $this->permitQuery($f)
                                  ->whereNotNull('expires_on')
                                  ->whereBetween('expires_on', [now()->toDateString(), now()->addDays(30)->toDateString()])
                                  ->count(),
        ];
    }

    /**
     * Permits given out, by kind of application.
     *
     * Zero-filled from the config list, so the seven kinds always read
     * in the same order and a kind with nothing in it reads as nought
     * rather than vanishing - a chart whose bars move about between
     * weeks cannot be compared with last week's.
     */
    public function permitsByKind(array $f): Collection
    {
        $counts = $this->permitQuery($f)
            ->selectRaw('kind, COUNT(*) AS n')
            ->groupBy('kind')
            ->pluck('n', 'kind');

        return collect(OscPermit::kinds())->map(fn ($label, $kind) => [
            'kind'  => $kind,
            'label' => $label,
            'n'     => (int) ($counts[$kind] ?? 0),
        ])->values();
    }

    /**
     * What the reviews decided: compliant, or incompliant.
     *
     * Two states, where there were three. The third was "still in
     * draft", and it went when the portal stopped presenting unsealed
     * reviews at all - see reviewQuery(). A review the Center can read
     * is a review somebody has signed off, so it has decided one way or
     * the other and there is no third slice to draw.
     */
    public function outcomeMix(array $f): array
    {
        /* Counted through the same definitions the review list's own
           tabs are counted by - see standingQuery(). The chart and the
           tab under it giving different totals for one word is the whole
           class of defect this service exists to prevent. */
        return [
            'compliant'   => $this->standingQuery($f, 'clear')->count(),
            'incompliant' => $this->incompliant($f)->count(),
        ];
    }

    /**
     * How long the oldest unanswered file has been waiting, in whole
     * days, or null where nothing is waiting.
     *
     * One figure rather than the list it came from. A dashboard that
     * prints six rows of a worklist is a worklist with a chart above
     * it; what the office needs at a glance is whether anything has
     * been sitting too long, and the number alone says that.
     */
    public function oldestOwed(array $f): ?int
    {
        $waiting = $this->reportsOwedQuery($f)->min('inspection_date');

        return $waiting
            ? (int) Carbon::parse($waiting)->startOfDay()->diffInDays(now()->startOfDay())
            : null;
    }

    /**
     * Twelve months of permits given out against reviews recorded.
     *
     * The two series on one axis is the point: a month where the Center
     * issued thirty permits and the Unit read four of them is the thing
     * this portal exists to make visible, and neither series says it
     * alone.
     */
    public function monthlyTrend(array $f): array
    {
        $start  = now()->startOfMonth()->subMonths(11);
        $months = collect(range(0, 11))->map(fn ($i) => $start->copy()->addMonths($i));

        $permits = $this->permitQuery($f)
            ->where('issued_on', '>=', $start->toDateString())
            ->get(['issued_on'])
            ->groupBy(fn ($p) => $p->issued_on->format('Y-m'))
            ->map->count();

        $reviews = $this->reviewQuery($f)
            ->where('status', Inspection::COMPLETED)
            ->where('inspection_date', '>=', $start->toDateString())
            ->get(['inspection_date'])
            ->groupBy(fn ($i) => $i->inspection_date->format('Y-m'))
            ->map->count();

        return [
            'labels'  => $months->map(fn ($m) => $m->format('M y'))->all(),
            'permits' => $months->map(fn ($m) => (int) ($permits[$m->format('Y-m')] ?? 0))->all(),
            'reviews' => $months->map(fn ($m) => (int) ($reviews[$m->format('Y-m')] ?? 0))->all(),
        ];
    }

    /**
     * Parcels carrying something, by district, with what is owed on them.
     *
     * Drawn as bars on the portal rather than as a map: the question
     * behind it is which district's files need working through, and a
     * ranked list answers that in one glance where a map needs reading.
     */
    public function issuesByDistrict(array $f): Collection
    {
        return $this->issueQuery($f)
            ->selectRaw('entities.district, COUNT(*) AS n')
            ->groupBy('entities.district')
            ->orderByDesc('n')
            ->pluck('n', 'district')
            ->map(fn ($n, $d) => ['district' => $d ?: 'Not recorded', 'n' => (int) $n])
            ->values();
    }

    /**
     * The parcels this dashboard is about, as points on a map.
     *
     * Two kinds and no more: a parcel carrying something, and a parcel
     * the Center has permitted that is carrying nothing. The first is
     * what the office chases and the second is what it has given out,
     * and seeing them on the same ground is the one question a bar
     * chart by district can only answer three bars' worth of - a
     * district is a quarter of the city, and "where" at that grain
     * tells nobody which way to drive.
     *
     * Coordinates come from the premises register and from nowhere
     * else. A permit is filed against a parcel rather than a point, so
     * a permit whose parcel this platform has never surveyed simply has
     * no pin - which is honest, and visible, rather than a marker
     * dropped at the centre of a district.
     *
     * Capped, because a map is read at a glance and ten thousand
     * overlapping pins is a coloured rectangle. The cap is reported
     * alongside so the panel can say it is showing part of the set.
     */
    public function mapPoints(array $f, int $limit = 400): array
    {
        $withCoordinates = fn ($q) => $q
            ->whereNotNull('entities.latitude')
            ->whereNotNull('entities.longitude');

        /* The parcels carrying something. These matter most, so they
           are taken first and the cap bites on the permitted ones. */
        $issues = $withCoordinates($this->issueQuery($f))
            ->with('upis')
            ->limit($limit)
            ->get(['entities.id', 'entities.name', 'entities.owner', 'entities.upi',
                   'entities.district', 'entities.sector',
                   'entities.latitude', 'entities.longitude']);

        $room = max(0, $limit - $issues->count());

        /* Everything the Center has permitted, minus what is already
           pinned as an issue - a parcel is one pin, and the heavier of
           the two meanings wins. */
        $permitted = $room === 0 ? collect() : $withCoordinates(
                Entity::query()
                    ->whereKeyNot($issues->pluck('id')->all() ?: [0])
                    ->whereIn('entities.upi', $this->permitQuery($f)->select('upi'))
            )
            ->with('upis')
            ->limit($room)
            ->get(['entities.id', 'entities.name', 'entities.owner', 'entities.upi',
                   'entities.district', 'entities.sector',
                   'entities.latitude', 'entities.longitude']);

        $point = fn (Entity $e, string $kind) => [
            'upi'      => $e->upiList()[0] ?? $e->upi,
            'name'     => $e->fullName(),
            'owner'    => $e->owner,
            'where'    => collect([$e->sector, $e->district])->filter()->join(', '),
            'lat'      => (float) $e->latitude,
            'lng'      => (float) $e->longitude,
            'kind'     => $kind,
        ];

        $points = $issues->map(fn (Entity $e) => $point($e, 'issue'))
            ->merge($permitted->map(fn (Entity $e) => $point($e, 'permit')))
            ->values();

        return [
            'points'  => $points,
            /* What the map cannot show, said rather than left to be
               discovered: parcels with no coordinates on the register,
               and anything past the cap. */
            'plotted' => $points->count(),
            'issues'  => $this->issueQuery($f)->count(),
            'capped'  => $points->count() >= $limit,
        ];
    }

    /* ==============================================================
       The three lists
       ============================================================== */

    public function permits(array $f, int $perPage = 25)
    {
        return $this->permitQuery($f)
            ->with(['entity', 'loader'])
            ->orderByDesc('issued_on')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Desk review status, as the Center reads it.
     *
     * Each row carries the review, the parcel it was about, what it
     * decided, and whether this office has answered it - the last being
     * the column the Center actually works from, and the one nothing in
     * the platform could show before.
     */
    public function deskReviews(array $f, ?string $standing = null, int $perPage = 25)
    {
        $reviews = $this->standingQuery($f, $standing)
            /* The parcel, and the zonings it spans. No inspector: the
               reviewer is not named on this screen - see the note at
               the head of osc/reviews.blade.php - so loading the user
               behind every row would be a join for a column that is
               not drawn. */
            ->with(['entity.upis', 'entity.zonings'])
            ->withCount('oscActions')
            ->orderByDesc('inspection_date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        /* One query for the whole page's permits and one for its closing
           actions, rather than two per row. A page of twenty-five was
           fifty round trips otherwise, which is how a list like this
           becomes the slowest screen in an application. */
        $this->attachPermits($reviews->getCollection());
        $this->attachStandings($reviews->getCollection());

        return $reviews;
    }

    /**
     * The same list, whole, for the spreadsheet.
     *
     * Not paged, because a sheet the Center takes into a meeting is the
     * list they were looking at and not the twenty-five rows that
     * happened to be on screen. Everything else is identical to
     * deskReviews() - the same narrowing, the same standing, the same
     * order - so a row in the file and a row on the screen say the same
     * thing about the same review.
     */
    public function deskReviewRows(array $f, ?string $standing = null): Collection
    {
        $rows = $this->standingQuery($f, $standing)
            ->with(['entity.upis', 'entity.zonings'])
            ->withCount('oscActions')
            ->orderByDesc('inspection_date')
            ->orderByDesc('id')
            ->get();

        $this->attachPermits($rows);
        $this->attachStandings($rows);

        return $rows;
    }

    /**
     * The three states a review can be in, as the Center reads them.
     *
     * Asked of the database rather than worked out per row, so the strip
     * above the list can count each state over the whole register and
     * the list can be narrowed to one of them and still be paged. The
     * definitions live here once; attachStandings() labels a row with
     * the same three words.
     *
     * Three and not four. "In draft" was the fourth, and it is gone
     * because an unsealed review no longer reaches this portal at all -
     * see reviewQuery(). Nothing is lost by its going: a tab counting
     * the reviews the Center cannot read was a tab that could only ever
     * be empty.
     *
     * The words are the Center's own, and they are the words on the
     * list's Status column rather than a second vocabulary beside it:
     *
     *   COMPLIANT    the submission met the requirements
     *   PENDING      found incompliant, this office has reported what it
     *                did, and the Unit has still to review it again
     *   INCOMPLIANT  found incompliant with nothing on record that
     *                closes it. This is the office's own worklist, and
     *                the only state the list offers a Report button on
     */
    public const STANDINGS = [
        'clear'    => 'Compliant',
        'answered' => 'Pending',
        'owed'     => 'Incompliant',
    ];

    public function standingQuery(array $f, ?string $standing): Builder
    {
        return match ($standing) {
            'owed'     => $this->reportsOwedQuery($f),
            'answered' => $this->incompliant($f)
                               ->whereHas('oscActions', fn ($q) => $q->where('resolved', true)),
            /* Completed and not incompliant. Asked this way round
               deliberately: 'compliant' is a substring of 'incompliant',
               so a LIKE for it would match the rows it must exclude. */
            'clear'    => $this->reviewQuery($f)
                               ->where('status', Inspection::COMPLETED)
                               ->where('decision', 'not like', '%' . Inspection::DECISION_INCOMPLIANT . '%'),
            default    => $this->reviewQuery($f),
        };
    }

    public function standingCounts(array $f): Collection
    {
        return collect(self::STANDINGS)
            ->map(fn ($label, $standing) => $this->standingQuery($f, $standing)->count());
    }

    /**
     * The reviews this office still owes an answer on.
     *
     * Incompliant, and with no action recorded against them that the
     * officer marked as closing the matter. An action that merely
     * reports progress - the applicant was told, corrections are
     * expected - leaves the review on this list, which is correct: it is
     * not finished until somebody says it is.
     */
    public function reportsOwedQuery(array $f): Builder
    {
        return $this->incompliant($f)
            ->whereDoesntHave('oscActions', fn ($q) => $q->where('resolved', true));
    }

    public function reportsOwed(array $f, int $limit = 8): Collection
    {
        $rows = $this->reportsOwedQuery($f)
            ->with(['entity', 'inspector'])
            ->withCount('oscActions')
            ->orderBy('inspection_date')
            ->limit($limit)
            ->get();

        $this->attachPermits($rows);

        return $rows;
    }

    /**
     * Premises carrying an issue: a confirmed fine not yet settled, a
     * removal ordered, or a fault on the record.
     *
     * Those three and nothing else. A severe decision on a report is
     * deliberately not a fourth - every one of them results in a fine, a
     * removal or a recorded fault, so counting it as well would list the
     * same parcel twice for one event and overstate the register.
     */
    public function issueQuery(array $f): Builder
    {
        /* No period here, deliberately, and the dashboard says so on the
           panel that draws from it. An issue is a state a parcel is in
           now - a fine still unsettled, a removal still unexecuted, a
           fault still on the record - not an event with a date, and
           narrowing it by one would answer a different question in the
           same words. */
        return Entity::query()
            ->when($f['district'] ?? null, fn ($q, $v) => $q->where('entities.district', $v))
            ->when($f['sector'] ?? null, fn ($q, $v) => $q->where('entities.sector', $v))
            ->when($f['cell'] ?? null, fn ($q, $v) => $q->where('entities.cell', $v))
            /* Zoning is the plot's own, so it applies here. A building
               category is not - it belongs to what was built and to the
               review of it, and entities carry none. */
            ->when($f['zoning'] ?? null, fn ($q, $v) => $q->where(fn (Builder $w) => $w
                ->where('entities.zoning', $v)
                ->orWhereHas('zonings', fn ($z) => $z->where('code', $v))))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn (Builder $w) => $w
                ->where('entities.upi', 'like', "%{$v}%")
                ->orWhere('entities.name', 'like', "%{$v}%")
                ->orWhere('entities.owner', 'like', "%{$v}%")
                ->orWhereHas('upis', fn ($u) => $u->where('upi', 'like', "%{$v}%"))))
            /* Narrowed to one kind of issue where the reader asked for
               one, and to any of the three otherwise. */
            ->when($f['issue'] ?? null, fn ($q, $v) => match ($v) {
                'fines'    => $q->whereHas('fines', fn ($x) => $x->whereIn('status', self::OWED)),
                'removals' => $q->whereHas('fines', fn ($x) => $x->where('removal_ordered', true)),
                'faults'   => $q->whereHas('inspections.faults'),
                default    => $q,
            }, fn ($q) => $q
                ->where(fn (Builder $w) => $w
                    ->whereHas('fines', fn ($x) => $x->whereIn('status', self::OWED))
                    ->orWhereHas('fines', fn ($x) => $x->where('removal_ordered', true))
                    ->orWhereHas('inspections.faults')));
    }

    public function issues(array $f, int $perPage = 25)
    {
        $rows = $this->issueQuery($f)
            ->withCount([
                'fines as owed_count'    => fn ($q) => $q->whereIn('status', self::OWED),
                'fines as removal_count' => fn ($q) => $q->where('removal_ordered', true),
            ])
            ->withSum(['fines as owed_amount' => fn ($q) => $q->whereIn('status', self::OWED)], 'amount')
            ->withSum(['fines as paid_amount' => fn ($q) => $q->whereIn('status', self::OWED)], 'amount_paid')
            ->with(['upis'])
            ->orderByDesc('owed_count')
            ->orderByDesc('removal_count')
            ->orderBy('entities.name')
            ->paginate($perPage)
            ->withQueryString();

        $faults = $this->faultCounts($rows->getCollection()->pluck('id'));

        foreach ($rows as $row) {
            $row->faultCount  = (int) ($faults[$row->id] ?? 0);
            $row->owedBalance = max(0, (float) $row->owed_amount - (float) $row->paid_amount);
        }

        return $rows;
    }

    /**
     * Faults recorded against each of the given premises, in one query.
     *
     * Not a fifth conditional aggregate on the list above: a fault hangs
     * off an inspection rather than off the premises, so counting it
     * there would mean a has-many-through aggregate beside four others.
     * One grouped lookup for the whole page instead of one per row -
     * what this list is read for is the parcels worth chasing, and
     * twenty-five extra round trips to draw them is how that stops
     * being worth opening.
     */
    private function faultCounts(Collection $entityIds): Collection
    {
        if ($entityIds->isEmpty()) {
            return collect();
        }

        return \App\Models\InspectionFault::query()
            ->join('inspections', 'inspections.id', '=', 'inspection_faults.inspection_id')
            ->whereIn('inspections.entity_id', $entityIds)
            /* An inspection that was withdrawn takes its faults with it:
               they are findings of a visit that is no longer on the
               record, and the register must not chase a premises for
               one. */
            ->whereNull('inspections.deleted_at')
            ->selectRaw('inspections.entity_id AS entity_id, COUNT(*) AS n')
            ->groupBy('inspections.entity_id')
            ->pluck('n', 'entity_id');
    }

    /* ==============================================================
       One parcel, whole
       ============================================================== */

    /**
     * Everything the platform knows about one UPI.
     *
     * This is the portal's answer to its own search box, and the reason
     * the search box is the first thing on every screen: an officer at
     * the counter has a parcel number in front of them and needs the
     * permit, the review of it, what is owed and what has been done
     * about it - on one page, without knowing which of four screens any
     * of it lives on.
     */
    public function upiFile(string $upi): array
    {
        $upi = trim($upi);

        $premises = Entity::onParcel($upi);

        $permits = OscPermit::onParcel($upi)
            ->with(['entity', 'loader'])
            ->orderByDesc('issued_on')
            ->get();

        $ids = $premises->pluck('id');

        $inspections = Inspection::query()
            ->whereIn('entity_id', $ids)
            /* A desk review only once its report is sealed, the same
               rule the rest of the portal reads them by - see
               reviewQuery(). Written here as well rather than drawn
               from there because this query is not only desk reviews:
               a site visit is a different instrument, answered by what
               the officer saw rather than by a signed-off reading of a
               file, and the parcel page has always shown those as they
               stand. The parcel page is the one screen where a review
               and a visit sit in the same list, so the condition has to
               name which of the two it applies to. */
            ->where(fn (Builder $q) => $q
                ->where('type_code', '!=', 'desk_review')
                ->orWhereHas('documents', fn ($d) => $d
                    ->where('type', 'report')
                    ->whereNotNull('sealed_at')))
            ->with(['entity', 'inspector', 'faults.fault'])
            ->withCount('oscActions')
            ->orderByDesc('inspection_date')
            ->get();

        $this->attachPermits($inspections->where('type_code', 'desk_review'));

        /* document and inspection.documents are both loaded because
           Fine::letter() reads whichever of the two the fine actually
           hangs off - a fine raised here carries its letter directly,
           one loaded from the paper register finds it through the
           inspection. Loaded, so the parcel page can print a reference
           per row without a query per row. */
        $fines = Fine::query()
            ->whereIn('entity_id', $ids)
            ->with(['entity', 'document', 'inspection.documents'])
            ->orderByDesc('created_at')
            ->get();

        $actions = OscAction::query()
            ->where(fn (Builder $q) => $q
                ->where('upi', $upi)
                ->orWhereIn('inspection_id', $inspections->pluck('id')))
            ->with(['actor', 'inspection.entity', 'permit'])
            ->orderByDesc('acted_on')
            ->orderByDesc('id')
            ->get();

        $reviews = $inspections->where('type_code', 'desk_review')->values();

        return [
            'upi'         => $upi,
            'premises'    => $premises,
            'permits'     => $permits,
            'reviews'     => $reviews,
            'inspections' => $inspections->where('type_code', '!=', 'desk_review')->values(),
            'fines'       => $fines,
            'faults'      => $inspections->flatMap->faults,
            'actions'     => $actions,
            'owed'        => $fines->whereIn('status', self::OWED)->sum(fn (Fine $x) => $x->outstanding()),
            'removals'    => $fines->where('removal_ordered', true)->count(),
            /* Incompliant reviews with nothing closing them: what this
               office still owes on this parcel, said on the parcel's own
               page so it is not something a reader has to work out. */
            'owedReports' => $reviews->filter(fn (Inspection $i) => $i->status === Inspection::COMPLETED
                && $i->hasDecision(Inspection::DECISION_INCOMPLIANT)
                && ! $i->oscActions()->where('resolved', true)->exists())->values(),
        ];
    }

    /**
     * Whichever UPIs the typed term could mean.
     *
     * A whole UPI goes straight to that parcel's page. Anything else -
     * half a parcel number, an owner, a permit number, a premises name -
     * comes back as candidates, because sending a reader to a parcel the
     * platform guessed at is how the wrong plot gets acted on.
     */
    public function candidates(string $term, int $limit = 25): Collection
    {
        $term = trim($term);

        if ($term === '') {
            return collect();
        }

        $like = "%{$term}%";

        $fromPermits = OscPermit::query()
            ->where(fn (Builder $q) => $q
                ->where('upi', 'like', $like)
                ->orWhere('permit_number', 'like', $like)
                ->orWhere('application_number', 'like', $like)
                ->orWhere('applicant', 'like', $like))
            ->limit($limit)
            ->pluck('upi');

        $fromPremises = Entity::query()
            ->where(fn (Builder $q) => $q
                ->where('upi', 'like', $like)
                ->orWhere('name', 'like', $like)
                ->orWhere('owner', 'like', $like)
                ->orWhere('telephone', 'like', $like)
                ->orWhereHas('upis', fn ($u) => $u->where('upi', 'like', $like)))
            ->with('upis')
            ->limit($limit)
            ->get()
            ->flatMap->upiList();

        return $fromPermits->merge($fromPremises)
            ->filter()
            ->unique()
            ->sort()
            ->take($limit)
            ->values();
    }

    /**
     * The candidates, with enough on each row to choose between them.
     *
     * A column of parcel numbers is not a choice anybody can make: two
     * UPIs differing in the last digit tell a reader nothing about which
     * plot they meant. So each row carries what stands there, who owns
     * it, and how many permits this office has given for it.
     *
     * Two queries for the whole list rather than two per row - the
     * premises on all the parcels at once, and the permits on all of
     * them at once.
     */
    public function describeCandidates(Collection $upis): Collection
    {
        if ($upis->isEmpty()) {
            return collect();
        }

        $premises = Entity::whereHas('upis', fn ($q) => $q->whereIn('upi', $upis))
            ->with('upis')
            ->orderBy('name')
            ->get();

        $permits = OscPermit::whereIn('upi', $upis)
            ->get(['upi', 'permit_number'])
            ->groupBy('upi');

        return $upis->map(function (string $upi) use ($premises, $permits) {
            $standing = $premises->filter(fn (Entity $e) => in_array($upi, $e->upiList(), true));

            return [
                'upi'      => $upi,
                'premises' => $standing->map->fullName()->take(3)->all(),
                'more'     => max(0, $standing->count() - 3),
                'owner'    => $standing->pluck('owner')->filter()->unique()->take(2)->join(', '),
                'district' => $standing->pluck('district')->filter()->first(),
                'permits'  => ($permits[$upi] ?? collect())->count(),
            ];
        })->values();
    }

    /** The districts the portal's own records actually mention. */
    public function districts(): Collection
    {
        return OscPermit::whereNotNull('district')->distinct()->pluck('district')
            ->merge(Entity::whereNotNull('district')->distinct()->pluck('district'))
            ->filter()->unique()->sort()->values();
    }

    /* ==============================================================
       Stitching
       ============================================================== */

    /**
     * The permit each desk review examined, hung on the review.
     *
     * Two lookups for a whole page: the permit numbers the reviews
     * recorded, and the parcels of the ones that recorded none. Matched
     * on the number first - it is the reviewer's own statement of which
     * permit they read - and on the parcel otherwise.
     */
    private function attachPermits(Collection $reviews): void
    {
        if ($reviews->isEmpty()) {
            return;
        }

        $numbers = $reviews->pluck('permit_number')->filter()->unique();
        $upis    = $reviews->flatMap(fn (Inspection $i) => $i->entity?->upiList() ?? [])
                           ->filter()->unique();

        $byNumber = $numbers->isEmpty() ? collect()
            : OscPermit::whereIn('permit_number', $numbers)->get()->keyBy('permit_number');

        $byUpi = $upis->isEmpty() ? collect()
            : OscPermit::whereIn('upi', $upis)->orderByDesc('issued_on')->get()->groupBy('upi');

        foreach ($reviews as $review) {
            $permit = $byNumber[$review->permit_number] ?? null;

            if (! $permit) {
                foreach ($review->entity?->upiList() ?? [] as $upi) {
                    if ($found = ($byUpi[$upi] ?? collect())->first()) {
                        $permit = $found;
                        break;
                    }
                }
            }

            $review->oscPermit = $permit;
        }
    }

    /**
     * Where each review stands with this office, hung on the review.
     *
     * Three answers, the same three as STANDINGS: compliant and so
     * nothing owed, pending because this office has reported and the
     * Unit has to look again, or incompliant and still unanswered. The
     * list's own Status column reads this rather than working it out per
     * row, which would be a query each.
     *
     * There is no fourth answer for a review still in draft, and there
     * cannot be one here: every row reaching this method came through
     * reviewQuery(), which requires a sealed report, and a report
     * cannot seal on an inspection that has not been completed - see
     * Inspection::sealRefusal().
     */
    private function attachStandings(Collection $reviews): void
    {
        if ($reviews->isEmpty()) {
            return;
        }

        $closed = OscAction::whereIn('inspection_id', $reviews->pluck('id'))
            ->where('resolved', true)
            ->pluck('inspection_id')
            ->unique()
            ->all();

        foreach ($reviews as $review) {
            $review->oscStanding = match (true) {
                ! $review->hasDecision(Inspection::DECISION_INCOMPLIANT) => 'clear',
                in_array($review->id, $closed, true) => 'answered',
                default => 'owed',
            };
        }
    }
}
