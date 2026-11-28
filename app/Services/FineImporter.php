<?php

namespace App\Services;

use App\Models\Entity;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\FineImport;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Loads fines recorded on paper into the register.
 *
 * These rows were decided by inspectors in the field and served on
 * premises; nothing here re-decides them. What it does is check them, and
 * it can do so because the platform already knows what each fault carries:
 * fault_sanctions prices every fault against the building category, so a
 * figure typed into a spreadsheet can be compared with the one the schedule
 * prescribes. A row that disagrees is reported rather than corrected — the
 * amount actually served on a business is the amount that stands, and an
 * import is no place to change what somebody was told to pay.
 *
 * Read twice, written once. preview() reports what would happen and touches
 * nothing; import() does the same work inside a transaction. The reading is
 * shared, so what the preview promises is what the import performs.
 */
class FineImporter
{
    /** Distinguishes "no money owed" from "this row is broken". */
    private const NO_AMOUNT = '__no_amount__';

    /**
     * Days allowed to pay a fine, counted from the day the letter was issued.
     *
     * A fine is a sum to pay, not works to carry out: a week is what is
     * allowed for it. The longer periods in config/letters.php belong to the
     * letters that order something to be done, and using them here gave a
     * business a month to pay when it had seven days.
     */
    public const PAYMENT_DAYS = 7;

    /**
     * Column headings as the spreadsheet writes them, mapped to what they
     * mean here. Compared loosely - case, spacing and trailing punctuation
     * vary between exports of the same sheet.
     */
    private const COLUMNS = [
        's n'               => 'serial',
        'timestamp'         => 'submitted_at',
        'district'          => 'district',
        'sector'            => 'sector',
        'phone number'      => 'telephone',
        'name of owner'     => 'owner',
        'upi'               => 'upi',
        'building category' => 'building_category',
        'faults'            => 'faults',
        'fines'             => 'amount',
        'action taken'      => 'action',
        'inspection date'   => 'inspection_date',
        'letter ref number' => 'letter_reference',
        'issued date'       => 'issued_date',
        /* Not in the first file, where nothing had been collected yet. A
           later sheet may carry it, and the Recovery Officer's figures must
           come from the sheet rather than be assumed nil. */
        'paid'              => 'paid',
        'amount paid'       => 'paid',
    ];

    /** Districts the city actually has. Anything else is a typo. */
    private array $districts = [];

    /** Fault titles, lowercased, to id. */
    private array $faultIndex = [];

    public function __construct()
    {
        $this->districts = \App\Models\District::pluck('id', 'name')->all();

        foreach (Fault::all() as $fault) {
            $this->faultIndex[$this->flatten($fault->title)] = $fault->id;
        }
    }

    /**
     * Read the file and report what an import would do. Writes nothing.
     */
    public function preview(string $path): array
    {
        return $this->run($path, null, null, false);
    }

    /**
     * Every row of the file, read and checked but not written anywhere.
     *
     * Used by the review screen, which needs the rows themselves rather than
     * a summary of them. Duplicates and unusable rows are included, each
     * carrying the reason, because an officer deciding what to keep needs to
     * see what was rejected and why - not merely a count.
     *
     * @return list<array<string, mixed>>
     */
    public function readRowsFor(string $path): array
    {
        $out  = [];
        $map  = null;
        $line = 0;
        $seen = [];

        foreach (app(SpreadsheetReader::class)->rows($path) as $row) {
            $line++;

            if ($map === null) {
                $map = $this->mapHeadings($row);

                if ($map === []) {
                    throw new \RuntimeException(
                        'None of the expected column headings were found on the first line.'
                    );
                }

                continue;
            }

            if ($this->isBlank($row)) {
                continue;
            }

            $data    = $this->readRow($row, $map);
            $problem = null;

            if ($data['amount_suspect']) {
                $problem = 'The figure "' . $data['amount_raw'] . '" cannot be read.';
            } else {
                $problem = $this->validate($data);

                if ($problem === null) {
                    $key = $this->fingerprint($data);

                    if (isset($seen[$key])) {
                        $problem = 'Same letter and premises as line ' . $seen[$key] . '.';
                    } else {
                        $seen[$key] = $line;
                    }
                }
            }

            [$faultIds, $unmatched] = $this->matchFaults($data['faults']);

            $out[] = $data + [
                'line'             => $line,
                'problem'          => $problem,
                'fault_ids'        => $faultIds,
                'unmatched_faults' => $unmatched,
                'removal_ordered'  => $this->ordersRemoval($data['action']),
                'schedule_amount'  => $faultIds
                                        ? $this->prescribedAmount($faultIds[0], $data['building_category'])
                                        : null,
                'raw'              => array_slice($row, 0, 20),
            ];
        }

        return $out;
    }

