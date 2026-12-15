<?php

namespace App\Http\Controllers;

use App\Models\ChecklistTemplate;
use App\Models\Document;
use App\Models\DocumentTransition;
use App\Models\Entity;
use App\Models\EntityUpi;
use App\Models\EntityZoning;
use App\Models\Inspection;
use App\Models\InspectionAnswer;
use App\Models\InspectionPhoto;
use App\Services\AssignedActivities;
use App\Services\PhotoStore;
use App\Services\ProposedFine;
use App\Support\BuildingCategory;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recording, editing and issuing inspections.
 *
 * A draft may be saved part-finished — an inspector often has to stop
 * and return. Completing an inspection requires every checklist item to
 * carry an answer, because an unanswered item is excluded from both the
 * earned and the possible total, which shifts the compliance percentage
 * rather than simply lowering it.
 */
class InspectionController extends Controller
{
    private const MAX_PHOTOS = 3;

    /* ==============================================================
       Drafts
       ============================================================== */

    /**
     * Inspections not yet completed.
     *
     * An inspector sees their own; anyone with district or city-wide
     * viewing rights sees the drafts within their scope, so a supervisor
     * can tell what is outstanding.
     */
    public function drafts(Request $request)
    {
        $user = auth()->user();

        $query = Inspection::with(['entity', 'inspector'])
            ->where('status', 'draft')
            ->orderByDesc('updated_at');

        if ($user->can('inspection.view.all')) {
            // everything
        } elseif ($user->can('inspection.view.district')) {
            $query->where('district_id', $user->district_id);
        } else {
            /* Every draft this officer was on, not only the ones their own
               account saved. Two officers inspect a premises together, one
               of them saves the draft, and both are entitled to finish it -
               but this asked for inspector_id, so the colleague's own
               Drafts screen was empty and the only way to the work was a
               link from somebody else. */
            $query->forOfficer($user);
        }

        if ($code = $request->query('type')) {
            $query->where('type_code', $code);
        }

        return view('inspection.drafts', [
            'drafts' => $query->get(),
            'scope'  => $user->can('inspection.view.all')
                ? 'All districts'
                : ($user->can('inspection.view.district')
                    ? ($user->district?->name ?? 'Your district')
                    : 'Inspections you were on'),
        ]);
    }

    /* ==============================================================
       Showing the form
       ============================================================== */

    public function create(Request $request, string $code)
    {
        $this->authorizeAbility('inspection.create');
        $this->authorizeActivity($code);

        $type  = InspectionTypeController::resolve($code);
        $stage = $request->input('stage');

        /* The kinds of premises a hygiene chapter covers, each with its
           own checklist. A chapter that covers one kind - Chapter II,
           waste treatment - has none, and is served by the ordinary
           single-checklist rule below. */
        $hygieneKinds = self::hygieneKinds($code);

                /* A category inspected in only one way carries no stage. */
        if (! in_array($code, ['construction', 'desk_review', 'waste_water'], true) && ! $hygieneKinds) {
            $stage = null;
        }
        /* Construction carries both, because the officer chooses the
           stage on the form and reloading would discard whatever had
           already been answered. */
                /* Construction and wastewater each carry two, because the
           officer chooses which one applies on the form and reloading
           would discard whatever had already been answered. */
        $templates = $hygieneKinds ? self::hygieneTemplates($code) : match ($code) {
            'construction' => [
                'Substructure'   => ChecklistTemplate::current($code, 'substructure'),
                'Superstructure' => ChecklistTemplate::current($code, 'superstructure'),
            ],
            'waste_water' => [
                'stp'         => ChecklistTemplate::current($code, 'stp'),
                'septic_tank' => ChecklistTemplate::current($code, 'septic_tank'),
            ],

            /* All seven, for the same reason, and it matters more here.
               Choosing the kind of application used to reload the page to
               fetch its checklist, which threw away everything the officer
               had typed - the premises, the dates, the team, the findings,
               and any photographs chosen. The reason given was that seven
               checklists is too many to hold at once; it is 122 items
               against the 70 construction already carries. */
            'desk_review' => collect(array_keys(config('construction.desk_review_kinds', [])))
                ->mapWithKeys(fn ($kind) => [$kind => ChecklistTemplate::current($code, $kind)])
                ->all(),

            default => ['' => ChecklistTemplate::current($code, $stage)],
        };

        $templates = array_filter($templates);
        $template  = collect($templates)->first();

        /* Desk review used to open with no checklist at all, because the
           kind of application was chosen on the form and only then fetched.
           Every kind is now on the page, so the ordinary rule applies to it
           as well: a category with no published checklist is a
           misconfiguration, and saying so beats a form that cannot be
           completed. */
        if (! $template) {
            return view('inspection.no-template', compact('type'));
        }

        $entity = $request->filled('entity')
            ? Entity::with('upis')->find($request->integer('entity'))
            : null;

        return view('inspection.form', [
            'type'       => $type,
            'stage'      => $stage,          // <-- passed to the view
            'template'   => $template?->load('sections.items'),

            /* Both checklists, so the form can show whichever the officer
               chooses under Status of the works. */
            'templates'  => collect($templates)->map(fn ($t) => $t->load('sections.items'))->all(),
            'entity'     => $entity,
            'inspection' => null,
            'answers'    => [],
            'previous'   => null,
            'visitType'  => 'new',
            'action'     => route('inspection.store', $code),
        ]);
    }

