<?php

namespace App\Services;

use App\Models\Document;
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
 *                 yet settled, or a fault recorded with no letter served
 *
 * The three meet on the UPI and nowhere else, which is why the portal is
 * searched by UPI and why every list here carries one.
 *
 * On how a decision is matched, which is where this file's one real
 * trap lives. inspections.decision holds a JSON array in a varchar -
 * see the inspection_decision_is_a_set migration - so there is no clean
 * way to ask the database for one code, and LIKE does the work. Two
 * facts govern every such query here:
 *
 * 'compliant' is a substring of 'incompliant', so a LIKE for the first
 * matches rows holding the second. It may therefore never stand alone
 * as a test for a compliant finding; where that is wanted it is paired
 * with NOT LIKE '%incompliant%', and where one code is meant on its own
 * it is 'incompliant' that is matched.
 *
 * And a NULL decision satisfies neither a LIKE nor its negation,
 * because in SQL both comparisons yield NULL and the row is dropped
 * from either side. A query meaning "decided nothing" has to say
 * whereNull() as well, in so many words.
 *
 * Both of those were learned the hard way. The review list's states
 * each asked for a completed review with a matched decision while its
 * "All reviews" asked only whether the report was sealed, so on the
 * production register 644 reviews showed as 312 compliant, 0 pending
 * and 152 incompliant - the 180 with a NULL decision in no state at
 * all. What this portal counts is now the decided reviews, and the two
 * states are complements of one string inside that, so they sum to the
 * register by construction:
 *
 *   LIKE '%compliant%'                               decided at all
 *   LIKE '%compliant%' AND NOT LIKE '%incompliant%'  compliant
 *   LIKE '%incompliant%'                             incompliant
 *
 * The reviews that decided nothing are counted on the Inspection Unit's
 * own queue instead - see App\Services\DeskReviewDecisions - which asks
 * for the complement of the first line and does not read this file's
 * gate.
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
     *
     * A fine not yet settled is a debt. It was confirmed, it was served
     * on the owner by letter, and the letter is what the owner brings to
     * the counter.
     *
     * A fault with no letter served is the stage before a debt. The
     * finding stands on the record and the letter stating what is
     * required of the owner has not gone out yet - so there is nothing
     * to chase and nothing to quote at the counter, and an owner asking
     * about their plot is told the matter is in hand rather than being
     * read a finding the Unit has not served on them.
     *
     * An order is neither, and it is the one of the three with no money
     * in it. A removal, a temporary closure or a permanent closure is
     * the Unit's decision on an inspection of any kind - see
     * Inspection::ORDER_DECISIONS - and what it answers at the counter
     * is whether this place may still open and whether what stands here
     * is coming down. Read off the decision on the inspection itself,
     * which is what distinguishes it from the "removal ordered" that
     * used to be a third kind here and was taken out: that one was
     * fines.removal_ordered, a flag on a debt, so every parcel carrying
     * it already answered the first of these. It is still drawn on the
     * row it belongs to, and a parcel whose fine is settled but whose
     * removal was never executed is still off the register on that
     * count. What brings such a parcel back is the Unit having decided
     * the removal on an inspection, which is a finding rather than a
     * flag and survives the fine being paid.
     */
    public const ISSUE_KINDS = [
        'fines'   => 'A fine not yet settled',
        'ongoing' => 'A fault recorded, no letter served yet',
        'orders'  => 'A removal or closure ordered',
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
        return $this->presentable(Inspection::query()->where('type_code', 'desk_review'))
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

    /**
     * What makes a desk review one this portal may present.
     *
     * Two conditions: the Unit has finished with the review, and the
     * Director of Inspection has closed its report. Written here once
     * and applied to every query that reads a desk review - the
     * register's own, and the parcel page's, which is not only desk
     * reviews and so carries it inside an OR.
     *
     *   SEALED     until the report is closed the finding is the
     *              reviewer's working draft and can still be signed the
     *              other way, so the Center has nothing it can act on
     *
     *   COMPLETED  the review itself is finished. Belt and braces -
     *              Inspection::sealRefusal() should already make a
     *              sealed report on an unfinished review impossible -
     *              but the figures below partition on this, so it is
     *              asked rather than assumed
     *
     *   DECIDED    it says whether the submission complies. The LIKE
     *              matches both codes because one contains the other -
     *              see the note at the head of this file
     *
     * That third condition has been in and out of here twice and is in
     * by the Center's own decision. 180 of the production register's 644
     * reviews are completed and sealed with no finding recorded, and the
     * argument for keeping them was that the Center's first question at
     * the counter is "has this file been read" - to which the answer for
     * those 180 is yes.
     *
     * The office's answer is that a reading with no finding is nothing
     * this portal can act on or quote at a counter, and that a register
     * a quarter of which it cannot use is worse than one counting only
     * what it can. So the Center's figures are the decided reviews and
     * nothing else.
     *
     * Which loses none of them. They are on the Inspection Unit's own
     * queue, waiting on the office that can actually answer them: see
     * App\Services\DeskReviewDecisions, which asks for the complement of
     * this condition and does not read this gate. The gap is still
     * counted - it is counted where somebody can close it.
     */
    private function presentable(Builder $q): Builder
    {
        return $q
            ->whereHas('documents', fn ($d) => $d
                ->where('type', 'report')
                ->whereNotNull('sealed_at'))
            ->where('status', Inspection::COMPLETED)
            ->where('decision', 'like', '%' . Inspection::DECISION_COMPLIANT . '%');
    }

    /**
     * Reviews that found the submission wanting.
     *
     * One of the two halves of what presentable() admits, the other
     * being compliantQuery(). Both turn on one string, which is what
     * makes them complements - see the note at the head of this file.
     */
    private function incompliant(array $f): Builder
    {
        return $this->reviewQuery($f)
            ->where('decision', 'like', '%' . Inspection::DECISION_INCOMPLIANT . '%');
    }

    /** It spoke to compliance, and not to that. */
    private function compliantQuery(array $f): Builder
    {
        return $this->reviewQuery($f)
            ->where('decision', 'like', '%' . Inspection::DECISION_COMPLIANT . '%')
            ->where('decision', 'not like', '%' . Inspection::DECISION_INCOMPLIANT . '%');
    }

    /* ==============================================================
       The dashboard
       ============================================================== */

    /**
     * The reviews behind one of the dashboard's own figures.
     *
     * Each tile on the dashboard counts one of these three sets, and
     * each is the very query that counted it - figures()'s 'reviewed'
     * is reviewQuery(), outcomeMix()'s 'compliant' is compliantQuery(),
     * figures()'s 'incompliant' is incompliant(). So a tile and the
     * rows it opens cannot disagree about what they hold: they are not
     * two definitions kept in step, they are one query asked twice.
     *
     * That is the whole reason this exists. The Center's own review
     * list is every incompliant review and never a compliant one - see
     * STANDINGS - so the two figures the executive screen adds have no
     * tab on it to point at, and pointing them at the default tab would
     * open a list that does not add up to the figure above it.
     */
    public function reviewedQuery(array $f, ?string $outcome = null): Builder
    {
        return match ($outcome) {
            'compliant'   => $this->compliantQuery($f),
            'incompliant' => $this->incompliant($f),
            default       => $this->reviewQuery($f),
        };
    }

    /**
     * The same set as bare ids, for a panel that draws its rows through
     * the dashboard's own list.
     *
     * Ids and not models: InspectionStats::listByIds() selects the
     * twenty-odd columns that list needs, with the premises joined, so
     * every panel on the page has the same columns, the same order and
     * the same export - see DashboardController::executiveList().
     */
    public function reviewedIds(array $f, ?string $outcome = null): array
    {
        return $this->reviewedQuery($f, $outcome)
            ->pluck('inspections.id')
            ->all();
    }

    /**
     * The figures the portal opens on.
     *
     * Each is a question the Center is asked rather than a number that
     * happened to be available: how much has failed, how much of that
     * is still on our desk, how much of it this office has cancelled or
     * amended, how many parcels are carrying something, and what permit
     * is about to run out. 'permits' and 'reviewed' are kept here even
     * though the dashboard tiles no longer draw them - the export and
     * older callers still ask the register for both.
     */
    public function figures(array $f): array
    {
        return [
            'permits'      => $this->permitQuery($f)->count(),
            /* Every review the portal may present is a review that has
               been read - presentable() asks for completed already - so
               this is the whole of reviewQuery() and no longer repeats
               the condition. */
            'reviewed'     => $this->reviewQuery($f)->count(),
            'incompliant'  => $this->incompliant($f)->count(),
            'owed'         => $this->reportsOwedQuery($f)->count(),
            'revoked'      => $this->standingQuery($f, 'revoked')->count(),
            'modified'     => $this->standingQuery($f, 'modified')->count(),
            'issues'       => $this->issueQuery($f)->count(),
            'expiring'     => $this->permitQuery($f)
                                  ->whereNotNull('expires_on')
                                  ->whereBetween('expires_on', [now()->toDateString(), now()->addDays(30)->toDateString()])
                                  ->count(),
        ];
    }

    /**
     * What the reviews decided: compliant, or incompliant.
     *
     * Two slices. A third has been here twice - "still in draft", then
     * "decided nothing" - and both are gone for the same reason: the
     * portal counts the reviews it can act on, and a reading with no
     * finding is not one of them. See presentable().
     */
    public function outcomeMix(array $f): array
    {
        /* Counted through the same definitions the review list's own
           tabs are counted by - see standingQuery() - so the ring and
           the tabs it opens cannot give different totals for one word.
           The three sum to the register, which is what lets the ring be
           read as proportions at all. */
        return [
            'compliant'   => $this->compliantQuery($f)->count(),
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
     * The desk reviews this dashboard is about, as points on a map.
     *
     * Desk reviews and nothing else. It plotted two kinds of parcel
     * before - one carrying something, one merely permitted - and the
     * office asked for the reviews instead, which is the better
     * question: the issue register answers "what is outstanding" in a
     * list that can be worked down, and what a map adds is where the
     * Unit's findings are falling. A street of refused files is a thing
     * a reader sees on a map and cannot see in a register.
     *
     * Coloured by the same four states the review list is counted by -
     * see STANDINGS - so a pin and a tab mean the same word:
     *
     *   COMPLIANT    green
     *   INCOMPLIANT  red
     *   PENDING      amber - answered by this office, back with the Unit
     *   NOT DECIDED  grey
     *
     * The fourth is grey rather than absent. The office named three
     * colours and this state is the one they did not name, but it is
     * 180 of the production register's 644: left off the map those
     * parcels would read as having no review at all, which is the one
     * thing they are not. Grey is what the outcome ring already draws
     * them in.
     *
     * One pin per review and not per parcel. A plot can carry several
     * reviews - a new construction permit and an occupation permit on
     * the same ground - and collapsing them would mean choosing which
     * finding the pin stated. They sit on the same coordinates and the
     * popup names which review each one is.
     *
     * Coordinates come from the premises register and from nowhere
     * else, so a review whose parcel this platform has never surveyed
     * simply has no pin - which is honest, and visible, rather than a
     * marker dropped at the centre of a district.
     *
     * Capped, because a map is read at a glance and ten thousand
     * overlapping pins is a coloured rectangle. The cap is reported
     * alongside so the panel can say it is showing part of the set.
     */
    public function mapPoints(array $f, int $limit = 400): array
    {
        /* Incompliant only, by the same rule the review list itself
           reads - see standingQuery(). A compliant review is nothing
           this office has to act on, so it wears no pin here either. */
        $reviews = $this->incompliant($f)
            ->whereHas('entity', fn ($e) => $e
                ->whereNotNull('latitude')
                ->whereNotNull('longitude'))
            ->with(['entity.upis'])
            /* Newest first, so what the cap drops is the oldest reading
               rather than an arbitrary slice. */
            ->orderByDesc('inspection_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        /* The same standing the list labels each row with, worked out
           for the whole page in two queries rather than per pin. */
        $this->attachStandings($reviews);

        $points = $reviews->map(fn (Inspection $r) => [
            'upi'      => $r->entity?->upiList()[0] ?? $r->entity?->upi,
            'name'     => $r->entity?->fullName(),
            'owner'    => $r->entity?->owner,
            'where'    => collect([$r->entity?->sector, $r->entity?->district])->filter()->join(', '),
            'lat'      => (float) $r->entity?->latitude,
            'lng'      => (float) $r->entity?->longitude,
            'kind'     => $r->oscStanding,
            'permit'   => config('construction.desk_review_kinds.' . $r->stage),
            'on'       => ($r->reviewed_on ?? $r->inspection_date)?->format('j M Y'),
        ])->values();

        /* Counted per state so the legend can say how many of each it is
           drawing, which is where the plotted figure lives now - beside
           the control that takes a state off the map. */
        $counts = collect(self::STANDINGS)
            ->map(fn ($label, $standing) => $points->where('kind', $standing)->count());

        return [
            'points'  => $points,
            'counts'  => $counts,
            /* What the map cannot show, said rather than left to be
               discovered: reviews whose parcel carries no coordinates,
               and anything past the cap. */
            'plotted' => $points->count(),
            /* Incompliant, matching what the map actually draws now -
               not every presentable review, or the note below would
               count compliant ones among what "carries no coordinates"
               when nothing is wrong with them at all. */
            'total'   => $this->incompliant($f)->count(),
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
     * The states a review can be in, as the Center reads them.
     *
     * Asked of the database rather than worked out per row, so the strip
     * above the list can count each state over the whole register and
     * the list can be narrowed to one of them and still be paged. The
     * definitions live here once; attachStandings() labels a row with
     * the same words.
     *
     * "In draft" was one of these and is gone: an unsealed review no
     * longer reaches this portal at all, so a tab counting them could
     * only ever have been empty. What took its place is not a rename of
     * it but a different fact about a different set of rows - a review
     * that is finished and signed off and records no finding.
     *
     * The words are the Center's own, and they are the words on the
     * list's Status column rather than a second vocabulary beside it:
     *
     *   PENDING     found incompliant, with nothing on record that
     *               settles it yet. This is the office's own worklist,
     *               and the only state the list offers a Decide button on
     *   REVOKED     found incompliant, and this office has withdrawn the
     *               permit on that finding
     *   MODIFICATION found incompliant, and this office has amended the
     *               permit to fit what was actually found, rather than
     *               withdraw it
     *
     * Compliant reviews are not a fourth state here: they are nothing
     * this office has to act on, and the list that counts these three
     * never admits them at all - see incompliant() and every query this
     * register builds on it. "Not decided" was a state for a release and
     * is gone the same way: a review recording no finding does not reach
     * this portal - see presentable() - so a tab counting it could only
     * ever be empty. Both are on the Unit's own queue instead, which is
     * where somebody can answer them.
     */
    public const STANDINGS = [
        'owed'     => 'Pending',
        'revoked'  => 'Revoked Permit',
        'modified' => 'Modification',
    ];

    /**
     * The states, and they add up to the whole register.
     *
     * That is a property of how they are written and not a happy
     * accident, because it was wrong in exactly this way once. "All
     * reviews" asked only whether the review was sealed, while each
     * state also required a completed review and matched its decision
     * with LIKE - and a NULL decision satisfies neither a LIKE nor its
     * negation. So on the production register 644 reviews showed as 312
     * compliant, 0 pending and 152 incompliant: the 180 with no
     * decision recorded fell into no state at all, and nothing on the
     * screen said so.
     *
     * Now presentable() carries what incompliant() asks, and the states
     * split what that admits rather than narrowing it further:
     *
     *   owed + revoked + modified = every incompliant review
     *
     * That holds because the three are carved out of incompliant() and
     * nowhere else: "owed" is the complement of having a resolved
     * action at all, and "revoked"/"modified" partition what remains by
     * which of the two decisions that action recorded. Add a state here
     * and the sum breaks again unless it is carved out the same way.
     *
     * The default - no standing asked for - is every incompliant review,
     * whichever of the three it is in. Compliant reviews are never one
     * of the options match() can return, which is the one place that
     * keeps them off every tab on this list.
     */
    public function standingQuery(array $f, ?string $standing): Builder
    {
        return match ($standing) {
            'owed'      => $this->reportsOwedQuery($f),
            'revoked'   => $this->resolvedWithAction($f, OscAction::PERMIT_REVOKED),
            'modified'  => $this->resolvedWithAction($f, OscAction::PERMIT_MODIFICATION),
            default     => $this->incompliant($f),
        };
    }

    /**
     * Incompliant reviews this office has settled with one particular
     * decision - see standingQuery(). Carved out of answeredSinceDecision()
     * rather than duplicating its date rule: an action acted on before
     * the review's current decision answers a finding since revised and
     * does not count here either.
     */
    private function resolvedWithAction(array $f, string $action): Builder
    {
        return $this->incompliant($f)->answeredSinceDecision(true, $action);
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
            ->answeredSinceDecision(false);
    }

    public function reportsOwed(array $f, int $limit = 8): Collection
    {
        $rows = $this->reportsOwedQuery($f)
            ->with(['entity'])
            ->withCount('oscActions')
            ->orderBy('inspection_date')
            ->limit($limit)
            ->get();

        $this->attachPermits($rows);

        return $rows;
    }

    /**
     * Premises carrying an issue: a confirmed fine not yet settled, a
     * fault on the record with no letter served, or a removal or closure
     * the Unit has ordered.
     *
     * Those three and nothing else.
     *
     * The third is new, and the note that stood here said the opposite -
     * that a severe decision was deliberately not counted, because every
     * one of them ends in a fine, a removal or a recorded fault, and
     * counting it as well would list the same parcel twice for one
     * event. Neither half of that held up. A closure is ordered on the
     * inspection and need not be accompanied by a fine at all, so a
     * premises the Unit had ordered shut could stand on no part of this
     * register while the Center was being asked at its counter whether
     * that premises might open. And the double-listing does not follow
     * either: this register lists parcels rather than events, and the
     * three conditions are an OR over premises, so a parcel carrying a
     * fine and a closure order is one row on it either way. A third
     * condition changes which parcels are here, never how many times one
     * appears.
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
               one, and to either otherwise. */
            ->when($f['issue'] ?? null, fn ($q, $v) => match ($v) {
                'fines'   => $q->whereHas('fines', fn ($x) => $x->whereIn('status', self::OWED)),
                'ongoing' => $this->withAFaultAndNoLetter($q),
                'orders'  => $this->withAnOrder($q),
                default   => $q,
            }, fn ($q) => $q
                ->where(fn (Builder $w) => $w
                    ->whereHas('fines', fn ($x) => $x->whereIn('status', self::OWED))
                    ->orWhere(fn (Builder $o) => $this->withAFaultAndNoLetter($o))
                    ->orWhere(fn (Builder $o) => $this->withAnOrder($o))));
    }

    /**
     * Premises with a fault recorded and no letter served on it.
     *
     * The stage before a fine, and the reason the Center is told about
     * it at all: an owner at the counter asking what is on their plot
     * gets "a matter is in hand" rather than a finding the Unit has not
     * yet put to them in writing.
     *
     * Served is the same test the Unit's own servedLetter() applies -
     * recorded as issued, or actually dispatched; the registry sets one
     * and the workflow the other, and a letter with either has gone out.
     * A letter still in draft or standing with a reviewer has not, so
     * the fault behind it is still at this stage.
     */
    private function withAFaultAndNoLetter(Builder $q): Builder
    {
        return $q->whereHas('inspections', fn ($i) => $i
            ->has('faults')
            ->whereDoesntHave('documents', fn ($d) => $d
                ->where('type', 'letter')
                ->where(fn ($w) => $w
                    ->where('status', Document::ISSUED)
                    ->orWhereNotNull('dispatched_at'))));
    }

    /**
     * Premises where an inspection has ordered a removal or a closure.
     *
     * Any kind of inspection, at any stage of its own record. Both
     * halves of that are deliberate.
     *
     * Any kind, because an order is not a construction matter. A hygiene
     * visit shuts a restaurant, a petrol inspection has a pump taken
     * out, a construction visit has works removed, and all of it is
     * asked about at the same counter by the same owner. So nothing here
     * reads type_code, and the Center's third kind of issue is the one
     * screen in this portal that is not about a desk review.
     *
     * At any stage, because what the Center is answering is whether
     * anything has been ordered on this plot, and a decision recorded on
     * a report still being signed is still something the office needs to
     * know is coming. The stage is said on the row instead of being used
     * to hide it - see Inspection::findingStage(), which every screen
     * drawing these prints beside the order. That is the one place this
     * portal departs from the seal it reads desk reviews through, and it
     * departs on purpose: a review is a judgement on a file nobody has
     * been told about yet, while a closure is a thing happening to a
     * building whose owner is already standing at the counter.
     *
     * An inspection since withdrawn takes its orders with it, which the
     * relation's own soft-delete scope does for free.
     *
     * The three codes are matched by Inspection::scopeOrdering(), which
     * carries the note on why LIKE is safe for these and not for
     * 'compliant'.
     */
    private function withAnOrder(Builder $q): Builder
    {
        return $q->whereHas('inspections', fn ($i) => $i->ordering());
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
            /* The unsettled fines themselves, and the letter behind each
               one, because the register's own reference column is a link
               to the signed copy that was served - see
               OscController::letterScan(). Both sides of Fine::letter()
               are loaded: a fine raised here carries its letter
               directly, one loaded from the paper register finds it
               through the inspection, and the list cannot know which
               kind each row is without asking. */
            ->with([
                'upis',
                'fines' => fn ($q) => $q
                    ->whereIn('status', self::OWED)
                    ->with(['document', 'inspection.documents'])
                    ->orderByDesc('created_at'),
            ])
            ->orderByDesc('owed_count')
            ->orderByDesc('removal_count')
            ->orderBy('entities.name')
            ->paginate($perPage)
            ->withQueryString();

        $ids    = $rows->getCollection()->pluck('id');
        $faults = $this->faultCounts($ids);
        $orders = $this->ordersFor($ids);

        foreach ($rows as $row) {
            $row->faultCount  = (int) ($faults[$row->id] ?? 0);
            $row->owedBalance = max(0, (float) $row->owed_amount - (float) $row->paid_amount);

            /* What the Unit has ordered done to this premises, with the
               stage each order stands at. Drawn on the row rather than
               counted on it: "permanent closure" and "removal" are not
               interchangeable, so a figure saying two orders stand would
               tell a counter nothing it could repeat to an owner. */
            $row->orders = $orders[$row->id] ?? collect();

            /* The letters actually served, one per unsettled fine,
               deduplicated: several fines on one parcel are often served
               on the same letter, and the same reference printed three
               times in a cell reads as three letters. */
            $row->servedLetters = $row->fines
                ->map(fn (Fine $fine) => $fine->letter())
                ->filter(fn (?Document $letter) => $letter && filled($letter->reference_number))
                ->unique('id')
                ->values();

            /* Nothing owed and nothing ordered, so this parcel is here
               for the remaining reason: a fault recorded with no letter
               out yet. The orders have to be read before this and not
               after - a premises ordered shut with no fine against it is
               not "a matter in hand with no letter served", and saying
               so at a counter is the first thing this register would get
               wrong now that an order can stand on its own. */
            $row->isOngoing = $row->owed_count === 0 && $row->orders->isEmpty();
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

    /**
     * The removal and closure orders standing on each of the given
     * premises, in one query.
     *
     * The same shape faultCounts() has and for the same reason: an order
     * hangs off an inspection rather than off the premises, so reaching
     * it per row is twenty-five round trips to draw one page of the
     * register.
     *
     * The inspections themselves rather than a count of them, because
     * what the register prints is which order stands and how far it has
     * got - and the documents come along because the stage is read off
     * the report; see Inspection::findingStage(), which takes its answer
     * from the loaded relation where there is one.
     *
     * @param  Collection<int, int>  $entityIds
     * @return Collection<int, Collection<int, Inspection>>
     */
    private function ordersFor(Collection $entityIds): Collection
    {
        if ($entityIds->isEmpty()) {
            return collect();
        }

        return Inspection::query()
            ->whereIn('entity_id', $entityIds)
            ->ordering()
            ->with('documents')
            /* Newest first, and the id to settle a day carrying two:
               the order an officer is asked about is the one most
               recently made. */
            ->orderByDesc('inspection_date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('entity_id');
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
            /* A desk review only where the portal may present it, by
               the same gate every other screen reads them through -
               see presentable(). Applied inside an OR because this
               query is not only desk reviews: a site visit is a
               different instrument, answered by what the officer saw
               rather than by a signed-off reading of a file, and the
               parcel page has always shown those as they stand. This
               is the one screen where a review and a visit sit in the
               same list, so the condition has to name which of the two
               it applies to. */
            ->where(fn (Builder $q) => $q
                ->where('type_code', '!=', 'desk_review')
                ->orWhere(fn (Builder $r) => $this->presentable($r)))
            /* No inspector. No screen in this portal names the officer
               who did the work - see the note at the head of
               osc/reviews.blade.php - so loading the user behind every
               row would be a join for a column nothing draws.

               The documents are loaded because this page prints the
               stage every finding stands at - Inspection::findingStage()
               reads the report off the loaded relation where there is
               one, and a page of them would otherwise be a query a row.
               They are never offered for opening: the report is the
               Unit's account of a visit and this office reads the letter
               instead, which is the whole of the note at the head of
               osc/issues.blade.php. */
            ->with(['entity', 'faults.fault', 'documents'])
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
            /* What the Unit has ordered done to this plot: a removal, a
               temporary closure, a permanent closure. Filtered out of
               the set already fetched rather than asked for separately,
               so the page cannot show an order whose inspection it is
               not also showing.
               Of any kind of inspection, which is why it is not drawn
               from $reviews: a desk review judges a file and may only
               ever find it compliant or not - see
               Inspection::DESK_REVIEW_DECISIONS - so an order can only
               ever come off a visit to the place itself. */
            'orders'      => $inspections->filter->ordersSomething()->values(),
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
     * The same three as STANDINGS: pending because nothing recorded here
     * settles it yet, revoked, or modified. The list's own Status column
     * reads this rather than working it out per row, which would be a
     * query each.
     *
     * Every caller of this method already queries incompliant reviews
     * only - see incompliant() and every query built on it - so a
     * compliant review reaching here would be this service's own fault
     * rather than a row the reader asked to see. 'clear' is kept as that
     * guard rather than removed: a row mislabelled by a future caller
     * should read as plainly wrong, not quietly join the pending pile.
     */
    private function attachStandings(Collection $reviews): void
    {
        if ($reviews->isEmpty()) {
            return;
        }

        /* The latest resolved action per review, with its date and which
           of the two decisions it recorded. An action acted on before
           the review's current decision answers a finding since revised
           and is not an answer to this one - the same rule
           Inspection::scopeAnsweredSinceDecision() applies in SQL, which
           is what counts the tabs this labels. */
        $closed = OscAction::whereIn('inspection_id', $reviews->pluck('id'))
            ->where('resolved', true)
            ->orderBy('created_at')
            ->get(['inspection_id', 'action', 'created_at'])
            ->groupBy('inspection_id')
            ->map(fn ($rows) => $rows->last());

        foreach ($reviews as $review) {
            if (! $review->hasDecision(Inspection::DECISION_INCOMPLIANT)) {
                $review->oscStanding = 'clear';
                continue;
            }

            $latest   = $closed[$review->id] ?? null;
            $resolved = $latest !== null
                && ($review->decided_at === null || ! $latest->created_at->lt($review->decided_at));

            $review->oscStanding = match (true) {
                ! $resolved => 'owed',
                $latest->action === OscAction::PERMIT_REVOKED => 'revoked',
                $latest->action === OscAction::PERMIT_MODIFICATION => 'modified',
                /* A resolved action recorded under a code this office no
                   longer offers - from before the decision was narrowed
                   to the two above. Still settled, so not back on the
                   worklist; "modified" is the closer of the two to what
                   those older codes meant (corrected and kept, not
                   withdrawn). */
                default => 'modified',
            };
        }
    }
}