    /** Fault ids named by this text, and the parts not recognised. */
    public function faultsIn(string $text): array
    {
        return $this->matchFaults($text);
    }

    /** What the schedule prices a fault at, for a building category. */
    public function scheduleAmount(int $faultId, string $category): ?float
    {
        return $this->prescribedAmount($faultId, $category);
    }

    /**
     * Load the file for real.
     */
    public function import(string $path, User $actor, array $options = []): FineImport
    {
        $result = null;

        DB::transaction(function () use ($path, $actor, $options, &$result) {
            $batch = FineImport::create([
                'user_id'   => $actor->id,
                'filename'  => basename($path),
                'file_hash' => hash_file('sha256', $path),
                'note'      => $options['note'] ?? null,
            ]);

            $report = $this->run($path, $actor, $batch, true, $options);

            $batch->update([
                'rows_read'        => $report['rows_read'],
                'fines_created'    => $report['fines_created'],
                'rows_skipped'     => count($report['problems']),
                'entities_created' => $report['entities_created'],
                'total_amount'     => $report['total_amount'],
                'report'           => $report,
            ]);

            $result = $batch->fresh();
        });

        return $result;
    }

    /**
     * One pass over the file, writing or not.
     */
    private function run(
        string $path,
        ?User $actor,
        ?FineImport $batch,
        bool $write,
        array $options = []
    ): array {
        $report = [
            'rows_read'        => 0,
            'fines_created'    => 0,
            'entities_created' => 0,
            'total_amount'     => 0.0,
            'problems'         => [],      // rows that cannot be loaded
            'amount_disputes'  => [],      // loaded, but the figure disagrees
            'unmatched_faults' => [],      // text that is not in the schedule
            'suspect_amounts'  => [],      // a figure that cannot be trusted
            'no_amount'        => 0,       // an action taken, but no money owed
            'matched_letters'  => 0,
            'duplicates'       => 0,
            'multi_fault'      => 0,
        ];

        $map      = null;
        $line     = 0;
        $seen     = [];
        $dueRule  = $options['due_rule'] ?? 'letter_plus_week';
        $fallback = $options['fallback_name'] ?? 'owner';
        $arriveAs = $options['status'] ?? Fine::PROPOSED;

        foreach (app(SpreadsheetReader::class)->rows($path) as $row) {
            $line++;

            /* The first row names the columns. */
            if ($map === null) {
                $map = $this->mapHeadings($row);

                if ($map === []) {
                    throw new \RuntimeException(
                        'None of the expected column headings were found on the first line. '
                        . 'Found: ' . implode(', ', array_slice($row, 0, 6)) . '…'
                    );
                }

                continue;
            }

            if ($this->isBlank($row)) {
                continue;
            }

            $report['rows_read']++;

            $data = $this->readRow($row, $map);

            /* Checked before validation: a figure that cannot be read comes
               back as zero, which validation would otherwise file under
               "no money owed" — hiding a typo as a deliberate nil. */
            if ($data['amount_suspect']) {
                $report['suspect_amounts'][] = [
                    'line' => $line, 'upi' => $data['upi'], 'raw' => $data['amount_raw'],
                ];
                continue;
            }

            $fail = $this->validate($data);

            if ($fail !== null) {
                $report['problems'][] = ['line' => $line, 'reason' => $fail, 'upi' => $data['upi'] ?? ''];
                continue;
            }

            /* A row carrying no money is still enforcement, and often the
               most serious kind: the building is ordered removed. Loaded at
               nil rather than dropped, so the record survives and the
               removal list can be drawn from it. */
            if ($data['amount'] <= 0) {
                $report['no_amount']++;
            }

            /* The sheet carries no fine reference, and a letter reference is
               shared by every fault on that letter. The key is therefore
               built from what identifies one fine: the premises, the visit,
               the fault and the amount. */
            $key = $this->fingerprint($data);

            if (isset($seen[$key])) {
                $report['duplicates']++;
                $report['problems'][] = [
                    'line' => $line, 'reason' => 'Same letter and premises as line ' . $seen[$key] . '.',
                    'upi' => $data['upi'],
                ];
                continue;
            }

            $seen[$key] = $line;

            /* One cell often lists several faults, comma separated: a fine
               may rest on more than one, which is how the register's own
               export already treats them. Each is matched on its own. */
            [$faultIds, $unmatched] = $this->matchFaults($data['faults']);

            if (count($faultIds) > 1) {
                $report['multi_fault']++;
            }

            foreach ($unmatched as $text) {
                $report['unmatched_faults'][$text] = ($report['unmatched_faults'][$text] ?? 0) + 1;
            }

            /* Priced against the first fault recognised. Where a fine covers
               several, the schedule cannot say which one the figure was set
               from, so the comparison is offered rather than insisted on. */
            $prescribed = $faultIds
                ? $this->prescribedAmount($faultIds[0], $data['building_category'])
                : null;

            if ($prescribed !== null && abs($prescribed - $data['amount']) > 0.01) {
                $report['amount_disputes'][] = [
                    'line'       => $line,
                    'upi'        => $data['upi'],
                    'sheet'      => $data['amount'],
                    'schedule'   => $prescribed,
                    'fault'      => $data['faults'],
                    'category'   => $data['building_category'],
                ];
            }

            if ($data['letter_reference'] !== '') {
                $report['matched_letters']++;
            }

            $report['total_amount'] += $data['amount'];

            if (! $write) {
                $report['fines_created']++;
                continue;
            }

            $created = $this->writeRow($data, $faultIds, $actor, $batch, $dueRule, $fallback, $arriveAs);

            $report['fines_created'] += $created['fine'] ? 1 : 0;
            $report['entities_created'] += $created['entity_created'] ? 1 : 0;
        }

        return $report;
    }

