<?php

namespace App\Services;

use App\Models\Inspection;
use App\Support\ComplianceBand;
use Illuminate\Support\Facades\DB;

/**
 * The Summary — one row of figures per inspection type.
 *
 * The executive dashboard's other panels read every activity through
 * the same few measures: visits made, mean compliance, how many sit
 * below half. That is as far as a measure shared by all of them can
 * go, and it is not what the unit asks of a construction visit. There
 * the questions are named ones — how many sites are building on an
 * expired permit, how many never asked for the foundation inspection,
 * how many carry no insurance — and each is a count somebody has to be
 * able to open and work from.
 *
 * So each type gets its own columns, declared below, and nothing else
 * in this class knows what construction's columns are. Adding the next
 * type is an entry in TABLES; there is no second place to change.
 *
 * Where the figures come from
 * ---------------------------
 * Three of them are the inspection's own verdict: Comply is
 * Inspection::isCompliant() exactly — the team's decision where they
 * recorded one, the score where they did not — and Not Comply is its
 * complement, so the two always add to the total and a visit is never
 * in both. Removal is the recorded decision.
 *
 * The rest are faults: named contraventions from the administrative
 * sanctions schedule in the Urban Planning Code, recorded against the
 * inspection by code (see FaultScheduleSeeder). A fault is not a
 * checklist answer — "Construction permit valid and not expired"
 * scored 0 of 6 is a mark, while fault 10 is the City stating that
 * works continued after the permit expired. Only the second is a
 * finding the unit can act on, so only the second is counted here.
 *
 * A column may stand for several faults where the unit reads them as
 * one question: "Without permit" is the three ways work can start
 * without one, and a site flagged with two of them is one site, not
 * two.
 *
 * The columns overlap on purpose and are not meant to add up. A site
 * on an expired permit with no insurance is counted under both, and
 * under Not Comply as well. Only Comply and Not Comply partition the
 * total.
 */
class TypeSummary
{
    public function __construct(private InspectionStats $stats) {}

    /* Counted from the inspection's own verdict rather than from a
       fault. Named here so the declarations below read as what they
       are instead of as a bare string. */
    private const BY_VERDICT = 'verdict';

    /**
     * The tables the Summary draws, in the order it draws them.
     *
     * Fault codes are the schedule's own, as FaultScheduleSeeder
     * publishes them — '10' is "Continuing construction after building
     * permit expiry". They are matched on the code and not on the
     * title, so the unit may reword a fault without silently emptying
     * a column here.
     */
    public const TABLES = [

        'construction' => [
            'label'   => 'Ongoing construction',
            'columns' => [

                /* The scope itself, which is what every other column
                   here is a part of. */
                'total' => [
                    'label' => 'Total Inspection',
                    'tone'  => 'total',
                    'test'  => self::BY_VERDICT,
                    'note'  => 'Every construction inspection in this scope.',
                ],

                'comply' => [
                    'label' => 'Comply',
                    'tone'  => 'good',
                    'test'  => self::BY_VERDICT,
                    'note'  => 'Judged compliant — the team\'s own decision where they '
                             . 'recorded one, the score where they did not.',
                ],

                'expired_permit' => [
                    'label'  => 'Expired Permit',
                    'faults' => ['10'],
                    'note'   => 'Works continued after the building permit expired.',
                ],

                'without_permit' => [
                    'label'  => 'Without permit',
                    /* 1 and 2 are a new development started without one,
                       complying and not complying; 3 is rehabilitation
                       started without one. A site flagged with two of
                       them is still one site. */
                    'faults' => ['1', '2', '3'],
                    'note'   => 'Development started without a building permit.',
                ],

                'without_foundation' => [
                    'label'  => 'Without foundation Inspection',
                    'faults' => ['4'],
                    'note'   => 'Built on without requesting the mandatory foundation inspection.',
                ],

                'deviation' => [
                    'label'  => 'Deviation',
                    'faults' => ['13'],
                    'note'   => 'The works do not follow the approved building plans.',
                ],

                'no_insurance' => [
                    'label'  => 'No Insurance',
                    /* 16 is the site uninsured while building, 17 the
                       premises uninsured once in use. Both are "no
                       insurance" to the reader of this row. */
                    'faults' => ['16', '17'],
                    'note'   => 'No insurance in force for the works or for the premises in use.',
                ],

                'without_occupation' => [
                    'label'  => 'Without occupation permit',
                    'faults' => ['5'],
                    'note'   => 'The building is occupied without an occupation permit.',
                ],

                'without_contractor' => [
                    'label'  => 'Without contractor or supervisor',
                    /* 8 is no certified architect or engineer, 9 no
                       contractor and supervisor — the same gap in who
                       is answerable for the works. */
                    'faults' => ['8', '9'],
                    'note'   => 'No registered contractor, supervisor or certified professional on the works.',
                ],

                'removal' => [
                    'label' => 'Removal (full or partial)',
                    'tone'  => 'bad',
                    'test'  => self::BY_VERDICT,
                    'note'  => 'The team decided the structure or works must be removed.',
                ],

                'not_comply' => [
                    'label' => 'Not Comply',
                    'tone'  => 'bad',
                    'test'  => self::BY_VERDICT,
                    'note'  => 'Everything the scope holds that is not judged compliant.',
                ],
            ],
        ],
    ];