    /**
     * The checklist currently in force, as a spreadsheet.
     *
     * The same sections, items, weights and flags shown on the form —
     * taken away to read before a visit, or to hand to someone who
     * does not have an account here, rather than only ever scored on
     * screen.
     */
    public function exportChecklist(ChecklistTemplate $template)
    {
        $template->load('sections.items');

        $stem = $template->type_code . ($template->stage ? '-' . $template->stage : '')
            . '-checklist-v' . $template->version;

        return response()->streamDownload(function () use ($template) {
            $out = fopen('php://output', 'w');

            // Excel reads a file without this as Latin-1.
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [$template->name, 'Version ' . $template->version]);
            fputcsv($out, []);
            fputcsv($out, ['Section', 'Item code', 'Criterion', 'Max score', 'Allows N/A', 'Prohibition']);

            foreach ($template->sections as $section) {
                foreach ($section->items as $item) {
                    fputcsv($out, [
                        trim($section->section_number . ' ' . $section->title),
                        $item->item_code,
                        $item->label,
                        rtrim(rtrim(number_format((float) $item->max_score, 2), '0'), '.'),
                        $item->allows_na ? 'Yes' : 'No',
                        $item->is_prohibition ? 'Yes' : 'No',
                    ]);
                }
            }

            fclose($out);
        }, $stem . '.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    public function followUp(string $code, Entity $entity)
    {
        $this->authorizeAbility('inspection.followup');
        $this->authorizeActivity($code);

        $type  = InspectionTypeController::resolve($code);
        $stage = request()->input('stage');

        $hygieneKinds = self::hygieneKinds($code);

    if (! in_array($code, ['construction', 'desk_review', 'waste_water'], true) && ! $hygieneKinds) {
            $stage = null;
        }



        /* A follow-up offers both stages: the works may have moved from
           substructure to superstructure since the last visit, which is
           often why the officer has returned. */
        $templates = $hygieneKinds ? self::hygieneTemplates($code) : match ($code) {
            'construction' => [
                'Substructure'   => ChecklistTemplate::current($code, 'substructure'),
                'Superstructure' => ChecklistTemplate::current($code, 'superstructure'),
            ],
            'waste_water' => [
                'stp'         => ChecklistTemplate::current($code, 'stp'),
                'septic_tank' => ChecklistTemplate::current($code, 'septic_tank'),
            ],

            /* All seven, for the same reason, and it matters more here.
               Choosing the kind of application used to reload the page to
               fetch its checklist, which threw away everything the officer
               had typed - the premises, the dates, the team, the findings,
               and any photographs chosen. The reason given was that seven
               checklists is too many to hold at once; it is 122 items
               against the 70 construction already carries. */
            'desk_review' => collect(array_keys(config('construction.desk_review_kinds', [])))
                ->mapWithKeys(fn ($kind) => [$kind => ChecklistTemplate::current($code, $kind)])
                ->all(),

            default => ['' => ChecklistTemplate::current($code, $stage)],
        };

        $templates = array_filter($templates);
        $template  = collect($templates)->first();

        if (! $template) {
            return view('inspection.no-template', compact('type'));
        }

        $previous = $entity->inspections()->where('status', 'completed')->first();

        $answers = $previous
            ? $previous->answers->keyBy('item_id')
                ->map(fn ($a) => ['status' => $a->status, 'comment' => $a->comment])->all()
            : [];

        return view('inspection.form', [
            'type'       => $type,
            'stage'      => $stage,
            'template'   => $template?->load('sections.items'),
            'templates'  => collect($templates)->map(fn ($t) => $t->load('sections.items'))->all(),
            'entity'     => $entity->load('upis'),
            'inspection' => null,
            'answers'    => $answers,
            'previous'   => $previous,
            'visitType'  => 'followup',
            'action'     => route('inspection.store', $code),
        ]);
    }

        public function edit(Inspection $inspection)
    {
        $this->authorizeEdit($inspection);
        $inspection->load(['entity.upis', 'template.sections.items', 'answers', 'photos', 'team']);
        $inspection->load('faults.fault');

        $code = $inspection->type_code;

        $templates = null;
        $template  = $inspection->template;

        /* An inspection with no template attached — every wastewater
           record made before the real checklist existed — is offered
           the same choice a new inspection gets, rather than being
           permanently stuck with no checklist. Choosing a system now
           and answering it gives the record a genuine score going
           forward, the same as if it had been created today. */
        if (! $template && in_array($code, ['construction', 'waste_water'], true)) {
            $templates = match ($code) {
                'construction' => [
                    'Substructure'   => ChecklistTemplate::current($code, 'substructure'),
                    'Superstructure' => ChecklistTemplate::current($code, 'superstructure'),
                ],
                'waste_water' => [
                    'stp'         => ChecklistTemplate::current($code, 'stp'),
                    'septic_tank' => ChecklistTemplate::current($code, 'septic_tank'),
                ],
            };
            $templates = array_filter($templates);
            $template  = collect($templates)->first();
        }

        return view('inspection.form', [
            'type'       => InspectionTypeController::resolve($code),
            'template'   => $template ? $template->load('sections.items') : null,
            'templates'  => $templates
                ? collect($templates)->map(fn ($t) => $t->load('sections.items'))->all()
                : null,
            'entity'     => $inspection->entity,
            'inspection' => $inspection,
            'answers'    => $inspection->answers->keyBy('item_id')
                                ->map(fn ($a) => ['status' => $a->status, 'comment' => $a->comment])->all(),
            'previous'   => $inspection->previous,
            'visitType'  => $inspection->visit_type,
            'action'     => route('inspection.update', $inspection),
        ]);
    }
    /**
     * Keep the proposed fine in step with the faults.
     *
     * Deferred to the service, because two things now raise it: an edit
     * to the inspection, and the Director's signature sealing the report.
     * Kept here, the signing controller would have had to reach into this
     * one for it.
     */
    private function syncProposedFine(Inspection $inspection): void
    {
        app(ProposedFine::class)->sync($inspection);
    }

    /* ==============================================================
       Saving
       ============================================================== */

    public function store(Request $request, string $code)
    {
        
        $this->authorizeAbility('inspection.create');
        $this->authorizeActivity($code);

        $data  = $this->validated($request, $code);
        $stage = $data['stage'] ?? null;

        if ($code !== 'construction') {
            $stage = null;
        }

        /* The stage is the status of the works, chosen on the checklist
           rather than before it. Required here even though opening the
           form is not: answers with no checklist cannot be scored. */
        if ($code === 'construction') {
            $stage = strtolower(trim((string) $request->input('building_status')));

            abort_unless(
                in_array($stage, ['substructure', 'superstructure'], true),
                422,
                'Choose whether the works are substructure or superstructure.'
            );
        }
        if ($code === 'desk_review') {
            $stage = $request->input('stage');

            abort_unless(
                array_key_exists((string) $stage, config('construction.desk_review_kinds', [])),
                422,
                'Choose the kind of application being reviewed.'
            );
        }
        if ($code === 'waste_water') {
            $stage = strtolower(trim((string) $request->input('wastewater_system_type')));

            abort_unless(
                in_array($stage, ['stp', 'septic_tank'], true),
                422,
                'Choose whether the system is a sewage treatment plant or a septic tank.'
            );
        }
        /* A hygiene chapter that covers several kinds of premises serves
           a checklist for each, and the kind is chosen on the form. A
           chapter covering one kind leaves the stage null and is served
           by its single checklist. */
        if ($hygieneKinds = self::hygieneKinds($code)) {
            $stage = $request->input('stage');

            abort_unless(
                in_array((string) $stage, $hygieneKinds, true),
                422,
                'Choose the kind of premises being inspected.'
            );
        }

        $template = ChecklistTemplate::current($code, $stage);
        abort_unless($template, 404, 'No published checklist for this category and stage.');

        $this->requireEveryItemAnswered($request, $template);
        $this->requireATeam($request);

        return DB::transaction(function () use ($request, $data, $code, $stage, $template) {

            $upis    = $this->cleanUpis($request->input('upis', []));
            $zonings = $this->cleanZonings($request->input('zonings', []));

            $entity = Entity::findOrCreateFrom([
                /* Which building on the parcel, and whether the officer
                   named one already recorded there. Without these a
                   second building on a known parcel was taken for the
                   first and overwrote it. */
                'entity_id'  => $data['entity_id']  ?? null,
                'unit_label' => $data['unit_label'] ?? null,

                'type_code' => $code,
                'name'      => $data['name'],
                'upi'       => $upis->first(),
                'owner'     => $data['owner'],
                'telephone' => $data['telephone'],
                'email'     => $data['email'] ?? null,
                'use_type'  => $data['use_type'],
                /* The first code chosen. The whole set goes to
                   entity_zonings just below; this column keeps the
                   primary so every existing reader is untouched. */
                'zoning'    => $zonings->first(),

                'district'  => $data['district'],
                'sector'    => $data['sector'],
                'cell'      => $data['cell'],
                'latitude'  => $data['latitude']  ?? null,
                'longitude' => $data['longitude'] ?? null,
            ]);

            $this->saveUpis($entity, $upis);
            $this->saveZonings($entity, $zonings);

            // Clash check (unchanged)
            $clash = Inspection::where('entity_id', $entity->id)
                ->where('type_code', $code)
                ->when($stage, function ($query) use ($stage) {
                    /* A substructure and a superstructure visit on the
                       same day are two inspections, not a duplicate. The
                       same holds for two kinds of desk review. */
                    $query->where('stage', $stage);
                })
                ->whereDate('inspection_date', $data['inspection_date'])
                ->first();

            if ($clash) {
                if ($clash->status === 'draft' && $clash->conductedBy($request->user())) {
                    return redirect()
                        ->route('inspection.edit', $clash)
                        ->with('warning',
                            'You had already begun an inspection of ' . $entity->name
                            . ' on ' . $clash->inspection_date->format('j F Y')
                            . '. It has been opened here so you can finish it rather than start again.');
                }

                return redirect()
                    ->route('inspection.show', $clash)
                    ->with('warning',
                        $entity->name . ' was already inspected on '
                        . $clash->inspection_date->format('j F Y')
                        . ' by ' . $clash->inspector_name
                        . ($clash->status === 'completed'
                            ? ', scoring ' . round((float) $clash->compliance, 1) . '%'
                            : ' and is still in draft')
                        . '. A premises may be inspected once a day for each category. '
                        . 'If a further visit took place, record it under a different date.');
            }

            $inspection = Inspection::create([
                'entity_id'              => $entity->id,
                /* Wastewater has no checklist, so no template to reference —
                   null here is correct, not a missing lookup. */
                'template_id'            => $template?->id,
                'type_code'              => $code,
                'stage'                  => $stage,
                'inspection_date'        => $data['inspection_date'],
                'visit_type'             => $request->input('visit_type') === 'followup' ? 'followup' : 'new',
                'previous_inspection_id' => $request->integer('previous_inspection_id') ?: null,
                'visit_number'           => $entity->inspections()->count() + 1,
                'status'                 => $request->input('action') === 'complete' ? 'completed' : 'draft',
                'inspector_id'           => auth()->id(),
                'inspector_name'         => auth()->user()->name,
                /* Where the premises is, not where the officer is based.
                   Set from the inspector's account, a Kicukiro officer
                   recording a Gasabo site filed it under Kicukiro — and
                   the report, letter and fine all inherited it, routing
                   them to a Director with no authority over the site. */
                'district_id'            => \App\Models\District::where('name', $entity->district)->value('id')
                                            ?? auth()->user()->district_id,
                'observations'           => $data['observations']    ?? null,
                'recommendations'        => $data['recommendations'] ?? null,
                'decision'               => $data['decision']        ?? null,
                /* When the decision on this row was made, and by whom.
                   Dated because the One Stop Center's answer to a
                   refused file answers the finding that stood in front
                   of it - see Inspection::scopeAnsweredSinceDecision().
                   Undated where nothing was decided, which is the state
                   a desk review goes back to its reviewer in. */
                'decided_at'             => ($data['decision'] ?? null) ? now() : null,
                'decided_by'             => ($data['decision'] ?? null) ? auth()->id() : null,
                /* Whether this premises owes a letter, where the team
                   were asked. Null where they were not, which
                   Inspection::letterIsRequired() reads as owing one -
                   so it is cleared rather than kept when the decision
                   changes to one that answers the question itself. See
                   letterAnswer(). */
                'letter_required'        => $this->letterAnswer($request, $code),

                'application_number' => $data['application_number'] ?? null,
                'permit_issued_on'   => $data['permit_issued_on']   ?? null,
                'reviewed_on'        => $data['reviewed_on']        ?? null,

                /* The particulars of a construction site. Validated and
                   fillable is not enough: this array names its fields, so
                   anything absent from it is quietly discarded — which is
                   how five inspections were recorded with no permit
                   number and no building category. */
                'permit_number'     => $data['permit_number']     ?? null,
                'permit_expiry'     => $data['permit_expiry']     ?? null,
                'contractor'        => $data['contractor']        ?? null,
                'supervisor'        => $data['supervisor']        ?? null,
                'building_status'   => $data['building_status']   ?? null,
                'dwelling_unit'     => $data['dwelling_unit']     ?? null,
                'has_physical_plan' => $data['has_physical_plan'] ?? null,
                'building_category' => $data['building_category'] ?? null,
                                'on_main_corridor' => $data['on_main_corridor'] ?? null,
                'corridor_road'    => $data['corridor_road']    ?? null,

                'occupation_permit_number'      => $data['occupation_permit_number']      ?? null,
                'occupation_permit_year'        => $data['occupation_permit_year']        ?? null,
                'manager_name'                  => $data['manager_name']                  ?? null,
                'manager_telephone'             => $data['manager_telephone']             ?? null,
                'wastewater_system_type'        => $data['wastewater_system_type']        ?? null,
                'wastewater_system_type_other'  => $data['wastewater_system_type_other']  ?? null,
                'stp_type'                      => $data['stp_type']                      ?? null,
                'stp_type_other'                => $data['stp_type_other']                ?? null,
                'design_capacity_m3'            => $data['design_capacity_m3']            ?? null,
                'population_served'             => $data['population_served']             ?? null,
                'water_consumption_m3'          => $data['water_consumption_m3']          ?? null,
                'year_constructed'              => $data['year_constructed']              ?? null,
                'last_maintenance_date'         => $data['last_maintenance_date']         ?? null,
                'last_desludging_date'          => $data['last_desludging_date']          ?? null,
                'desludging_frequency'          => $data['desludging_frequency']          ?? null,
                'operational_status'            => $data['operational_status']            ?? null,
                'stp_general_condition'         => $data['stp_general_condition']         ?? null,
                'effluent_test_date'            => $data['effluent_test_date']            ?? null,
                'laboratory_name'               => $data['laboratory_name']               ?? null,
                'final_discharge_point'         => $data['final_discharge_point']         ?? null,
                'septic_tank_type'              => $data['septic_tank_type']              ?? null,
                'septic_chamber_count'          => $data['septic_chamber_count']          ?? null,
                'septic_tank_material'          => $data['septic_tank_material']          ?? null,
                'septic_tank_capacity'          => $data['septic_tank_capacity']          ?? null,
                'septic_year_installed'         => $data['septic_year_installed']         ?? null,
                'distance_to_foundation_m'      => $data['distance_to_foundation_m']      ?? null,
                'septic_tank_location'          => $data['septic_tank_location']          ?? null,
                'absorption_field_condition'    => $data['absorption_field_condition']    ?? null,
                'effluent_disposal_method'      => $data['effluent_disposal_method']      ?? null,
                'desludging_provider'           => $data['desludging_provider']           ?? null,
                'tank_adequacy'                 => $data['tank_adequacy']                 ?? null,
                'septic_observations'           => $data['septic_observations']           ?? null,
                'non_compliances'               => $data['non_compliances']               ?? null,
                'non_compliances_other'         => $data['non_compliances_other']         ?? null,
                'key_findings'                  => $data['key_findings']                  ?? null,
                'environmental_risks'           => $data['environmental_risks']           ?? null,
                'wastewater_compliance_status'  => $data['wastewater_compliance_status']  ?? null,
                'decision_taken'                => $data['decision_taken']                ?? null,
                'wastewater_fine_amount'        => $data['wastewater_fine_amount']        ?? null,
                'wastewater_compliance_deadline'=> $data['wastewater_compliance_deadline']?? null,
                'wastewater_followup_date'      => $data['wastewater_followup_date']      ?? null,
            ]);
            $this->saveAnswers($inspection, $request->input('answers', []));
            $this->saveFaults($request, $inspection);
            $this->saveTeam($inspection, $request->input('team', []));
            $this->savePhotos($inspection, $request);
            $inspection->recalculate();
            $this->syncProposedFine($inspection);

            return redirect()->route('inspection.show', $inspection)
                ->with('status', 'Inspection saved for ' . $entity->name . '.');
        });
    }

    public function update(Request $request, Inspection $inspection)
    {
        $this->authorizeEdit($inspection);
        \Log::info('WASTEWATER DEBUG', [
            'has_field'   => $request->has('wastewater_system_type'),
            'raw_input'   => $request->input('wastewater_system_type'),
            'raw_type'    => gettype($request->input('wastewater_system_type')),
            'all_ww_keys' => collect($request->all())->keys()->filter(fn ($k) => str_contains($k, 'wastewater'))->all(),
        ]);

        /* update() takes no $code — the inspection already knows what
           category it belongs to, and that is what decides whether
           zoning is required, same rule as when it was first created. */
        
       $data = $this->validated($request, $inspection->type_code);

        /* An inspection with no template attached — an old wastewater
           record made before the checklist existed, and not yet given
           one via edit() — has nothing to check every item against.
           Skipped here; edit() offers the real choice, and once a
           system type is chosen and the checklist answered, template_id
           is set and this check applies normally from then on. */
                if ($inspection->template) {
            $this->requireEveryItemAnswered($request, $inspection->template);
        }

        $this->requireATeam($request);

        /* An old wastewater record with no template yet gets one now,
           from whichever system type was chosen on this edit — the same
           choice a new inspection makes, just happening for the first
           time here instead of at creation. Once set, this never runs
           again for this record: template_id is written once, the same
           way every other category's is decided only at creation and
           never revisited by an edit. */
        $newTemplateId = null;

        if ($inspection->type_code === 'waste_water' && ! $inspection->template_id) {
            $stage = strtolower(trim((string) $request->input('wastewater_system_type')));

            abort_unless(
                in_array($stage, ['stp', 'septic_tank'], true),
                422,
                'Choose whether the system is a sewage treatment plant or a septic tank.'
            );

            $newTemplateId = ChecklistTemplate::current('waste_water', $stage)?->id;
        }

        return DB::transaction(function () use ($request, $data, $inspection, $newTemplateId) {

            $upis    = $this->cleanUpis($request->input('upis', []));
            $zonings = $this->cleanZonings($request->input('zonings', []));
            $entity  = $inspection->entity;

            $entity->fill([
                'name'      => $data['name'],

                /* Named here as well as at creation, so an edit can
                   correct or add the unit label without the record
                   losing it. An edit only ever touches the building this
                   inspection already belongs to - it never re-matches,
                   so it cannot stray onto a neighbour on the parcel.

                   A blank field keeps whatever is recorded rather than
                   erasing it: the label is how two buildings on one
                   parcel are told apart, and losing it would put them
                   back to being one record. */
                'unit_label' => trim((string) ($data['unit_label'] ?? '')) !== ''
                    ? $data['unit_label']
                    : $entity->unit_label,

                'upi'       => $upis->first(),
                'owner'     => $data['owner'],
                'telephone' => $data['telephone'],
                'email'     => $data['email'] ?? null,
                'use_type'  => $data['use_type'],
                'zoning'    => $zonings->first() ?: $entity->zoning,

                'district'  => $data['district'],
                'sector'    => $data['sector'],
                'cell'      => $data['cell'],
                'latitude'  => $data['latitude']  ?? $entity->latitude,
                'longitude' => $data['longitude'] ?? $entity->longitude,
            ])->save();

            $this->saveUpis($entity, $upis);
            $this->saveZonings($entity, $zonings);

                        $inspection->fill([
                'inspection_date' => $data['inspection_date'],
                'observations'    => $data['observations']    ?? null,
                'recommendations' => $data['recommendations'] ?? null,
                'decision'        => $data['decision']        ?? null,
                /* Re-dated whenever the decision changes and left alone
                   where it does not, so an edit that corrects a typo in
                   the observations does not read as a fresh decision and
                   put an answered file back on the Center's worklist.
                   See Inspection::scopeAnsweredSinceDecision(). */
                'decided_at'      => $this->decisionDate($inspection, $data['decision'] ?? null),
                'decided_by'      => ($data['decision'] ?? null)
                                     ? ($this->decisionChanged($inspection, $data['decision'])
                                         ? auth()->id()
                                         : $inspection->decided_by ?? auth()->id())
                                     : null,
                /* Rewritten on every edit, not merged: an edit that
                   moves the decision from a plain Incompliant to a fine
                   closes the question, and a waiver left standing
                   underneath it would read as the team having waived a
                   letter that serves the fine. See letterAnswer(). */
                'letter_required' => $this->letterAnswer($request, $inspection->type_code),
                'status'          => $request->input('action') === 'complete' ? 'completed' : $inspection->status,

                /* Named here as well as on creation, or editing would
                   clear what was entered when the record was made. */
                'permit_number'      => $data['permit_number']      ?? $inspection->permit_number,
                'permit_expiry'      => $data['permit_expiry']      ?? $inspection->permit_expiry,
                'contractor'         => $data['contractor']         ?? $inspection->contractor,
                'supervisor'         => $data['supervisor']         ?? $inspection->supervisor,
                'building_status'    => $data['building_status']    ?? $inspection->building_status,
                'dwelling_unit'      => $data['dwelling_unit']      ?? $inspection->dwelling_unit,
                'has_physical_plan'  => $data['has_physical_plan']  ?? $inspection->has_physical_plan,
                'building_category'  => $data['building_category']  ?? $inspection->building_category,
                'on_main_corridor'   => $data['on_main_corridor']   ?? $inspection->on_main_corridor,
                'corridor_road'      => $data['corridor_road']      ?? $inspection->corridor_road,
                'application_number' => $data['application_number'] ?? $inspection->application_number,
                'permit_issued_on'   => $data['permit_issued_on']   ?? $inspection->permit_issued_on,
                'reviewed_on'        => $data['reviewed_on']        ?? $inspection->reviewed_on,
                
                
                'template_id' => $newTemplateId ?? $inspection->template_id,

                'wastewater_system_type' => tap($data['wastewater_system_type'] ?? $inspection->wastewater_system_type, function ($v) use ($data) {
                    \Log::info('WASTEWATER DEBUG 2', [
                        'data_has_key' => array_key_exists('wastewater_system_type', $data),
                        'data_value'   => $data['wastewater_system_type'] ?? 'MISSING FROM DATA',
                        'about_to_write' => $v,
                    ]);
                }),

                'occupation_permit_number'      => $data['occupation_permit_number']      ?? $inspection->occupation_permit_number,
                

                /* Written only the first time an old wastewater record
                   is given a checklist — every subsequent edit leaves
                   it exactly as it already is. */
                'template_id' => $newTemplateId ?? $inspection->template_id,

                'occupation_permit_number'      => $data['occupation_permit_number']      ?? $inspection->occupation_permit_number,
                'occupation_permit_year'        => $data['occupation_permit_year']        ?? $inspection->occupation_permit_year,
                'manager_name'                  => $data['manager_name']                  ?? $inspection->manager_name,
                'manager_telephone'             => $data['manager_telephone']             ?? $inspection->manager_telephone,
                'wastewater_system_type'        => $data['wastewater_system_type']        ?? $inspection->wastewater_system_type,
                'wastewater_system_type_other'  => $data['wastewater_system_type_other']  ?? $inspection->wastewater_system_type_other,
                'stp_type'                      => $data['stp_type']                      ?? $inspection->stp_type,
                'stp_type_other'                => $data['stp_type_other']                ?? $inspection->stp_type_other,
                'design_capacity_m3'            => $data['design_capacity_m3']            ?? $inspection->design_capacity_m3,
                'population_served'             => $data['population_served']             ?? $inspection->population_served,
                'water_consumption_m3'          => $data['water_consumption_m3']          ?? $inspection->water_consumption_m3,
                'year_constructed'              => $data['year_constructed']              ?? $inspection->year_constructed,
                'last_maintenance_date'         => $data['last_maintenance_date']         ?? $inspection->last_maintenance_date,
                'last_desludging_date'          => $data['last_desludging_date']          ?? $inspection->last_desludging_date,
                'desludging_frequency'          => $data['desludging_frequency']          ?? $inspection->desludging_frequency,
                'operational_status'            => $data['operational_status']            ?? $inspection->operational_status,
                'stp_general_condition'         => $data['stp_general_condition']         ?? $inspection->stp_general_condition,
                'effluent_test_date'            => $data['effluent_test_date']            ?? $inspection->effluent_test_date,
                'laboratory_name'               => $data['laboratory_name']               ?? $inspection->laboratory_name,
                'final_discharge_point'         => $data['final_discharge_point']         ?? $inspection->final_discharge_point,
                'septic_tank_type'              => $data['septic_tank_type']              ?? $inspection->septic_tank_type,
                'septic_chamber_count'          => $data['septic_chamber_count']          ?? $inspection->septic_chamber_count,
                'septic_tank_material'          => $data['septic_tank_material']          ?? $inspection->septic_tank_material,
                'septic_tank_capacity'          => $data['septic_tank_capacity']          ?? $inspection->septic_tank_capacity,
                'septic_year_installed'         => $data['septic_year_installed']         ?? $inspection->septic_year_installed,
                'distance_to_foundation_m'      => $data['distance_to_foundation_m']      ?? $inspection->distance_to_foundation_m,
                'septic_tank_location'          => $data['septic_tank_location']          ?? $inspection->septic_tank_location,
                'absorption_field_condition'    => $data['absorption_field_condition']    ?? $inspection->absorption_field_condition,
                'effluent_disposal_method'      => $data['effluent_disposal_method']      ?? $inspection->effluent_disposal_method,
                'desludging_provider'           => $data['desludging_provider']           ?? $inspection->desludging_provider,
                'tank_adequacy'                 => $data['tank_adequacy']                 ?? $inspection->tank_adequacy,
                'septic_observations'           => $data['septic_observations']           ?? $inspection->septic_observations,
                'non_compliances'               => $data['non_compliances']               ?? $inspection->non_compliances,
                'non_compliances_other'         => $data['non_compliances_other']         ?? $inspection->non_compliances_other,
                'key_findings'                  => $data['key_findings']                  ?? $inspection->key_findings,
                'environmental_risks'           => $data['environmental_risks']           ?? $inspection->environmental_risks,
                'wastewater_compliance_status'  => $data['wastewater_compliance_status']  ?? $inspection->wastewater_compliance_status,
                'decision_taken'                => $data['decision_taken']                ?? $inspection->decision_taken,
                'wastewater_fine_amount'        => $data['wastewater_fine_amount']        ?? $inspection->wastewater_fine_amount,
                'wastewater_compliance_deadline'=> $data['wastewater_compliance_deadline']?? $inspection->wastewater_compliance_deadline,
                'wastewater_followup_date'      => $data['wastewater_followup_date']      ?? $inspection->wastewater_followup_date,
            ])->save();

            $this->saveAnswers($inspection, $request->input('answers', []));

            /* The faults the officer selected on this edit. Left out here,
               an edit threw them away: ticking a fault did nothing and
               unticking one left it on the record. The fine could not move
               either, because it was recomputed from faults that had never
               changed.

               After the inspection itself is saved, so the sanctions are
               priced against the building category just chosen. */
            $this->saveFaults($request, $inspection);

            $this->saveTeam($inspection, $request->input('team', []));
            $this->savePhotos($inspection, $request);
            $inspection->recalculate();
            $this->syncProposedFine($inspection);
            return redirect()->route('inspection.show', $inspection)
                ->with('status', 'Inspection updated.');
        });
    }

    /* ==============================================================
       Viewing and export
       ============================================================== */

    public function show(Inspection $inspection)
    {
        $inspection->load([
            'entity.upis', 'template.sections.items', 'answers', 'team', 'inspector', 'photos',
        ]);

        $history = $inspection->entity->inspections;
        $prev    = $history->firstWhere('visit_number', $inspection->visit_number - 1);

        return view('inspection.show', [
            'inspection'      => $inspection,
            'answers'         => $inspection->answers->keyBy('item_id'),
            'canEdit'         => $this->canEdit($inspection),
            'history'         => $history,
            'previousCompare' => $prev
                ? (float) $inspection->compliance - (float) $prev->compliance
                : null,
        ]);
    }

    /**
     * Download the report as a Word document.
     *
     * Produced as Word-flavoured HTML rather than through a library, so
     * it needs no additional dependency on a host where proc_open is
     * disabled. Word opens it, renders it, and allows it to be edited
     * and re-saved as .docx.
     */
    /**
     * The report as it will be signed, in the browser.
     *
     * An officer signs on the inspection screen, but the thing sealed and
     * signed is the document - and until now the two looked nothing alike,
     * because the screen and the report are separate templates and the first
     * sight of the document came after downloading it. Somebody should be
     * looking at what they are signing while they sign it.
     *
     * Unsigned: it is a preview of the layout and contents, not a copy of the
     * sealed file. Once sealed, the sealed file itself is shown instead, so
     * this never becomes a second version of a signed report.
     */
    public function preview(Inspection $inspection, \App\Services\ReportPdf $pdf,
                            \App\Services\ReportSealer $sealer)
    {
        /* Reachable by any signed-in officer, as the Word download already is.
           Not a decision taken here: making report access role-scoped is a
           separate change that should cover both, not one of them. */
        $report = $inspection->report();

        if ($report?->isSealedToFile() && ($sealed = $sealer->bytes($report)) !== null) {
            /* Served as whatever it actually is. A report sealed before the
               artefact became a PDF holds Word-flavoured HTML, and calling
               that application/pdf is how a viewer ends up saying only that
               something went wrong. */
            $media = $report->sealedMedia();

            return response($sealed, 200, [
                'Content-Type'        => $media['mime'],
                'Content-Disposition' => ($media['extension'] === 'pdf' ? 'inline' : 'attachment')
                                         . '; filename="report-' . $inspection->id . '.'
                                         . $media['extension'] . '"',
            ]);
        }

        return response($pdf->build($inspection), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="report-preview-' . $inspection->id . '.pdf"',
        ]);
    }