    /**
     * Create the premises and the fine. No inspection.
     *
     * An earlier version created a stub inspection per row, to hold the
     * building category and the date. The effect was that the platform
     * claimed inspections nobody had carried out - the dashboard counted
     * them, and "buildings inspected" included paper fines. The register
     * records a fine, so a fine is what is written: the category and the
     * two dates now sit on the fine itself.
     */
    private function writeRow(
        array $data,
        array $faultIds,
        User $actor,
        FineImport $batch,
        string $dueRule,
        string $fallbackName,
        string $arriveAs = Fine::PROPOSED
    ): array {
        $before = Entity::count();

        $entity = Entity::findOrCreateFrom([
            'type_code' => 'BUILDING',
            /* The sheet names the owner but never the premises, and a name
               is required. The owner's name is the honest stand-in: it is
               what the paper file was filed under.

               Said so as well, because a stand-in cannot be matched
               against the real premises names in the register: the
               parcel has to decide, and where a parcel carries several
               buildings the owner is the only thing that tells them
               apart. See Entity::matchOnParcelAlone(). */
            'name_is_placeholder' => true,
            'name'      => $fallbackName === 'owner' && $data['owner'] !== ''
                                ? $data['owner']
                                : ('Premises at ' . ($data['upi'] ?: 'unknown parcel')),
            'upi'       => $data['upi'] ?: null,
            'owner'     => $data['owner'] ?: null,
            'telephone' => $data['telephone'] ?: null,
            'district'  => $data['district'] ?: null,
            'sector'    => $data['sector'] ?: null,
            /* The register's own sheet carries no cell column, so this is
               empty for every CSV row and nothing changes for that path.
               A fine typed in through recordOne() can name it. */
            'cell'      => ($data['cell'] ?? '') !== '' ? $data['cell'] : null,
        ]);

        $entityCreated = Entity::count() > $before;

        $districtId = $this->districts[$data['district']] ?? null;

        /* Every wording the register uses for demolition. Matched here, once,
           so the removal list is a column rather than a text search. */
        $removal = $this->ordersRemoval($data['action']);

        $fine = Fine::create([
            'import_id'   => $batch->id,
            'removal_ordered' => $removal,
            'entity_id'   => $entity->id,
            'district_id' => $districtId,
            'reference'   => $this->reference($batch, $data),
            /* Confirmed, not proposed: these were served. A proposed fine is
               invisible to the Recovery Officer, so importing them as
               proposals would hide seventeen hundred debts from the only
               person whose job is to collect them. */
            'status'      => $this->statusFor($data, $arriveAs),
            'amount'      => $data['amount'],
            /* Nil unless the sheet says otherwise. The first file carried
               no payments; the Recovery Officer records them from here on. */
            'amount_paid' => $data['paid'] > 0 ? min($data['paid'], $data['amount']) : 0,
            'currency'    => 'RWF',
            'reason'      => $data['faults'] !== '' ? $data['faults'] : 'Recorded on paper.',
            'legal_basis' => $data['action'] ?: null,
            'due_date'    => $this->dueDate($data, $dueRule),
            'proposed_by' => $actor->id,
            'proposed_at' => $data['issued_date'] ?: ($data['submitted_at'] ?: $data['inspection_date']),
            /* Left open unless the import was told to arrive confirmed: a
               proposal has not been confirmed by anybody yet, and recording
               otherwise would put a name against a decision not taken. */
            'confirmed_by' => $arriveAs === Fine::PROPOSED ? null : $actor->id,
            'confirmed_at' => $arriveAs === Fine::PROPOSED ? null
                                : ($data['issued_date'] ?: ($data['submitted_at'] ?: $data['inspection_date'])),
            'confirm_note' => 'Served on paper. Loaded from ' . $batch->filename
                            . ($data['letter_reference'] ? ', letter ' . $data['letter_reference'] : '') . '.',
            /* The letter's own reference is the case reference. It is what the
               paper file is filed under and what the business quotes, so it
               is the number both sides can find the case by. */
            'case_reference' => $data['letter_reference'] ?: null,
            /* The register's own facts, kept on the fine now that no
               inspection is invented to hold them. */
            'issued_on'         => $data['issued_date'],
            'inspected_on'      => $data['inspection_date'],
            'building_category' => $data['building_category'] ?: null,
        ]);

        return ['fine' => $fine, 'entity_created' => $entityCreated];
    }