    /** Whether a type has a summary of its own declared. */
    public static function has(?string $code): bool
    {
        return $code !== null && isset(self::TABLES[$code]);
    }

    /**
     * The types to summarise under the scope being read.
     *
     * Narrowed to one activity, the Summary shows that one and only if
     * it has columns declared; unnarrowed, it shows every type that
     * does. A grouped token — Hygiene Inspection standing for its six
     * chapters — reaches here as the list of codes it expands to, and
     * is treated as the several types it is.
     */
    public static function inScope(string|array|null $type): array
    {
        if ($type === null || $type === '') {
            return array_keys(self::TABLES);
        }

        return array_values(array_intersect(
            array_keys(self::TABLES),
            (array) $type
        ));
    }

    /**
     * Every column of one type's table, with its figure.
     *
     * Returns null for a type with nothing declared, so a caller can
     * ask about any code without checking first.
     */
    public function table(array $filters, string $code): ?array
    {
        if (! self::has($code)) {
            return null;
        }

        $ids = $this->partition($filters, $code);

        return [
            'code'    => $code,
            'label'   => self::TABLES[$code]['label'],
            'total'   => count($ids['total']),
            'columns' => collect(self::TABLES[$code]['columns'])
                ->map(fn (array $col, string $key) => $col + [
                    'key'   => $key,
                    'tone'  => $col['tone'] ?? 'plain',
                    'count' => count($ids[$key]),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * One column's inspections, as the list panel draws them.
     *
     * Read through the same partition() the figure was counted from,
     * so a number and the list it opens can never disagree — which is
     * the whole reason the figure is a link at all.
     */
    public function rows(array $filters, string $code, string $column): array
    {
        if (! isset(self::TABLES[$code]['columns'][$column])) {
            return ['total' => 0, 'rows' => []];
        }

        return $this->stats->listByIds($this->partition($filters, $code)[$column]);
    }

    /** A column's full title, for the panel it opens. */
    public static function columnLabel(string $code, string $column): ?string
    {
        return self::TABLES[$code]['columns'][$column]['label'] ?? null;
    }

    /**
     * Which inspections fall under each column, worked out once.
     *
     * Two queries, whatever the number of columns: the scope's own
     * verdicts, and the faults recorded across it. The columns are
     * then sorted out in memory, because a column is a question about
     * a set of fault codes and asking that eleven times over in SQL
     * would be eleven round trips for an answer already in hand.
     */
    private function partition(array $filters, string $code): array
    {
        $rows = $this->stats->verdictsInScope($filters, $code);

        $faults = $rows->isEmpty() ? collect() : DB::table('inspection_faults')
            ->join('faults', 'faults.id', '=', 'inspection_faults.fault_id')
            ->whereIn('inspection_faults.inspection_id', $rows->pluck('id'))
            ->select('inspection_faults.inspection_id', 'faults.code')
            ->get()
            ->groupBy('inspection_id')
            ->map(fn ($g) => $g->pluck('code')->all());

        $out = array_fill_keys(array_keys(self::TABLES[$code]['columns']), []);

        foreach ($rows as $row) {
            $decisions = $this->decisionsOf($row);
            $held      = $faults[$row->id] ?? [];

            /* Compliant must stand alone - it means nothing else
               applies - which is exactly what Inspection::isCompliant()
               says, read here off the raw row. Construction is never
               petrol, so no siting question arises. */
            $comply = $decisions
                ? $decisions === [Inspection::DECISION_COMPLIANT]
                : ComplianceBand::isCompliant((float) $row->compliance);

            foreach (self::TABLES[$code]['columns'] as $key => $col) {
                $in = match (true) {
                    isset($col['faults']) => (bool) array_intersect($col['faults'], $held),
                    $key === 'total'      => true,
                    $key === 'comply'     => $comply,
                    $key === 'not_comply' => ! $comply,
                    $key === 'removal'    => in_array(Inspection::DECISION_REMOVAL, $decisions, true),
                    default               => false,
                };

                if ($in) {
                    $out[$key][] = $row->id;
                }
            }
        }

        return $out;
    }

    /**
     * The decision codes recorded against one inspection.
     *
     * Inspection::decisions() itself, kept to three lines rather than
     * called, because these rows carry three columns and not an
     * inspection's worth of them — see verdictsInScope(). The cast
     * has already decoded the column; a string is accepted too, so
     * this still reads a row fetched any other way.
     *
     * Anything that is not a decision the platform knows is dropped,
     * exactly as decisions() drops it — a stale code must not quietly
     * count as a verdict.
     */
    private function decisionsOf(object $row): array
    {
        $held = $row->decision ?? [];

        if (is_string($held)) {
            $held = json_decode($held, true);
        }

        return collect(is_array($held) ? $held : [])
            ->filter(fn ($d) => is_string($d) && isset(Inspection::DECISIONS[$d]))
            ->values()
            ->all();
    }
}
