<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles and permissions for the CoK Inspection Unit.
 *
 * HIERARCHY (top to bottom):
 *   Chief Inspector          final approval and signature, all districts
 *   Senior Inspector         verification at CoK office, all districts
 *   Director of Inspection   verification and signature, one district
 *   Inspector                field work, one district
 *
 * OVERSIGHT (read the record, never act on it):
 *   Lord Mayor               sees the whole city, as the Chief Inspector does
 *   Vice Mayor               sees the whole city, as the Chief Inspector does
 *   DEA                      sees one district, as its Director does
 *
 * These three sit outside the approval chain by design. They may read
 * every inspection in their scope and export from it, but they hold no
 * signing, verification, approval or issuing permission, and they raise
 * no inspection of their own - oversight must not be able to author the
 * record it oversees.
 *
 * SUPPORTING ROLES (outside the approval chain):
 *   Secretary                  letter reference, printing, stamping, scan
 *                                upload and dispatch to the premises owner
 *   Recovery Officer           records settlement of fines, city-wide,
 *                                and alone may confirm an Assistant
 *                                Recovery Officer's entries or correct
 *                                anyone's
 *   District Revenue Officer   the same recording, bound to one district
 *   Sector Revenue Officer     the same recording, bound to one sector
 *   Assistant Recovery Officer the same recording, city-wide, but each
 *                                payment waits on a Recovery Officer's
 *                                confirmation before it counts
 *   Hygiene and Sanitation     field inspection work, the same as an
 *     Officer                    Inspector, bound to one sector
 *   Administrator               accounts and system configuration only,
 *                                and can never sign or verify a document
 *   District Administrator     the same account management, over the
 *                                accounts of one district alone
 *
 * Senior roles retain the operational permissions of the roles below
 * them - a Chief Inspector may still record an inspection - but the
 * reverse is never true.
 */