    /**
     * Record one premises by hand, through the same checks a register gets.
     *
     * For the odd fine that does not belong in a spreadsheet of its own:
     * one figure, served on one premises, typed in rather than uploaded.
     * It is matched against the sanction schedule, checked against the
     * three districts, and resolved to the same premises record a row
     * from a sheet would be - the same entity resolution, the same
     * due-date rule, the same disputed-amount check - so a fine typed by
     * hand is not a lesser or a differently-trusted record than one
     * loaded from a file.
     *
     * Held as a FineImport of its own, with one row in it. The
     * distinction the platform draws is between a fine raised from an
     * inspection here and a fine served on paper, however the paper
     * reached this screen - and a batch of one is still a batch, traced
     * the same way a sheet of seventeen hundred rows is.
     *
     * @param  array<string, string>  $input  the fields a sheet carries -
     *         district, sector, upi, telephone, owner, building_category,
     *         faults, amount, action, inspection_date, letter_reference,
     *         issued_date, paid - plus cell, which no sheet column holds
     *         but the typed-in form now asks for
     * @return array{fine: Fine, entity_created: bool, warnings: list<string>}
     */
    public function recordOne(array $input, User $actor, array $options = []): array
    {
        [$amount, $amountSuspect] = $this->money((string) ($input['amount'] ?? ''));
        [$paid] = $this->money((string) ($input['paid'] ?? ''));

        $data = [
            'serial'            => '',
            'submitted_at'      => null,
            'issued_date'       => $this->date((string) ($input['issued_date'] ?? '')),
            'district'          => $this->district((string) ($input['district'] ?? '')),
            'sector'            => trim((string) ($input['sector'] ?? '')),
            'cell'              => trim((string) ($input['cell'] ?? '')),
            'telephone'         => trim((string) ($input['telephone'] ?? '')),
            'owner'             => trim((string) ($input['owner'] ?? '')),
            'upi'               => trim((string) ($input['upi'] ?? '')),
            'building_category' => $this->category((string) ($input['building_category'] ?? '')),
            'faults'            => trim((string) ($input['faults'] ?? '')),
            'amount'            => $amount,
            'paid'              => $paid,
            'action'            => trim((string) ($input['action'] ?? '')),
            'inspection_date'   => $this->date((string) ($input['inspection_date'] ?? '')),
            'letter_reference'  => trim((string) ($input['letter_reference'] ?? '')),
        ];

        if ($amountSuspect) {
            throw new \RuntimeException(
                'The fine amount is not a figure the platform can read. Write it as a '
                . 'plain number, such as 300000 or 300,000.'
            );
        }

        if ($fail = $this->validate($data)) {
            throw new \RuntimeException($fail);
        }

        [$faultIds, $unmatched] = $this->matchFaults($data['faults']);

        $warnings = [];

        foreach ($unmatched as $text) {
            $warnings[] = 'The fault "' . $text . '" is not in the schedule and was '
                        . 'recorded as typed, with no price checked against it.';
        }

        if ($faultIds) {
            $prescribed = $this->prescribedAmount($faultIds[0], $data['building_category']);

            if ($prescribed !== null && abs($prescribed - $data['amount']) > 0.01) {
                $warnings[] = 'The schedule prices this fault at ' . number_format($prescribed)
                    . ' RWF for ' . ($data['building_category'] ?: 'this building category')
                    . '; ' . number_format($data['amount']) . ' RWF was recorded instead.';
            }
        }

        $fine = null;
        $entityCreated = false;

        DB::transaction(function () use ($data, $faultIds, $actor, $options, &$fine, &$entityCreated) {
            /* Who typed it is already recorded properly, on user_id - a
               structured column, not shown on a fine's own page. This
               used to also write the officer's name into the filename
               itself, "Typed by [name]", which then surfaced on the fine
               through confirm_note's "Loaded from [filename]" sentence:
               an identity shown nowhere on purpose, reaching the page
               through the one field nobody thought to check for it. */
            $batch = FineImport::create([
                'user_id'   => $actor->id,
                'filename'  => 'Typed entry',
                'file_hash' => hash('sha256', implode('|', [
                    $actor->id, microtime(), $data['upi'], $data['owner'],
                ])),
                'note' => $options['note'] ?? 'Recorded by typing one premises, not from a register file.',
            ]);

            $created = $this->writeRow(
                $data,
                $faultIds,
                $actor,
                $batch,
                $options['due_rule'] ?? 'letter_plus_week',
                $options['fallback_name'] ?? 'owner',
                $options['status'] ?? Fine::PROPOSED
            );

            $batch->update([
                'rows_read'        => 1,
                'fines_created'    => 1,
                'entities_created' => $created['entity_created'] ? 1 : 0,
                'total_amount'     => $data['amount'],
            ]);

            $fine          = $created['fine'];
            $entityCreated = $created['entity_created'];
        });

        return ['fine' => $fine, 'entity_created' => $entityCreated, 'warnings' => $warnings];
    }

