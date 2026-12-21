<?php

namespace Tests\Support;

use App\Mail\OwnerInvitationIssued;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\FaultSanction;
use App\Models\Inspection;
use App\Models\InspectionAnswer;
use App\Models\InspectionFault;
use App\Models\OwnerInvitation;
use App\Models\User;
use App\Services\OwnerInvitations;
use App\Support\Kigali;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Fixtures for the Premises Owner Portal tests.
 *
 * Four test classes need the same thing to exist before they can say
 * anything: a premises, a completed inspection of it carrying a published
 * checklist and a recorded fault, and an officer who may invite its owner.
 * Building that in each of them would be four copies of a fixture drifting
 * apart, and a test that fails because its fixture differs from its
 * neighbour's teaches nothing.
 *
 * Deliberately not a factory. There are no factories on this platform
 * except for User, and adding four would be a wider change than this
 * module - and these rows have to be shaped the way the application
 * shapes them, which is what the tests are about.
 */
trait InvitesPremisesOwners
{
    /** The premises, inspected, with findings against it. */
    protected function premisesWithFindings(User $inspector, ?int $districtId = null): Inspection
    {
        $entity = Entity::create([
            'type_code'   => 'building',
            'name'        => 'BLESSED HOUSE',
            'unit_label'  => 'Block C',
            'upi'         => '1/02/03/04/567',
            'owner'       => 'MUKAMANA Beatrice',
            'email'       => 'owner@example.rw',
            'telephone'   => '0788000000',
            'district_id' => $districtId ?? $inspector->district_id,
            'district'    => 'Gasabo',
            'sector'      => 'Remera',
            'cell'        => 'Rukiri I',
        ]);

        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code'    => 'building',
            'name'         => 'Building checklist',
            'version'      => 1,
            'published_at' => now(),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id'    => $templateId,
            'section_number' => 1,
            'title'          => 'Fire safety',
            'sort_order'     => 1,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        /* Three requirements of equal weight, answered one of each way by
           the inspector: failed, passed, and not applicable. The owner is
           offered all three - they answer the whole checklist, as a
           follow-up visit does - and the inspector's own answer is carried
           in beside each. Equal weights keep the arithmetic in the mark
           tests obvious: each requirement is worth a third of whatever
           denominator the owner's own answers produce. */
        $items = [];

        foreach ([
            ['FS-1', 'A serviced fire extinguisher is present on each floor'],
            ['FS-2', 'Emergency exits are unobstructed'],
            ['FS-3', 'The generator room is separately ventilated'],
        ] as $i => [$code, $label]) {
            $items[$code] = DB::table('checklist_items')->insertGetId([
                'section_id' => $sectionId,
                'item_code'  => $code,
                'label'      => $label,
                'max_score'  => 5,
                'sort_order' => $i + 1,
                'allows_na'  => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'template_id'     => $templateId,
            'type_code'       => 'building',
            'inspection_date' => Kigali::today()->subDays(5)->toDateString(),
            'visit_type'      => 'initial',
            'visit_number'    => 1,
            'status'          => Inspection::COMPLETED,
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $districtId ?? $inspector->district_id,
            'observations'    => 'The second-floor extinguisher was missing its service tag.',
            'decision'        => Inspection::DECISION_IMPROVEMENT_LETTER,
            'earned_score'    => 10,
            'possible_score'  => 15,
            'compliance'      => 66.67,
        ]);

        InspectionAnswer::create([
            'inspection_id' => $inspection->id,
            'item_id'       => $items['FS-1'],
            'status'        => 'no',
            'comment'       => 'No extinguisher on the second floor.',
        ]);

        InspectionAnswer::create([
            'inspection_id' => $inspection->id,
            'item_id'       => $items['FS-2'],
            'status'        => 'yes',
        ]);

        InspectionAnswer::create([
            'inspection_id' => $inspection->id,
            'item_id'       => $items['FS-3'],
            'status'        => 'na',
        ]);

        /* firstOrCreate: faults are unique on type and code, and a test
           that builds two inspected premises is building two visits
           against one schedule - which is what the real register does. */
        $fault = Fault::firstOrCreate(
            ['type_code' => 'building', 'code' => 'UPC-12'],
            [
                'title'      => 'Occupation without an occupation permit',
                'is_active'  => true,
                'sort_order' => 1,
            ],
        );

        $sanction = FaultSanction::firstOrCreate(
            ['fault_id' => $fault->id, 'scope_kind' => 'any', 'scope' => 'any'],
            ['liable' => 'Owner', 'action' => 'Improvement notice', 'amount' => 100000],
        );

        InspectionFault::create([
            'inspection_id'     => $inspection->id,
            'fault_id'          => $fault->id,
            'fault_sanction_id' => $sanction->id,
            'amount'            => 100000,
            'action'            => 'Improvement notice',
            'note'              => 'Occupied since January with no permit on file.',
            'recorded_by'       => $inspector->id,
        ]);

        return $inspection->fresh([
            'entity', 'answers.item.section', 'template.sections.items', 'faults.fault',
        ]);
    }

    /**
     * Issue an invitation and hand back the raw token with it.
     *
     * The service never returns the token - by design, since only its hash
     * is stored - so the tests read it out of the invitation email, which
     * is also the only way an owner ever gets it. Worth doing rather than
     * minting a token directly: it means every test below exercises the
     * path a real invitation travels, the mail included, and it would fail
     * if the link in that mail were ever built wrongly.
     *
     * Requires Mail::fake() to have been called first.
     *
     * @return array{0: OwnerInvitation, 1: string}
     */
    protected function issueInvitation(
        Inspection $inspection,
        User $officer,
        int $days = 14,
        string $email = 'owner@example.rw',
    ): array {
        app(OwnerInvitations::class)->issue(
            inspection:    $inspection,
            officer:       $officer,
            email:         $email,
            respondsBy:    Kigali::today()->addDays($days)->endOfDay(),
            recipientName: 'MUKAMANA Beatrice',
            recipientRole: 'Owner',
        );

        $token = null;

        Mail::assertSent(OwnerInvitationIssued::class, function ($mail) use (&$token) {
            $token = $this->tokenFromUrl($mail->portalUrl);

            return true;
        });

        $invitation = OwnerInvitation::where('inspection_id', $inspection->id)
            ->orderByDesc('id')->firstOrFail();

        return [$invitation, (string) $token];
    }

    /**
     * The form key for one checklist requirement, by its item code.
     *
     * "item:41", as the portal's own form builds it. Tests name the
     * requirement rather than the id so that a changed fixture does not
     * silently point an assertion at a different item.
     */
    protected function itemKey(Inspection $inspection, string $itemCode): string
    {
        $id = \App\Models\ChecklistItem::whereHas(
            'section',
            fn ($q) => $q->where('template_id', $inspection->template_id)
        )->where('item_code', $itemCode)->value('id');

        return \App\Models\OwnerResponse::SUBJECT_ITEM . ':' . $id;
    }

    /** Every requirement answered the same way, as the form would post it. */
    protected function answerWholeChecklist(Inspection $inspection, string $status): array
    {
        return collect(['FS-1', 'FS-2', 'FS-3'])
            ->mapWithKeys(fn ($code) => [
                $this->itemKey($inspection, $code) => ['status' => $status],
            ])
            ->all();
    }

    /** The form key for the fault recorded at the visit. */
    protected function faultKey(Inspection $inspection): string
    {
        return \App\Models\OwnerResponse::SUBJECT_FAULT . ':'
             . $inspection->faults()->value('id');
    }

    /** Pull the token out of a portal URL. */
    protected function tokenFromUrl(string $url): string
    {
        return (string) str($url)->after('/premises-response/')->before('/')->before('?');
    }

    /** Put a verified-owner session in place without going through the code. */
    protected function verifiedSession(OwnerInvitation $invitation, string $token): void
    {
        $invitation->forceFill(['verified_at' => now(), 'status' => OwnerInvitation::VERIFIED])->save();

        $this->withSession([
            \App\Http\Middleware\VerifiedPremisesOwner::SESSION_KEY => [
                'invitation' => $invitation->id,
                'token'      => OwnerInvitation::hashToken($token),
                'at'         => now()->getTimestamp(),
            ],
        ]);
    }
}
