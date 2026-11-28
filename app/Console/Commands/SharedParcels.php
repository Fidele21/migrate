<?php

namespace App\Console\Commands;

use App\Models\Entity;
use App\Models\EntityUpi;
use Illuminate\Console\Command;

/**
 * Every parcel carrying more than one building.
 *
 * A UPI identifies a parcel of land, not a building, and one parcel
 * often carries several buildings in separate occupancy - each
 * inspected on its own and served its own letter. This lists them so
 * the unit can see where that is so, and which of those buildings has
 * no unit label yet.
 *
 * Reports and changes nothing. A label is set by the officer who knows
 * the premises - on the inspection form, on the next visit - not
 * guessed at here.
 *
 * Two kinds of row are worth the unit's attention, and the report marks
 * them:
 *
 *   NEEDS A LABEL  Two buildings on one parcel share a name and neither
 *                  carries a unit label. These are the ones an inspector
 *                  cannot tell apart on the form, so labelling them
 *                  settles it.
 *
 *   SAME BUILDING  One building recorded under two categories - a
 *                  hygiene record and a wastewater record of the same
 *                  hotel, say. Not a fault: each chapter asks its own
 *                  questions of the same premises.
 */
class SharedParcels extends Command
{
    protected $signature = 'premises:shared-parcels
        {--needs-label : Only the parcels where two buildings cannot be told apart}';

    protected $description = 'List parcels carrying more than one building, and which need a unit label';

    public function handle(): int
    {
        $shared = EntityUpi::query()
            ->selectRaw('upi, count(distinct entity_id) as buildings')
            ->groupBy('upi')
            ->havingRaw('count(distinct entity_id) > 1')
            ->orderByDesc('buildings')
            ->get();

        if ($shared->isEmpty()) {
            $this->info('No parcel carries more than one building.');

            return self::SUCCESS;
        }

        $needsLabel = 0;
        $shown      = 0;

        foreach ($shared as $parcel) {
            $buildings = Entity::onParcel($parcel->upi);

            /* Two buildings an inspector could not tell apart on the
               form: one name between them, and no unit label on either.
               This is what findOrCreateFrom now refuses to merge, and
               what a label resolves properly. */
            $ambiguous = $buildings
                ->groupBy(fn (Entity $e) => mb_strtolower(trim($e->name)) . '|' . $e->type_code)
                ->filter(fn ($group) => $group->count() > 1
                    && $group->filter(fn ($e) => ! $e->unit_label)->count() > 1);

            if ($this->option('needs-label') && $ambiguous->isEmpty()) {
                continue;
            }

            if ($ambiguous->isNotEmpty()) {
                $needsLabel++;
            }

            $shown++;

            $this->newLine();
            $this->line('<fg=cyan>' . $parcel->upi . '</>  '
                . $buildings->count() . ' buildings'
                . ($ambiguous->isNotEmpty() ? '  <fg=yellow>NEEDS A LABEL</>' : ''));

            $rows = $buildings->map(function (Entity $e) use ($buildings) {
                /* The same premises under two chapters, rather than two
                   premises. Said so the unit does not go looking for a
                   second building that is not there. */
                $sameName = $buildings
                    ->filter(fn (Entity $o) => $o->id !== $e->id
                        && mb_strtolower(trim($o->name)) === mb_strtolower(trim($e->name)))
                    ->isNotEmpty();

                return [
                    '#' . $e->id,
                    $e->name,
                    $e->unit_label ?: '—',
                    $e->owner ?: '—',
                    $e->type_code,
                    $e->inspections()->count(),
                    $sameName && ! $e->unit_label ? 'same building?' : '',
                ];
            })->all();

            $this->table(
                ['Id', 'Name', 'Unit', 'Owner', 'Category', 'Visits', 'Note'],
                $rows
            );
        }

        $this->newLine();
        $this->line($shown . ' of ' . $shared->count() . ' shared '
            . str('parcel')->plural($shared->count()) . ' listed.');

        if ($needsLabel) {
            $this->warn($needsLabel . ' ' . str('parcel')->plural($needsLabel)
                . ' carry buildings that cannot be told apart by name alone. '
                . 'Set a unit label on the next inspection of each — '
                . 'the Building or unit field on the inspection form.');
        }

        return self::SUCCESS;
    }
}