    /* ==============================================================
       Reading
       ============================================================== */

    private function mapHeadings(array $row): array
    {
        $map = [];

        foreach ($row as $i => $heading) {
            $key = $this->flatten($heading);

            if (isset(self::COLUMNS[$key])) {
                $map[self::COLUMNS[$key]] = $i;
            }
        }

        return $map;
    }

    private function readRow(array $row, array $map): array
    {
        $get = fn (string $field) => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';

        return [
            'serial'            => $get('serial'),
            'submitted_at'      => $this->date($get('submitted_at')),
            'issued_date'       => $this->date($get('issued_date')),
            'district'          => $this->district($get('district')),
            'sector'            => $get('sector'),
            /* No heading in the register maps to this - $get() returns ''
               for a field absent from $map - so every CSV row carries an
               empty cell, exactly as before this column existed. */
            'cell'              => $get('cell'),
            'telephone'         => $get('telephone'),
            'owner'             => $get('owner'),
            'upi'               => $get('upi'),
            'building_category' => $this->category($get('building_category')),
            'faults'            => $get('faults'),
            'amount'            => $this->money($get('amount'))[0],
            'amount_suspect'    => $this->money($get('amount'))[1],
            'amount_raw'        => $get('amount'),
            'paid'              => $this->money($get('paid'))[0],
            'action'            => $get('action'),
            'inspection_date'   => $this->date($get('inspection_date')),
            'letter_reference'  => $get('letter_reference'),
        ];
    }