class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        /* DatabaseSeeder runs WithoutModelEvents, which mutes the saved
           event Spatie uses to flush its permission cache. Without these
           flushes the lookups below read a stale cached list and fail
           with PermissionDoesNotExist on names just written. */
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $permissions = [
            // ---- Inspections ----
            'inspection.create', 'inspection.followup',
            'inspection.edit.own', 'inspection.edit.district',
            'inspection.view.own', 'inspection.view.district', 'inspection.view.all',
            'inspection.archive',

            // ---- Documents: reports and letters ----
            'document.draft', 'document.edit', 'document.upload',
            'document.sign.inspector',
            'document.verify.district',
            'document.verify.city',
            'document.approve',
            'document.approve.closure.permanent',
            'document.approve.closure.temporary',
            /* Closing an inspection report, as distinct from reviewing
               documents in a district. The Director of Inspection alone. */
            'report.approve',
            'document.return',
            'document.issue',

            // ---- Letter handling (Secretary) ----
            'letter.reference', 'letter.print', 'letter.upload_scan', 'letter.dispatch',

            // ---- Fines ----
            'fine.suggest', 'fine.confirm', 'fine.payment.update', 'fine.view',
            /* Confirming what an Assistant Recovery Officer recorded -
               the Recovery Officer for the whole city, the District
               Revenue Officer for their own district. Which of the two
               an account is lives on the account as district_id, not
               here; see FinePayment::mayBeConfirmedBy(). Correcting a
               payment whoever recorded it stays the Recovery Officer's
               alone. See FineController::confirmPayment() and
               editPayment(). */
            'fine.payment.confirm', 'fine.payment.edit',

            // ---- Fine appeals ----
            'fine.appeal.record', 'fine.appeal.respond',

            // ---- Search, export, reference data ----
            'entity.search', 'export.excel', 'export.pdf',
            'checklist.view', 'checklist.publish',

            // ---- Administration ----
            'user.manage', 'district.manage',
            'audit.view.district', 'audit.view.all',
        ];

        foreach ($permissions as $p) {
            Permission::findOrCreate($p, 'web');
        }

        $registrar->forgetCachedPermissions();

        // Building blocks, so the ladder stays readable.
        $field = [
            'inspection.create', 'inspection.followup', 'inspection.edit.own',
            'inspection.view.own', 'document.draft', 'document.edit',
            'document.upload', 'document.sign.inspector', 'fine.suggest',
            'fine.view', 'entity.search', 'checklist.view',
            'export.excel', 'export.pdf',
        ];

        /* fine.appeal.respond is deliberately not in $field or $district:
           the inspection team has no part in answering an appeal against
           its own finding. It belongs to the Director of Inspection
           alone - granted individually below, rather than through a
           building block every senior role would then inherit too -
           so the response is always drafted by the district's own
           Director and never by whoever happens to outrank them. Real
           scoping is still FineAppeal::mayBeDraftedBy(): that Director,
           for this appeal's own district. */

        $district = array_merge($field, [
            'inspection.edit.district', 'inspection.view.district',
            'audit.view.district',
        ]);

        /* document.verify.district and document.verify.city are each one
           stage's own action - the Director's and the Senior Inspector's -
           and are deliberately left out here. Held higher up as well, a
           letter still waiting on the Director could be verified straight
           past them by a Senior or Chief Inspector who happened to hold the
           same permission, which is how a stage meant for one person came
           to answer to six. document.return stays shared: any reviewer may
           still send a letter back, whichever stage holds it. */
        $chief = array_merge($field, [
            'inspection.view.all', 'inspection.view.district',
            'inspection.archive',
            'document.approve', 'document.return', 'document.issue',
            'fine.confirm',
            'checklist.publish',
            'audit.view.all',
        ]);

        /* The Mayors and the DEA work from the same reach as the Chief
           Inspector, with final approval withheld: that signature is the
           Chief Inspector's, and giving it away would leave the approval
           step with no single owner. */
        $oversight = array_values(array_diff($chief, ['document.approve']));

        /* What a Recovery Officer, and its district- and sector-bound
           counterparts, may do - collect what is owed and nothing else.
           The three share this one list; only their geographic reach
           differs, held on the account rather than the permission. */
        $revenue = [
            'inspection.view.all', 'entity.search',
            'fine.view', 'fine.payment.update',
            'export.excel', 'export.pdf',
        ];

        $roles = [

            'Inspector' => $field,

            'Director of Inspection' => array_merge($district, [
                'inspection.archive',
                'document.verify.district',
                'document.return',
                /* Closing an inspection report is the Director's alone.
                   document.verify.district was then a wider thing, reviewing
                   documents in a district generally, and six roles held it -
                   so keying the report's approval to it put every one of
                   them in the signing queue for work they had no part in. */
                'report.approve',
                /* Answering an appeal is the Director's alone too - not
                   the inspection team that found the fault, and not a
                   Senior or Chief Inspector who merely outranks them. */
                'fine.appeal.respond',
            ]),

            'Senior Inspector' => array_merge($field, [
                'inspection.view.all', 'inspection.view.district',
                'document.verify.city',
                'document.return', 'document.issue',
                'fine.confirm',
                'audit.view.all',
                'fine.appeal.record',
            ]),

            'Chief Inspector' => $chief,

            /* The Chief Inspector's reach without the final signature, and
               without the closure approval the Mayors carry. */
            'DEA' => $oversight,

            /* As DEA, plus the one signature that is theirs: a notice that
               shuts a premises, permanently or temporarily. */
            'Lord Mayor' => array_merge($oversight, ['document.approve.closure.permanent']),

            'Vice Mayor' => array_merge($oversight, ['document.approve.closure.temporary']),

            'Secretary' => [
                'inspection.view.all', 'entity.search', 'checklist.view',
                'letter.reference', 'letter.print', 'letter.upload_scan', 'letter.dispatch',
                'fine.suggest', 'fine.view',
                /* The Secretary confirms a fine in any district, and by the
                   same permission loads the paper register. Stated here
                   rather than left to FineSecretarySeeder, so a fresh
                   installation has it too: it was granted on the live
                   platform by that separate seeder alone, which meant the
                   arrangement existed in the database but nowhere in the
                   definition of the role. */
                'fine.confirm',
                'export.excel', 'export.pdf',
                'fine.appeal.record',
            ],

            /* Collects what is owed, nothing more - the only difference
               between these is how much of the city they collect it
               across, decided by district_id/sector on the account
               itself (see User::isSectorBound()), not by a permission.
               An Assistant Recovery Officer narrows differently - not
               by area, but by trust: User::needsPaymentConfirmation()
               holds every payment it records until a Recovery Officer
               reviews it. */
            'Recovery Officer'           => array_merge($revenue, [
                'fine.payment.confirm', 'fine.payment.edit',
            ]),
            /* Confirms too - but only the money collected in the
               district the account is bound to, which is the one thing
               a permission cannot say. The narrowing is
               FinePayment::mayBeConfirmedBy()/awaitingConfirmationBy(),
               reading district_id off the account exactly as this
               role's register and dashboard already do. Correcting or
               removing a payment is deliberately not granted: that
               stays with the Recovery Officer, so a figure another
               officer recorded is still only ever overwritten by one
               office. */
            'District Revenue Officer'   => array_merge($revenue, [
                'fine.payment.confirm',
            ]),
            'Sector Revenue Officer'     => $revenue,
            'Assistant Recovery Officer' => $revenue,

            /* Field inspection work, the same as an Inspector - bound to
               one sector instead of one district, the same way a Sector
               Revenue Officer narrows a Recovery Officer's reach. */
            'Hygiene and Sanitation Officer' => $field,

            'Administrator' => [
                'user.manage', 'district.manage',
                'inspection.view.all', 'entity.search',
                'audit.view.all', 'checklist.view', 'checklist.publish',
                'export.excel', 'export.pdf',
            ],

            /* The Administrator's account management, narrowed to one
               district - the same user.manage, reaching only the
               accounts whose district_id matches this one's, which is
               how every other district-bound role here narrows too.
               Three of the Administrator's permissions are deliberately
               not repeated: district.manage and checklist.publish
               configure the platform for the whole city, which is not a
               district's to decide, and the city-wide view permissions
               give way to their district counterparts. What stops this
               role reaching past its own district is not the list -
               user.manage cannot express an area - it is
               UserController, which scopes every account it reads and
               refuses to assign any role that is not bound to one
               district. See User::administersOwnDistrictOnly(). */
            'District Administrator' => [
                'user.manage',
                'inspection.view.district', 'entity.search',
                'audit.view.district', 'checklist.view',
                'export.excel', 'export.pdf',
            ],
        ];

        foreach ($roles as $name => $perms) {
            Role::findOrCreate($name, 'web')->syncPermissions(array_unique($perms));
        }

        $this->command->info('Seeded ' . count($permissions) . ' permissions across ' . count($roles) . ' roles.');
    }
}