    public function word(Inspection $inspection, \App\Services\ReportRenderer $renderer,
                         \App\Services\ReportSealer $sealer)
    {
        /* A sealed report is served from the file that was signed, never
           re-rendered. Re-rendering would produce a document that resembles
           what was signed without being it, and the signature travelling with
           it would then fail against the very report it belongs to. */
        $report = $inspection->report();

        if ($report?->isSealedToFile() && ($bytes = $sealer->bytes($report)) !== null) {
            $media = $report->sealedMedia();

            return response($bytes, 200, [
                'Content-Type'        => $media['mime'],
                'Content-Disposition' => 'attachment; filename="'
                                         . $renderer->filename($inspection, $media['extension'])
                                         . '"',
            ]);
        }

        $inspection->load(['entity.upis', 'template.sections.items', 'answers', 'team', 'photos']);

        $filename = 'Inspection-Report-'
            . preg_replace('/[^A-Za-z0-9]+/', '-', $inspection->entity->name) . '-'
            . $inspection->inspection_date->format('Y-m-d') . '.doc';

        /* The Director who covers the premises, not the one who covers
           the inspector. district_id on the inspection is the officer's
           own — so a Kicukiro inspector recording a Nyarugenge site had
           Kicukiro's Director named above the words "Nyarugenge District".
           A report signed on that basis would be wrong on its face.
        $director = \App\Models\User::whereHas('roles', fn ($q) =>
                $q->where('name', 'Director of Inspection'))
            ->where('is_active', true)
            ->get()
            ->first(fn ($u) => $u->coversDistrict($inspection->entity->district));*/
        
        $director = \App\Models\User::whereHas('roles', fn ($q) =>
                $q->where('name', 'Director of Inspection'))
            ->where('is_active', true)
            ->get()
            ->first(fn ($u) => $u->coversDistrict($inspection->district_id));
        $inspection->load('faults.fault');

        $html = view('inspection.report-word', [
            'inspection' => $inspection,
            'answers'    => $inspection->answers->keyBy('item_id'),
            'history'    => $inspection->entity->inspections,
            'director'   => $director,
        ])->render();

        return response($html, 200, [
            'Content-Type'        => 'application/msword; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
    
        /**
     * Faults found at the inspection.
     *
     * The amount and the action are copied from the schedule as it stands
     * today. The schedule may be amended; what was found and what was set
     * against it on the day must not change with it.
     *
     * Nothing here raises a fine. These are findings, like every other
     * finding on this platform: the consequence follows the sealed report
     * and the letter.
     */
    private function saveFaults(Request $request, Inspection $inspection): void
    {
        /* Asked of the model, so this and the panel that offers the
           faults cannot disagree. Widening one without the other would
           have meant an officer selecting faults that were then dropped
           without a word. */
        if (! \App\Models\Fault::recordableFor($inspection->type_code)) {
            return;
        }

        $submitted = collect($request->input('faults', []))
            ->filter(fn ($f) => ! empty($f['selected']));

        $inspection->faults()->whereNotIn('fault_id', $submitted->keys())->delete();

        foreach ($submitted as $faultId => $f) {
            $fault = \App\Models\Fault::with('sanctions')->find($faultId);
            if (! $fault) continue;

            /* Where the sanction turns on a road class or a protected
               area the officer chooses it; otherwise it follows the
               building category recorded above. */
            $scope = $f['scope'] ?? $inspection->building_category;

            $sanction = $fault->sanctionFor($scope);

            $inspection->faults()->updateOrCreate(
                ['fault_id' => $fault->id],
                [
                    'fault_sanction_id' => $sanction?->id,
                    'scope'             => $sanction?->scope ?? $scope,
                    'amount'            => $sanction?->amount,
                    'action'            => $sanction?->action,
                    'note'              => $f['note'] ?? null,
                    'recorded_by'       => auth()->id(),
                ]
            );
        }
    }

    /* ==============================================================
       Hygiene chapters
       ==============================================================

       A chapter of the City of Kigali hygiene instructions is one
       inspection type, and the kinds of premises it covers each carry
       their own checklist in the stage column - a restaurant is not
       judged by the questions asked of a prison.

       Read from config rather than listed here, so that adding a chapter
       or a kind is an entry in config/hygiene.php and a seeder, with no
       change to this controller. */

    /** The kinds of premises a hygiene chapter covers, or none. */
    private static function hygieneKinds(string $code): array
    {
        return array_keys(config('hygiene.chapters.' . $code . '.kinds', []));
    }

    /** One published checklist per kind, keyed by the kind. */
    private static function hygieneTemplates(string $code): array
    {
        return collect(self::hygieneKinds($code))
            ->mapWithKeys(fn ($kind) => [$kind => ChecklistTemplate::current($code, $kind)])
            ->all();
    }

    /** Every hygiene kind in every chapter, for validation. */
    private static function allHygieneKinds(): array
    {
        return collect(config('hygiene.chapters', []))
            ->flatMap(fn ($chapter) => array_keys($chapter['kinds'] ?? []))
            ->all();
    }

    /* ==============================================================
       Validation
       ============================================================== */
    private function validated(Request $request, string $code): array
    {
        return $request->validate([
            'name'            => ['required', 'string', 'max:200'],

            /* Which building on the parcel this is. A UPI identifies a
               parcel, and one parcel may carry several buildings in
               separate occupancy - so where it does, this is what tells
               them apart: a house number, a block, a floor, a shop
               number, whatever the inspector uses on the ground.
               Optional, because most parcels carry one building and
               asking for a label there would be noise. */
            'unit_label'      => ['nullable', 'string', 'max:120'],

            /* Set when the officer picked a building already recorded on
               this parcel, rather than describing a new one. Honoured
               over any matching: it is the one case where which building
               is meant is not a guess. */
            'entity_id'       => ['nullable', 'integer', 'exists:entities,id'],

            'inspection_date' => ['required', 'date', 'before_or_equal:today'],
            /* Construction has two stages, desk review seven kinds, and
               a hygiene chapter one per kind of premises it covers. They
               all live in the same column. */
            'stage' => ['nullable', 'in:' . implode(',', array_merge(
                ['substructure', 'superstructure'],
                array_keys(config('construction.desk_review_kinds', [])),
                self::allHygieneKinds(),
            ))],
            'owner'           => ['required', 'string', 'max:160'],
            'telephone'       => ['required', 'string', 'max:40'],
            /* Optional. Many premises have no address to give - a small
               shop, a plot with nothing built on it yet - and nothing is
               ever sent to it: the column is displayed and no more, and
               enforcement letters go out on paper. Requiring it meant an
               officer inventing one to get past the form, which is worse
               than a blank. */
            'email'           => ['nullable', 'email', 'max:180'],
            /* Every other category zones a premises as part of what is
               being judged. A wastewater inspection is not a zoning
               judgement, and the paper form this follows does not ask
               for it — required everywhere else, not here. */
            /* A premises may span more than one zoning: a plot is zoned
               by the Master Plan and a premises can sit across a
               boundary - a commercial frontage on a residential street,
               a yard reaching into a wetland buffer. At least one is
               required, as a single zoning always was.

               Codes are checked against config/zoning.php rather than
               taken on trust, so what is recorded is always an official
               category. entities.zoning keeps the first of them, so
               every existing reader is untouched. */
            'zonings'         => ['required', 'array', 'min:1', 'max:6'],
            'zonings.*'       => ['required', 'string', Rule::in(EntityZoning::codes())],
            'use_type'        => ['required', 'string', 'max:120'],
            'district'        => ['required', 'string', 'max:60'],
            'sector'          => ['required', 'string', 'max:60'],
            'cell'            => ['required', 'string', 'max:60'],

            /* Where the premises actually stands, and required to
               complete.

               A parcel number locates a plot on paper; the coordinates
               locate the building an officer stood in front of, which is
               the only record of that once the visit is over. Several
               buildings on one parcel share a UPI and do not share a
               position, so on a shared parcel this is the one fact that
               says which building was seen.

               Required to complete rather than to save: a device that
               cannot get a fix indoors must not cost the officer the
               draft they have been filling in. The bounds are Kigali's,
               so a mistyped figure is refused rather than recorded. */
            'latitude'  => ['required_if:action,complete', 'nullable', 'numeric', 'between:-2.6,-1.4'],
            'longitude' => ['required_if:action,complete', 'nullable', 'numeric', 'between:29.4,30.7'],

            'upis'            => ['required', 'array', 'min:1', 'max:6'],
            'upis.*'          => ['nullable', 'regex:/^[1-5]\/\d{2}\/\d{2}\/\d{2}\/\d+(-\d+)?$/'],

            'observations'    => ['nullable', 'string'],
            /* Required to complete a desk review, optional everywhere
               else. A review is answered by its report and by nothing
               else - no letter follows it, so what the applicant is told
               to do has to be in the report or it is nowhere. On a site
               inspection the corrective action travels in the letter, and
               the paragraph here is a summary of it; a draft is still a
               draft either way. */
            'recommendations' => $code === 'desk_review'
                ? ['required_if:action,complete', 'string']
                : ['nullable', 'string'],
            /* Required to complete, optional to save a draft. The
               decision is what settles whether this inspection owes a
               letter at all - a compliant finding needs none and seals
               its report alone, and so does a desk review whatever it
               decided; everything else cannot seal without one
               (Inspection::sealRefusal()) - so a completed inspection
               that does not state it leaves the whole question open. A
               draft is still a draft: an officer part-way through the
               form has not decided yet. */
            'decision'   => ['bail', 'array', 'required_if:action,complete',
                function ($attribute, $value, $fail) {
                    if (in_array(\App\Models\Inspection::DECISION_COMPLIANT, $value, true) && count($value) > 1) {
                        $fail('Compliant cannot be combined with any other decision.');
                    }
                }],
            /* Only what this category - and, for construction, this
               stage - may decide. A desk review reads an application and
               either passes it or does not, and a substructure visit has
               nothing standing for a fine, a closure or an improvement
               letter to act on, so neither offers the sanctions on its
               form, and neither accepts them here; the list is the
               model's, so the form and the validator cannot drift apart.
               See Inspection::decisionsFor(). */
            'decision.*' => ['in:' . implode(',', array_keys(
                \App\Models\Inspection::decisionsFor(
                    $code,
                    $code === 'construction'
                        ? strtolower(trim((string) $request->input('building_status')))
                        : null
                )
            ))],
            /* Whether this premises owes a letter - the team's own
               answer, asked only where the question is actually open.
               Open means a plain Incompliant finding on a category a
               letter can answer: see Inspection::letterIsOptional(),
               which is the rule, this being the validator holding the
               form to it.

               Required to complete, because leaving it blank there
               leaves the report's whole path unsettled - the waiver is
               what sends it to the Director on the team's signatures
               alone, and its absence is what keeps it with the team
               until the letter is written. A draft is still a draft.

               Not merely ignored where the question is closed but
               refused: a form that quietly dropped the answer would let
               a team believe they had waived the letter on a fine. */
            'letter_required' => [
                /* Implicit, and it has to be: a closure rule is skipped
                   for an attribute that is not in the request at all, so
                   a team completing the inspection without touching the
                   question would have been let through. requiredIf is
                   one of the handful of rules Laravel runs on an absent
                   field, which is the only reason it is used here rather
                   than a branch inside the closure below. */
                Rule::requiredIf(fn () => $request->input('action') === 'complete'
                    && $this->letterIsOptionalFor($request, $code)),
                'nullable', 'boolean',
                function ($attribute, $value, $fail) use ($request, $code) {
                    if ($value === null) {
                        return;
                    }

                    if (! $this->letterIsOptionalFor($request, $code)) {
                        $fail('Whether a letter follows is not an open question on this '
                            . 'inspection. A compliant finding owes none; a desk review and a '
                            . 'substructure visit are never answered by one; and a fine, a '
                            . 'closure, a removal order or an improvement letter is served by '
                            . 'the letter, so naming one has already answered it.');

                        return;
                    }

                    if (! $request->boolean('letter_required')
                        && ($priced = $this->pricedFaultsIn($request, $code)) !== []) {
                        $fail('This inspection records faults that carry a fine under the '
                            . 'schedule, so a letter has to follow. The fine is confirmed '
                            . 'against the letter that served it and collected on that '
                            . "letter's reference - waived, the money could never be "
                            . 'confirmed or collected. Either a letter follows, or the '
                            . 'faults carrying a figure come off the record: '
                            . implode(', ', $priced) . '.');
                    }
                },
            ],
            'permit_number'     => ['nullable', 'string', 'max:60'],
            'permit_expiry'     => ['nullable', 'date'],
            'contractor'        => ['nullable', 'string', 'max:255'],
            'supervisor'        => ['nullable', 'string', 'max:255'],
            'building_status'   => ['nullable', 'string', 'max:80'],
            'dwelling_unit'     => ['nullable', 'string', 'max:80'],
            'has_physical_plan' => ['nullable', 'boolean'],
            /* Required to complete every inspection but a hygiene one,
               which judges how a premises is kept rather than what was
               built. Thirty-nine of the fifty-two sanctions in the
               fault schedule are priced by category, so an inspection
               completed without it can carry a fault with no amount on
               it. A draft still saves without it: an officer part way
               through the form has not established it yet.
               App\Support\BuildingCategory holds the rule, and the form
               reads the same one to decide whether to star the field. */
            'building_category' => BuildingCategory::rule($code),

                        'faults'                => ['nullable', 'array'],
            'faults.*.selected'     => ['nullable', 'in:1'],
            'faults.*.scope'        => ['nullable', 'string', 'max:80'],
            'faults.*.note'         => ['nullable', 'string', 'max:300'],
            
            'on_main_corridor' => ['nullable', 'boolean'],
            'corridor_road'    => ['nullable', 'string', 'max:120'],
            
            'application_number' => ['nullable', 'string', 'max:60'],
            'permit_issued_on'   => ['nullable', 'date', 'before_or_equal:today'],
            'reviewed_on'        => ['nullable', 'date', 'before_or_equal:today'],
            
                        'occupation_permit_number' => ['nullable', 'string', 'max:60'],
            'occupation_permit_year'   => ['nullable', 'integer', 'min:1950', 'max:' . date('Y')],
            'manager_name'             => ['nullable', 'string', 'max:160'],
            'manager_telephone'        => ['nullable', 'string', 'max:40'],
            'wastewater_system_type'       => ['nullable', 'string', 'in:stp,septic_tank,public_sewer,soak_pit,none,other'],
            'wastewater_system_type_other' => ['nullable', 'string', 'max:120'],
            'stp_type'               => ['nullable', 'string', 'max:40'],
            'stp_type_other'         => ['nullable', 'string', 'max:120'],
            'design_capacity_m3'     => ['nullable', 'numeric', 'min:0'],
            'population_served'      => ['nullable', 'integer', 'min:0'],
            'water_consumption_m3'   => ['nullable', 'numeric', 'min:0'],
            'year_constructed'       => ['nullable', 'integer', 'min:1950', 'max:' . date('Y')],
            'last_maintenance_date'  => ['nullable', 'date', 'before_or_equal:today'],
            'last_desludging_date'   => ['nullable', 'date', 'before_or_equal:today'],
            'desludging_frequency'   => ['nullable', 'string', 'max:30'],
            'operational_status'     => ['nullable', 'string', 'max:30'],
            'stp_general_condition'  => ['nullable', 'string'],
            'effluent_test_date'     => ['nullable', 'date', 'before_or_equal:today'],
            'laboratory_name'        => ['nullable', 'string', 'max:255'],
            'final_discharge_point'  => ['nullable', 'string', 'max:40'],
            'septic_tank_type'           => ['nullable', 'string', 'max:30'],
            'septic_chamber_count'       => ['nullable', 'integer', 'min:1', 'max:10'],
            'septic_tank_material'       => ['nullable', 'string', 'max:30'],
            'septic_tank_capacity'       => ['nullable', 'numeric', 'min:0'],
            'septic_year_installed'      => ['nullable', 'integer', 'min:1950', 'max:' . date('Y')],
            'distance_to_foundation_m'   => ['nullable', 'numeric', 'min:0'],
            'septic_tank_location'       => ['nullable', 'string', 'max:30'],
            'absorption_field_condition' => ['nullable', 'string', 'max:20'],
            'effluent_disposal_method'   => ['nullable', 'string', 'max:30'],
            'desludging_provider'        => ['nullable', 'string', 'max:255'],
            'tank_adequacy'              => ['nullable', 'string', 'max:20'],
            'septic_observations'        => ['nullable', 'string'],
            'non_compliances'            => ['nullable', 'array'],
            'non_compliances.*'          => ['nullable', 'string'],
            'non_compliances_other'      => ['nullable', 'string', 'max:255'],
            'key_findings'               => ['nullable', 'string'],
            'environmental_risks'        => ['nullable', 'string'],
            'wastewater_compliance_status'   => ['nullable', 'string', 'in:compliant,non_compliant'],
            'decision_taken'                 => ['nullable', 'string', 'in:advisory_notice,improvement_notice,warning,fine_issued,temporary_closure,permanent_closure,reinspection_required'],
            'wastewater_fine_amount'         => ['nullable', 'integer', 'min:0'],
            'wastewater_compliance_deadline' => ['nullable', 'date'],
            'wastewater_followup_date'       => ['nullable', 'date'],

            /* The form posts accounts, not typed names: position and
               institution come from the officer's own record. The name,
               position and institution rules that used to be here described
               a form that no longer exists. */
            'team'            => ['nullable', 'array', 'max:8'],
            'team.*.user_id'  => ['nullable', 'integer', 'exists:users,id'],

            'photos'          => ['nullable', 'array', 'max:' . self::MAX_PHOTOS],
            'photo_captions'    => ['nullable', 'array'],
            'photo_captions.*'  => ['nullable', 'string', 'max:160'],
            'existing_captions'   => ['nullable', 'array'],
            'existing_captions.*' => ['nullable', 'string', 'max:160'],
            /* Generous because every photograph is compressed on the way in;
               the limit is a guard against a wrong file, not a size budget. */
            'photos.*'        => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:32768'],
        ], [
            'upis.*.regex'   => 'Each parcel identifier must look like 1/02/05/03/4745.',
            'recommendations.required_if' => 'State what is required of the applicant before '
                . 'completing the review. No letter follows a desk review: the report is the '
                . 'answer they receive, so what they must do has to be written here.',
            'photos.max'     => 'A maximum of three photographs may be attached.',
            'decision.required_if' => $code === 'desk_review'
                ? 'Record the outcome of the review before completing it: whether the '
                . 'application complies with the requirements, or does not. It is what the '
                . 'report states, and the report is the answer the applicant receives.'
                : 'Record what the team decided before completing the '
                . 'inspection. It settles whether a letter is owed: Compliant closes the '
                . 'matter, anything else is answered by a letter that travels with the report.',

            /* Named plainly for the same reason the two below are. "The
               letter required field is required" says nothing about a
               question the officer may not have noticed appear, and it
               is the answer that settles where the report goes next. */
            'letter_required.required' => 'Say whether this premises has to be written to. The '
                . 'team found the requirements unmet and named nothing further, so whether a '
                . 'letter follows is theirs to decide. A letter follows: the report stays with '
                . 'the inspection team until every officer has signed and the letter is drafted '
                . 'and submitted, and the two go up to the Director of Inspection together. No '
                . 'letter is needed: the report goes to the Director of Inspection on your '
                . 'signatures alone, and none is drafted.',

            /* Named plainly, because "The latitude field is required when
               action is complete" tells an officer nothing about the
               Capture button they were meant to press. */
            'latitude.required_if'  => 'Record where the premises stands before completing the '
                . 'inspection: press Capture under Location, or type the coordinates. Several '
                . 'buildings can share one parcel number, so this is what says which building '
                . 'was seen.',
            'longitude.required_if' => 'Record where the premises stands before completing the '
                . 'inspection: press Capture under Location, or type the coordinates.',
            'latitude.between'      => 'That latitude is outside Kigali. Check the figure, or press Capture.',
            'longitude.between'     => 'That longitude is outside Kigali. Check the figure, or press Capture.',

            'building_category.required_if' => 'Choose the building category before completing the '
                . 'inspection. Most sanctions in the fault schedule are priced by it, so a fault '
                . 'recorded without it carries no amount.',
        ]);
    }

    
    /**
     * Every checklist item must be answered before completion.
     *
     * The item IDs are flashed back to the session rather than listed in
     * a message, so the form can mark each one in place and take the
     * inspector straight to it. A list of item names in an error box is
     * of little use when the checklist runs to ninety-one rows.
     */
    private function requireEveryItemAnswered(Request $request, ChecklistTemplate $template): void
    {
        if ($request->input('action') !== 'complete') {
            return;
        }

        $answers = $request->input('answers', []);
        $missing = [];

        foreach ($template->load('sections.items')->sections as $section) {
            foreach ($section->items as $item) {
                $status = $answers[$item->id]['status'] ?? null;
                if (! in_array($status, ['yes', 'no', 'na'], true)) {
                    $missing[] = $item->id;
                }
            }
        }

        if (empty($missing)) {
            return;
        }

        session()->flash('missing_items', $missing);

        throw ValidationException::withMessages([
            'checklist' => count($missing) === 1
                ? 'One checklist item still needs an answer. It is marked below.'
                : count($missing) . ' checklist items still need an answer. They are marked below.',
        ]);
    }

    /**
     * A completed inspection names whoever conducted it.
     *
     * The recorder used to be added to the team on save whether or not they
     * had been chosen, so an empty list still produced a team of one and
     * nothing had to be checked. Now that the team is only who was chosen,
     * an empty list would be an inspection nobody carried out - a report
     * with no inspector named on it and nobody able to sign it.
     *
     * A draft may still be saved with nobody named: the team is often the
     * last thing filled in.
     */
    private function requireATeam(Request $request): void
    {
        if ($request->input('action') !== 'complete') {
            return;
        }

        $chosen = collect($request->input('team', []))
            ->pluck('user_id')
            ->filter()
            ->unique();

        if ($chosen->isNotEmpty()) {
            return;
        }

        throw ValidationException::withMessages([
            'team' => 'Name at least one officer who conducted this inspection. '
                . 'They sign the report, so the inspection cannot be completed '
                . 'without them - choose yourself if you carried it out.',
        ]);
    }

    /* ==============================================================
       Persistence helpers
       ============================================================== */

    private function cleanUpis(array $upis)
    {
        return collect($upis)->map(fn ($u) => trim((string) $u))->filter()->unique()->values();
    }

    private function saveUpis(Entity $entity, $upis): void
    {
        if ($upis->isEmpty()) {
            return;
        }

        $entity->upis()->whereNotIn('upi', $upis->all())->delete();

        foreach ($upis as $i => $upi) {
            EntityUpi::updateOrCreate(
                ['entity_id' => $entity->id, 'upi' => $upi],
                ['is_primary' => $i === 0]
            );
        }
    }

    /** The zoning codes chosen, in order, each one official. */
    private function cleanZonings(array $zonings)
    {
        return collect($zonings)
            ->map(fn ($z) => trim((string) $z))
            ->filter(fn ($z) => $z !== '' && EntityZoning::isValid($z))
            ->unique()
            ->values();
    }

    /**
     * Record every zoning this premises spans.
     *
     * The same shape as saveUpis: the set replaces what was there, the
     * first chosen is the primary, and a code dropped from the form is
     * dropped from the premises. An empty set changes nothing - that is
     * only reachable on an old draft submitted without the field, and
     * silently clearing a premises' zoning would be worse than leaving
     * what it had.
     */
    private function saveZonings(Entity $entity, $zonings): void
    {
        if ($zonings->isEmpty()) {
            return;
        }

        $entity->zonings()->whereNotIn('code', $zonings->all())->delete();

        foreach ($zonings as $i => $code) {
            EntityZoning::updateOrCreate(
                ['entity_id' => $entity->id, 'code' => $code],
                ['is_primary' => $i === 0]
            );
        }
    }

    private function saveAnswers(Inspection $inspection, array $answers): void
    {
        foreach ($answers as $itemId => $answer) {
            $status = $answer['status'] ?? null;
            if (! in_array($status, ['yes', 'no', 'na'], true)) {
                $status = null;
            }

            InspectionAnswer::updateOrCreate(
                ['inspection_id' => $inspection->id, 'item_id' => (int) $itemId],
                ['status' => $status, 'comment' => $answer['comment'] ?? null]
            );
        }
    }

    /**
     * The officers who conducted the site visit.
     *
     * Their names and positions form the signature block of the report,
     * so the document is signed by the people who were actually present
     * rather than by a generic title.
     */
    private function saveTeam(Inspection $inspection, array $team): void
    {
        $inspection->team()->delete();

        /* The team is exactly who was chosen - nobody is added by the act of
           recording. The recorder used to be prepended whether or not they
           picked themselves, which put an officer on the team who had not
           been on the visit: somebody entering a colleague's findings became
           a member of the team, named on the report as having inspected the
           premises, and asked to sign for it.

           An officer who did conduct the inspection is offered to themselves
           on the form, pre-selected, so inspecting alone is still one click.
           The difference is that it is now a statement rather than an
           assumption. */
        $chosen = collect($team)
            ->pluck('user_id')
            ->filter()
            ->map(fn ($id) => (int) $id);

        $accounts = \App\Models\User::whereIn('id', $chosen->unique())->get()->keyBy('id');

        $position = 0;

        foreach ($chosen->unique() as $id) {
            $account = $accounts->get($id);

            if (! $account) {
                continue;
            }

            \App\Models\InspectionTeamMember::create([
                'inspection_id' => $inspection->id,
                'name'          => $account->name,
                /* Always an account. A team member is somebody who signs the
                   report, and the platform can only ask a signature of
                   somebody it can identify - a typed name is a person it
                   cannot address, count as outstanding, or let sign. */
                'user_id'       => $account->id,
                'position'      => $account->position ?: 'Inspector',
                'institution'   => 'City of Kigali',
                'is_lead'       => $position === 0,
            ]);

            $position++;
        }
    }

    /**
     * The account of an officer named on a team, where there is exactly one.
     *
     * Case and spacing are normalised because the name is typed. Where two
     * accounts share a name, neither is chosen: linking the wrong one would
     * let somebody sign for work they never did, which is worse than leaving
     * the row unlinked.
     */
    private function accountNamed(string $name): ?int
    {
        $matches = \App\Models\User::whereRaw(
            "LOWER(TRIM(name)) = ?", [mb_strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? ''))]
        )->pluck('id');

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function savePhotos(Inspection $inspection, Request $request): void
    {
        foreach ((array) $request->input('remove_photos', []) as $id) {
            $inspection->photos()->where('id', $id)->get()->each->delete();
        }

        $count = $inspection->photos()->count();

        /* Captions on photographs already held. Edited rather than replaced,
           because the report prints them and a draft is revisited. */
        foreach ((array) $request->input('existing_captions', []) as $id => $caption) {
            $inspection->photos()->where('id', $id)
                ->update(['caption' => $this->cleanCaption($caption)]);
        }

        $store    = app(PhotoStore::class);
        $captions = array_values((array) $request->input('photo_captions', []));

        foreach (array_values((array) $request->file('photos', [])) as $i => $file) {
            if (! $file || $count >= self::MAX_PHOTOS) {
                break;
            }

            /* Compressed on the way in rather than kept at camera size. The
               recorded size is the stored one, so the register reports what
               is actually held. */
            $stored = $store->store($file, 'inspections/' . $inspection->id);

            InspectionPhoto::create([
                'inspection_id' => $inspection->id,
                'path'          => $stored['path'],
                'original_name' => $file->getClientOriginalName(),
                /* Sent in the same order as the files, so index i is this
                   photograph's own caption. */
                'caption'       => $this->cleanCaption($captions[$i] ?? null),
                'sort_order'    => $count,
                'size_bytes'    => $stored['bytes'],
            ]);

            $count++;
        }
    }

    /** A caption the report can print, or nothing at all. */
    private function cleanCaption(mixed $caption): ?string
    {
        $caption = trim((string) $caption);

        return $caption === '' ? null : mb_substr($caption, 0, 160);
    }

    /* ==============================================================
       Authorisation
       ============================================================== */

        private function canEdit(Inspection $inspection): bool
    {
        $user = auth()->user();

        /* A sealed report has been attested to by the Director. Altering
           the inspection beneath it would leave the document describing
           findings that are no longer there — and any fine raised from
           those faults resting on something the seal does not cover.
           Faults stay editable until the report is signed, and not after.
           This applies to everyone, including the officer who conducted
           it — a seal is a seal regardless of who is asking. */
        if ($inspection->hasSealedReport()) {
            return false;
        }

        /* Anyone who conducted the inspection may edit it, not only the
           officer whose account recorded it. The team has equal rights over
           the work: this asked for inspector_id alone, so the Edit button
           appeared for the recorder and for nobody else, and a colleague who
           was on the visit and must sign the report could not correct a
           finding they had witnessed.

           A district reassignment afterward should not lock someone out of
           work they personally carried out either - the district check below
           is for editing somebody else's inspection, not your own. */
        if ($user->can('inspection.edit.own') && $inspection->conductedBy($user)) {
            return true;
        }

        if (! $user->coversDistrict($inspection->district_id)) {
            return false;
        }

        return $user->can('inspection.edit.district');
    }

    /**
     * When the decision standing on this row was made.
     *
     * Today where the decision is new or has changed, what it already
     * said where it has not, and null where there is no decision at
     * all. The middle case is the one worth stating: an edit that fixes
     * a word in the observations must not re-date the decision, or the
     * One Stop Center's answer to a refused file would stop counting as
     * an answer and the file would reappear on their worklist with
     * nothing about it changed. See
     * Inspection::scopeAnsweredSinceDecision().
     */
    private function decisionDate(Inspection $inspection, mixed $decision): mixed
    {
        if (! $decision) {
            return null;
        }

        return $this->decisionChanged($inspection, $decision)
            ? now()
            : $inspection->decided_at ?? now();
    }

    /** Is the decision being saved a different one from what stands? */
    private function decisionChanged(Inspection $inspection, mixed $decision): bool
    {
        $was = collect($inspection->decisions())->sort()->values()->all();
        $now = collect((array) $decision)->filter()->sort()->values()->all();

        return $was !== $now;
    }

    /* ==============================================================
       Whether a letter follows — the team's own question
       ============================================================== */

    /**
     * The team's answer on the letter, as it should be stored.
     *
     * Null where the question is not open, whatever was posted. A
     * decision that answers the question itself - a fine, a closure, a
     * removal order - leaves nothing for the team to say, and a stored
     * false underneath one of those would read as a waived letter on a
     * sanction that can only be served by letter. The validator refuses
     * such a post outright; this is what makes an edit that *changes*
     * the decision clear the answer that no longer applies.
     *
     * True and false both stored as given. Null is kept distinct from
     * false throughout - see Inspection::letterIsRequired(), which
     * reads null as owing a letter and false as the team having said
     * otherwise.
     */
    private function letterAnswer(Request $request, string $code): ?bool
    {
        if (! $this->letterIsOptionalFor($request, $code)) {
            return null;
        }

        return $request->input('letter_required') === null
            ? null
            : $request->boolean('letter_required');
    }

    /**
     * Is the letter an open question on what is being submitted?
     *
     * The rule is the model's and is not restated here - see
     * Inspection::letterIsOptionalForDecision(), which the inspection
     * form asks too. What this adds is the translation: a record keeps
     * its stage in the stage column, while the form names it in
     * building_status, so a substructure visit is only recognisable at
     * this point from the field the officer actually filled in.
     *
     * A test puts each shape through the form and then asks the model of
     * the record it produced, so the two cannot answer differently.
     */
    private function letterIsOptionalFor(Request $request, string $code): bool
    {
        return Inspection::letterIsOptionalForDecision(
            $code,
            $code === 'construction' ? $request->input('building_status') : $request->input('stage'),
            (array) $request->input('decision', []),
        );
    }

    /**
     * The faults being submitted that carry a figure under the schedule.
     *
     * Resolved exactly as saveFaults() resolves them - the same scope
     * and the same Fault::sanctionFor() - because a figure this misses
     * is a fine the waiver would strand: proposed on the sealed report,
     * then never confirmable, because the Secretary confirms a fine
     * against the letter that served it.
     *
     * Named rather than counted, so an officer told the waiver is
     * refused is told which faults to take off the record.
     *
     * @return array<int, string>
     */
    private function pricedFaultsIn(Request $request, string $code): array
    {
        /* saveFaults() drops the lot where the category has no schedule,
           so faults posted to such a form are never recorded and must
           not stand in the way of a waiver. Asked of the model, the same
           way saveFaults() asks it. */
        if (! \App\Models\Fault::recordableFor($code)) {
            return [];
        }

        $submitted = collect($request->input('faults', []))
            ->filter(fn ($f) => ! empty($f['selected']));

        if ($submitted->isEmpty()) {
            return [];
        }

        $scopeFallback = $request->input('building_category');

        return \App\Models\Fault::with('sanctions')
            ->whereIn('id', $submitted->keys())
            ->get()
            ->filter(function ($fault) use ($submitted, $scopeFallback) {
                $scope = $submitted[$fault->id]['scope'] ?? $scopeFallback;

                return (float) ($fault->sanctionFor($scope)?->amount ?? 0) > 0;
            })
            ->pluck('title')
            ->values()
            ->all();
    }

    private function authorizeEdit(Inspection $inspection): void
    {
        abort_unless($this->canEdit($inspection), 403,
            'You may only edit inspections you carried out, or those in your district.');
    }

    private function authorizeAbility(string $permission): void
    {
        abort_unless(auth()->user()->can($permission), 403);
    }

    /**
     * And that this category is one of the officer's own.
     *
     * Permission settles whether they record inspections at all; this
     * settles which inspections are theirs to record - the work
     * dispatched to them, see App\Services\AssignedActivities. Asked
     * here as well as in the Inspect menu that leads here: a menu that
     * does not offer something is not the same as a platform that
     * refuses it, and an address can be typed.
     */
    private function authorizeActivity(string $code): void
    {
        $user = auth()->user();

        abort_unless(AssignedActivities::mayStart($user, $code), 403,
            AssignedActivities::refusalFor($user, $code));
    }

    /**
     * Remove an inspection that should never have been recorded.
     *
     * This is for the wrong premises, or a visit entered twice - not for
     * an inspection somebody has come to regret. Only an inspector who was
     * there may do it, and only while nothing has been put on the record:
     * once a report carries a signature or a letter has been issued, the
     * visit is part of an enforcement trail and stays.
     *
     * Nothing is destroyed. The inspection, its letters and its fines are
     * all soft deleted, and who removed it and why is kept on the row.
     */
    public function destroy(Request $request, Inspection $inspection)
    {
        // The team is the authority here, not the district or the rank.
        // conductedBy() covers the lead inspector and every team member.
        abort_unless($inspection->conductedBy($request->user()), 403,
            'Only an inspector who carried out this visit may delete it.');

        $data = $request->validate([
            'reason'  => ['required', 'string', 'max:300'],
            'confirm' => ['required', 'in:DELETE'],
        ], [
            'confirm.in' => 'Type DELETE to confirm that the inspection should be removed.',
        ]);

        $report = $inspection->report();

        // A signature is the point of no return. Sealed or not, once
        // somebody has put their name to the report the visit is evidence.
        // allSignatures(), so a report sent back for correction - whose
        // signatures are voided and which reads as unsigned everywhere
        // else - does not reopen this door. See Document::signatures().
        if ($report && ($report->sealed_at || $report->allSignatures()->exists())) {
            return back()->withErrors([
                'reason' => 'The report for this inspection has been signed, so it can no longer be deleted.',
            ]);
        }

        if ($inspection->documents()->where('status', Document::ISSUED)->exists()) {
            return back()->withErrors([
                'reason' => 'A letter has been issued for this inspection, so it can no longer be deleted.',
            ]);
        }

        DB::transaction(function () use ($inspection, $data, $report) {
            // Recorded against the report where there is one, so the
            // deletion leaves a trail that outlives the rows it describes.
            if ($report) {
                DocumentTransition::create([
                    'document_id' => $report->id,
                    'from_status' => $report->status,
                    'to_status'   => Document::CANCELLED,
                    'actor_id'    => auth()->id(),
                    'actor_role'  => auth()->user()->roles->pluck('name')->first() ?? 'Inspector',
                    'comment'     => 'Inspection deleted — ' . $data['reason'],
                    'ip_address'  => request()->ip(),
                ]);
            }

            // Both soft delete, so a letter drafted against this visit and
            // any fine proposed on it can be recovered with it. Anything
            // signed or issued was refused above, so only drafts get here.
            $inspection->documents()->get()->each->delete();
            $inspection->fines()->get()->each->delete();

            $inspection->forceFill([
                'deleted_by'     => auth()->id(),
                'deleted_reason' => $data['reason'],
            ])->save();

            $inspection->delete();
        });

        return redirect()->route('inspection.drafts')
            ->with('status', 'The inspection has been deleted and the reason recorded.');
    }
}