    /**
     * The status an imported row should carry.
     *
     * Confirmed, because these letters were served: a proposed fine is
     * invisible to the Recovery Officer, and importing them as proposals
     * would hide the whole register from the one person meant to collect it.
     *
     * A row already settled in the sheet is recorded as settled, so the
     * outstanding total is not overstated on the day of the import.
     */
    private function statusFor(array $data, string $arriveAs = Fine::PROPOSED): string
    {
        /* A figure already settled in the sheet is recorded as settled, so the
           outstanding total is not overstated on the day of the import. */
        if ($data['paid'] > 0 && $data['amount'] > 0) {
            return $data['paid'] >= $data['amount'] ? Fine::PAID : Fine::PART_PAID;
        }

        /* Otherwise whatever the import was told to arrive as. Proposed by
           default: a proposal is owed by nobody and is invisible to the
           Recovery Officer, which is what makes it safe to load seventeen
           hundred of them and check them afterwards. Confirming is a separate,
           deliberate act - the same one the Secretary already performs on a
           fine raised in the platform. */
        return $arriveAs;
    }

    /**
     * Does this action order the building removed?
     *
     * The register words it several ways - "Remove of building", "Removal at
     * cost of defaulter", "to remove the structure" - so the stem is matched
     * rather than any one phrase. Case is ignored.
     */
    private function ordersRemoval(string $action): bool
    {
        $flat = $this->flatten($action);

        foreach (['remov', 'demolish', 'demolition', 'destroy'] as $stem) {
            if (str_contains($flat, $stem)) {
                return true;
            }
        }

        return false;
    }

    /** Why this row cannot become a fine, or null. */
    private function validate(array $data): ?string
    {
        if ($data['upi'] === '' && $data['owner'] === '') {
            return 'No UPI and no owner, so the premises cannot be identified.';
        }

        /* A sheet often ends with a totals line. It is not a premises. */
        if ($this->flatten($data['district']) === 'total'
            || $this->flatten($data['owner']) === 'total') {
            return 'A totals row, not a fine.';
        }



        if ($data['inspection_date'] === null) {
            return 'No usable inspection date.';
        }

        if ($data['district'] !== '' && ! isset($this->districts[$data['district']])) {
            return 'District "' . $data['district'] . '" is not one of the three.';
        }

        return null;
    }

    /* ==============================================================
       The schedule
       ============================================================== */

    /**
     * Every fault named in one cell.
     *
     * The register lists several in a single cell, comma separated, and a
     * fine may rest on all of them. Each part is matched on its own; a part
     * the schedule does not hold is reported rather than dropped silently,
     * because an unpriced fault is exactly what an auditor asks about.
     *
     * Splitting on commas is imperfect - a title may contain one - so a
     * whole-cell match is tried first and wins where it succeeds.
     *
     * @return array{0: list<int>, 1: list<string>} matched ids, unmatched text
     */
    private function matchFaults(string $text): array
    {
        if (trim($text) === '') {
            return [[], []];
        }

        if ($whole = $this->matchFault($text)) {
            return [[$whole], []];
        }

        $ids = $unmatched = [];

        foreach (preg_split('/\s*,\s*/', $text) ?: [] as $part) {
            if (trim($part) === '') {
                continue;
            }

            $id = $this->matchFault($part);

            if ($id !== null) {
                $ids[$id] = true;
            } else {
                $unmatched[] = $this->flatten($part);
            }
        }

        return [array_map('intval', array_keys($ids)), $unmatched];
    }

    /** The fault whose title this text names, if the schedule holds it. */
    private function matchFault(string $text): ?int
    {
        if ($text === '') {
            return null;
        }

        $flat = $this->flatten($text);

        if (isset($this->faultIndex[$flat])) {
            return $this->faultIndex[$flat];
        }

        /* A sheet may hold the title with a trailing note, or shortened.
           Accepted only where exactly one catalogue entry contains it, so
           an ambiguous match is reported rather than guessed. */
        $hits = [];

        foreach ($this->faultIndex as $title => $id) {
            if (str_contains($title, $flat) || str_contains($flat, $title)) {
                $hits[$id] = true;
            }
        }

        return count($hits) === 1 ? (int) array_key_first($hits) : null;
    }

    /**
     * What the schedule prices this fault at for this building category.
     *
     * Matched exactly before loosely, because the scopes overlap: a
     * "Category 4" premises must take the Category 4 figure and not the one
     * written for "Category 4 and 5", and substring matching alone would
     * take whichever the database happened to return first.
     */
    private function prescribedAmount(int $faultId, string $category): ?float
    {
        $sanctions = DB::table('fault_sanctions')->where('fault_id', $faultId)->get();

        if ($sanctions->isEmpty() || $category === '') {
            $all = $sanctions->firstWhere('scope_kind', 'all');

            return $all && $all->amount !== null ? (float) $all->amount : null;
        }

        $wanted = $this->flatten($category);

        /* Exactly this category. */
        foreach ($sanctions as $sanction) {
            if ($sanction->scope_kind === 'building_category'
                && $this->flatten((string) $sanction->scope) === $wanted) {
                return $sanction->amount === null ? null : (float) $sanction->amount;
            }
        }

        /* A scope covering a range of categories - "Category 4 and 5".
           Public use buildings are excluded: they are a different class of
           premises, not a wider band, and the sheet does not say which are
           public use. */
        $number = preg_replace('/\D+/', '', $category) ?? '';

        if ($number !== '') {
            foreach ($sanctions as $sanction) {
                if ($sanction->scope_kind !== 'building_category') {
                    continue;
                }

                $scope = $this->flatten((string) $sanction->scope);

                if (str_contains($scope, 'public use')) {
                    continue;
                }

                /* "category 4 and 5" mentions this category as a number. */
                if (preg_match('/' . preg_quote($number, '/') . '/', $scope)
                    && str_contains($scope, 'and')) {
                    return $sanction->amount === null ? null : (float) $sanction->amount;
                }
            }
        }

        $all = $sanctions->firstWhere('scope_kind', 'all');

        return $all && $all->amount !== null ? (float) $all->amount : null;
    }

    /* ==============================================================
       Small conversions
       ============================================================== */

    /** Lowercased, punctuation and spacing removed, for loose comparison. */
    public static function flatten(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    /**
     * "300,000", "300000 FRW" and "FRW 300.000" all mean the same thing.
     *
     * Returns the figure and whether it can be trusted. The register holds
     * at least one amount typed as "2,000,0O0" - a letter O where a zero
     * belongs - and any rule for repairing that would be a guess about how
     * much a business was told to pay. Such a figure is refused instead.
     *
     * @return array{0: float, 1: bool} the amount, and true if suspect
     */
    private function money(string $value): array
    {
        $raw = trim($value);

        if ($raw === '' || $raw === '-') {
            return [0.0, false];
        }

        /* A digit sitting against a letter is a typo, not a unit: "2,000,0O0"
           must not be silently read as any number at all. Currency words are
           allowed, since "300000 FRW" is unambiguous. */
        $stripped = preg_replace('/(frw|rwf)/i', '', $raw) ?? $raw;

        if (preg_match('/\d[A-Za-z]|[A-Za-z]\d/', $stripped)) {
            return [0.0, true];
        }

        if (preg_match('/[A-Za-z]/', $stripped) && ! preg_match('/\d/', $stripped)) {
            return [0.0, false];   // "NO fine" - nothing owed, not a typo
        }

        $digits = preg_replace('/[^0-9.,]/', '', $stripped) ?? '';

        /* A dot or comma used as a thousands separator would otherwise read
           as a decimal point and turn 300.000 into three hundred. */
        if (preg_match('/[.,]\d{3}(?:\D|$)/', $digits)) {
            $digits = preg_replace('/[.,]/', '', $digits) ?? '';
        } else {
            $digits = str_replace(',', '.', $digits);
        }

        return [round((float) $digits, 2), false];
    }

    private function date(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        /* A workbook stores a date as a count of days from 30 December 1899,
           so the register's dates arrive as numbers like 45839. Anything in
           a plausible range is read that way; a bare year like "2025" is
           not, which is why the floor sits well above it. */
        if (preg_match('/^\d{5}(\.\d+)?$/', $value)) {
            $serial = (float) $value;

            if ($serial > 20000 && $serial < 60000) {
                return (new \DateTimeImmutable('1899-12-30'))
                    ->modify('+' . (int) floor($serial) . ' days')
                    ->format('Y-m-d');
            }
        }

        /* Three numbers with any separator: the register's own way of writing
           a date, and the one place day and month can be confused. Read here
           rather than left to DateTime, which takes 07/01/2025 as 7 January
           in one format and 1 July in another, and silently rolls an
           impossible month over into the next year instead of refusing it. */
        if (preg_match('#^(\d{1,4})[/.\-](\d{1,2})[/.\-](\d{1,4})#', $value, $parts)) {
            return $this->dateFromParts((int) $parts[1], (int) $parts[2], (int) $parts[3]);
        }

        /* A month written in words cannot be ambiguous, so anything else is
           left to DateTime - "19 Aug 2025", "August 19, 2025". */
        try {
            $parsed = new \DateTime($value);
        } catch (\Throwable) {
            return null;
        }

        return $parsed->format('Y-m-d');
    }

    /**
     * Put three numbers in the right order, or refuse them.
     *
     * Day before month, as every date in this register is written, with two
     * exceptions that are not a matter of preference but of arithmetic: a
     * leading number above twelve can only be a day, and a middle number
     * above twelve can only be a day, so where one says otherwise it is
     * believed. Anything that is still not a real date is refused rather than
     * rolled forward - 19 as a month used to become the following July, which
     * is worse than no date at all because nobody can see it happened.
     */
    private function dateFromParts(int $first, int $second, int $third): ?string
    {
        /* A four-digit number leads only in ISO order. */
        if ($first > 31) {
            return checkdate($second, $third, $first)
                ? sprintf('%04d-%02d-%02d', $first, $second, $third)
                : null;
        }

        $year = $third < 100 ? 2000 + $third : $third;

        [$day, $month] = $second > 12 ? [$second, $first] : [$first, $second];

        return checkdate($month, $day, $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;
    }

    private function district(string $value): string
    {
        $flat = $this->flatten($value);

        foreach (array_keys($this->districts) as $name) {
            if ($this->flatten($name) === $flat) {
                return $name;
            }
        }

        return $value;
    }

    /** "cat 4", "Category4", "4" all mean Category 4. */
    private function category(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (preg_match('/(\d)/', $value, $m)) {
            return 'Category ' . $m[1];
        }

        return $value;
    }

    private function isBlank(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Identifies one fine within the sheet, for spotting repeats.
     *
     * A letter reference together with the premises it was served on. One
     * letter to one premises is one enforcement decision, however many times
     * the register writes it down - and the register writes a good many of
     * them down twice, with the serial number the only difference.
     *
     * Where no reference was recorded there is nothing to group by, so the
     * visit and the figure stand in for it. Without that fallback every
     * unreferenced row in the file would collapse into one.
     */
    private function fingerprint(array $data): string
    {
        $premises = $this->flatten($data['upi'] ?: $data['owner']);

        if ($data['letter_reference'] !== '') {
            return 'ref|' . $this->flatten($data['letter_reference']) . '|' . $premises;
        }

        return implode('|', [
            'row', $premises, $data['inspection_date'],
            $this->flatten($data['faults']), (string) $data['amount'],
        ]);
    }

    /** A reference of this platform's own, since the sheet carries none. */
    private function reference(FineImport $batch, array $data): string
    {
        return 'PF/' . $batch->id . '/' . substr(sha1($this->fingerprint($data)), 0, 10);
    }

    /**
     * When payment falls due: seven days from the day the letter was issued.
     *
     * The sheet records no deadline of its own, and without one the register
     * cannot order the Recovery Officer's work or call anything overdue.
     */
    private function dueDate(array $data, string $rule): ?string
    {
        /* The register records when the letter was issued for some rows.
           Where it does, the week runs from that, as the letter itself said.
           Elsewhere the inspection date is the only date there is. */
        $from = $data['issued_date'] ?: ($data['submitted_at'] ?: $data['inspection_date']);

        if ($from === null) {
            return null;
        }

        $days = self::PAYMENT_DAYS;

        return match ($rule) {
            'none'        => null,
            'import_plus' => now()->addDays($days)->toDateString(),
            default       => (new \DateTime($from))->modify("+{$days} days")->format('Y-m-d'),
        };
    }
}
