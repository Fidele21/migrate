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
 *   City Manager             sees the whole city, as the Mayors do
 *   DEA                      sees one district, as its Director does
 *
 * These four sit outside the approval chain by design. They may read
 * every inspection in their scope and export from it, but they hold no
 * signing, verification, approval or issuing permission, and they raise
 * no inspection of their own - oversight must not be able to author the
 * record it oversees.
 *
 * The City Manager is the office the inspection Summary is addressed to -
 * see config/reports.php - and reads the same executive dashboard the
 * figures in it are drawn from, so that a report arriving on a Monday can
 * be opened rather than only read. Addressed, and not the office that
 * sends: transmitting is report.summary.transmit, held by the two
 * inspector offices below and by nobody above them.
 *
 * SUPPORTING ROLES (outside the approval chain):
 *   Secretary                  letter reference, printing, stamping, scan
 *                                upload and dispatch to the premises owner,
 *                                and correction of a reference or a scan
 *                                already standing, on a stated reason -
 *                                across all three districts, and the office
 *                                that loads the paper fine register
 *   District Secretary         the same desk and the same fine register,
 *                                bound to one district: it confirms and
 *                                attaches letters to that district's fines
 *                                and keeps that district's registry alone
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
 * THE ONE STOP CENTER (grants the permit; reads what the Unit made of it):
 *   Chief of Urban Planning    the portal, in full
 *   Director of OSC            the portal, in full
 *   OSC Team Leader            the portal, in full
 *   OSC Officer                the portal, in full
 *
 * Those four deliberately hold identical rights - see $oneStopCenter
 * below for why, and for where the hierarchy goes when it is wanted.
 * None of them holds an inspection, document, letter or fine permission:
 * the Center reads a desk review's outcome through the portal and has no
 * part in the record behind it.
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
               documents in a district. The Director of Inspection alone -
               and, for a desk review's report only, this is the middle
               signature that verifies rather than the one that seals. See
               report.approve.senior below. */
            'report.approve',
            /* The seal on a desk review's report, held by the Senior
               Inspector alone. Every other report still seals on
               report.approve, given by the Director of Inspection; a
               desk review's report takes a third signature above the
               Director's own, because the finding it carries is read
               back at the One Stop Center's own counter and the City
               asked for one more office to stand behind it before that
               happens. See Document::isDeskReviewReport(). */
            'report.approve.senior',
            'document.return',
            'document.issue',

            // ---- Letter handling (Secretary) ----
            'letter.reference', 'letter.print', 'letter.upload_scan', 'letter.dispatch',
            /* Correcting a registry entry that is already standing - a
               mistyped reference, or a signed copy that turns out to be
               the wrong page - after the point at which the ordinary
               steps have closed. Deliberately separate from the four
               above: recording a reference for the first time and
               overwriting one that has already gone out on a letter are
               not the same act, and should not be the same grant. The
               Secretary alone holds it: the registry is this office's own
               record, and letter.reference - which gates the registry
               desk itself - is held by nobody else, so granting it any
               wider would be a grant that could not be reached. Every
               use of it takes a written reason and is kept in
               letter_amendments. See SecretaryController::amendReference(). */
            'letter.amend',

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
            /* Correcting a fine that has already been confirmed, and
               deleting one. Every other route into a fine is one-way -
               the Secretary confirms and may then change nothing, an
               adjustment may only reduce and only before the letter is
               signed, the import screen locks on confirmation - which
               left a row confirmed with the wrong premises name, paid
               figure or status with no remedy at all. This is that
               remedy, and it is narrow in who rather than in what: the
               Senior Inspector alone, never the Secretary who merely
               checks a figure against a letter, and never by widening
               fine.confirm or fine.adjust, which between them are held
               by seven other offices. Every use takes a written reason
               and is kept in fine_amendments. See
               FineOverrideController. */
            'fine.override',

            // ---- Fine appeals ----
            'fine.appeal.record', 'fine.appeal.respond',

            // ---- The One Stop Center portal ----
            /* Reading the portal: the permit register, desk review
               status, the parcels carrying something, and one page per
               UPI. Separate from inspection.view.* on purpose - the
               Center reads a desk review's outcome, not the inspection
               record, and granting it the Unit's own view permissions
               would have opened every other inspection screen with it. */
            'osc.portal',
            /* Saying whether a desk review's submission complies, on
               a review sent back for a decision: one sealed with no
               finding recorded, or a refused file the Center has since
               answered. The Unit's act and not the Center's, and inside
               the Unit it belongs to the two senior offices and the
               district's own Director of Inspection, rather than to
               whoever carried out the reading - a finding changed
               after a report was sealed is a decision somebody answers
               for. Whose files each of the three may reach is scoped
               the ordinary way, by DeskReviewDecisions::visibleTo():
               the senior offices read the whole city and the Director
               reads their own district. See App\Services\DeskReviewDecisions. */
            'review.decide',
            /* Inviting a premises owner to answer an inspection - the
               Premises Owner Portal. An email leaving the building under
               the City's name, carrying a single-purpose key to what was
               found at a named business, so it sits with the two senior
               offices and the district's own Director of Inspection and
               not with the field.

               Reading what comes back is deliberately NOT this
               permission and is granted to nobody, because it needs no
               grant: the officers who may read an inspection may read the
               responses to it, which admits the inspector who conducted
               the visit. They are the person who can say whether the
               photograph attached to a response shows the wall that was
               cracked, and a review queue restricted to this grant would
               have the Chief Inspector deciding clarifications about
               faults they never recorded. See
               OwnerResponseReviewController, and the migration beside
               the seeder that carries this grant to an installation this
               has already run on. */
            'owner.invite',
            /* Loading a permit the Center granted into the register. */
            'osc.permit.load',
            /* Reporting what the Center did about a desk review that
               came back incompliant. It writes the Center's own row and
               never touches the Unit's finding - see
               App\Models\OscAction. */
            'osc.action.record',

            // ---- Sending a report out of the platform ----
            /* Emailing the inspection Summary to the offices the City
               has named - the City Manager, with the Vice Mayor and the
               Director of Inspection copied in. See config/reports.php
               and DashboardController::transmitSummary().

               Its own permission and not a role list, because reading
               these figures and sending them are different acts. Six
               offices read the executive dashboard; this is held by the
               two the Unit asked for - Chief Inspector and Senior
               Inspector - and deliberately not by the offices it is
               addressed to, nor by the Director of Inspection, who is
               copied on what it sends. An office does not transmit a
               report to itself.

               The weekly send holds no permission at all because nobody
               presses it: it runs as reports:weekly-summary, from the
               scheduler, under no account. */
            'report.summary.transmit',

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
            /* Reading the One Stop Center's portal, which is the only
               place the permits the Unit's desk reviews are about can be
               seen at all. Reading and nothing else: osc.permit.load and
               osc.action.record stay with the Center, because loading a
               permit and answering for a refused file are the Center's
               acts and not this office's. See the note beside
               $oneStopCenter below. */
            'osc.portal',
            /* And the decision on a desk review that has come back for
               one. The office asked for this to be theirs and the
               Senior Inspector's alone to start with: before either,
               every officer who could record an inspection could also
               re-decide a sealed finding, which is a great deal of
               authority to have arrived by default. Extended since to
               the district's own Director of Inspection - see the
               Director's own grant below - scoped to their own
               district by DeskReviewDecisions::visibleTo() rather than
               by this permission. */
            'review.decide',
            /* And inviting a premises owner to answer an inspection. The
               same three offices that decide a returned review, for the
               same reason: this one sends a key to an inspection file out
               of the building under the City's name. Scoped to the
               district a Director of Inspection covers by
               OwnerInvitationController, not by this permission - which,
               like every grant in $chief, is city-wide. */
            'owner.invite',
        ]);

        /* The Mayors and the DEA work from the same reach as the Chief
           Inspector, with final approval withheld: that signature is the
           Chief Inspector's, and giving it away would leave the approval
           step with no single owner.

           The Center's portal is withheld as well, and only because
           nobody has asked for it. The two offices that did ask - Chief
           Inspector and Senior Inspector - work the files the Center's
           permits are about; a Mayor reads the city from the executive
           dashboard. Add 'osc.portal' to this list the day the question
           is put, rather than it having arrived here by inheritance.

           And owner.invite, which is withheld on the principle these four
           offices exist for rather than for want of a request. Inviting a
           premises owner to answer an inspection is an act upon the
           record - an email in the City's name, a deadline the business
           is held to, a key to a file - and oversight must not be able to
           author the record it oversees. They read every owner response
           in their scope, because reading is what these offices do; they
           issue none. */
        $oversight = array_values(array_diff($chief, [
            'document.approve', 'osc.portal', 'owner.invite',
        ]));

        /* What a Recovery Officer, and its district- and sector-bound
           counterparts, may do - collect what is owed and nothing else.
           The three share this one list; only their geographic reach
           differs, held on the account rather than the permission. */
        $revenue = [
            'inspection.view.all', 'entity.search',
            'fine.view', 'fine.payment.update',
            'export.excel', 'export.pdf',
        ];

        /* The secretariat's work: the registry desk - reference,
           printing, the signed scan, dispatch and the correction of an
           entry already standing - and the fine register it keeps
           alongside it. The City of Kigali's Secretary and a district's
           own hold this one list and differ by a single line, which is
           how far they see: see the two entries below. Everything that
           narrows a district secretary to its district follows from
           that one difference - SecretaryController scopes the registry
           desk by it, and FineImportController the register - because a
           permission cannot name an area, and the area is held on the
           account as district_id. */
        $secretary = [
            'entity.search', 'checklist.view',
            'letter.reference', 'letter.print', 'letter.upload_scan', 'letter.dispatch',
            /* The registry is this office's own record, so correcting
               an entry in it belongs to the office that keeps it. */
            'letter.amend',
            'fine.suggest', 'fine.view',
            /* The Secretary confirms a fine, and by the same permission
               loads the paper register. Stated here rather than left to
               FineSecretarySeeder, so a fresh installation has it too:
               it was granted on the live platform by that separate
               seeder alone, which meant the arrangement existed in the
               database but nowhere in the definition of the role. */
            'fine.confirm',
            'export.excel', 'export.pdf',
            'fine.appeal.record',
        ];

        /* The One Stop Center's four offices, and the one thing to say
           about them: they hold the same rights.

           That is what the office asked for to start with, and it is
           stated here rather than arranged by four near-identical lists
           so that nobody has to compare them to see it. A Director
           General and an Officer open the same portal, load a permit the
           same way and report on a refused file the same way. The
           hierarchy is real and lives in the org chart; when the Center
           wants it enforced - an Officer loading what a Team Leader then
           confirms, say - it belongs in this list and in the three
           osc.* permissions, not in a screen quietly hiding a button
           from somebody who still holds the right to use it.

           export.excel and export.pdf ride along because every list in
           the portal is something the Center is asked for in a meeting.
           Nothing else does: these roles hold no inspection, document,
           letter or fine permission at all, so the Unit's own screens
           stay shut to them and the portal is the whole of what they
           can reach. */
        $oneStopCenter = [
            'osc.portal', 'osc.permit.load', 'osc.action.record',
            'export.excel', 'export.pdf',
        ];

        $roles = [

            'Inspector' => $field,

            /* ---- The One Stop Center ---- */
            'Chief of Urban Planning' => $oneStopCenter,
            'Director of OSC'  => $oneStopCenter,
            'OSC Team Leader'  => $oneStopCenter,
            'OSC Officer'      => $oneStopCenter,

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
                /* And the decision on a desk review sent back for one -
                   held alongside the two senior offices now, rather
                   than theirs alone. DeskReviewDecisions::visibleTo()
                   keeps a Director to their own district's queue, the
                   same narrowing every other screen here applies to
                   them; it is not a wider grant than report.approve
                   above already is. */
                'review.decide',
                /* And inviting a premises owner to answer an inspection,
                   scoped to this district by OwnerInvitationController
                   the same way every other screen narrows this office.
                   The district's Director answers for its record, which
                   makes them the right person to decide that a business
                   should be asked to respond to it. */
                'owner.invite',
            ]),

            'Senior Inspector' => array_merge($field, [
                'inspection.view.all', 'inspection.view.district',
                'document.verify.city',
                'document.return', 'document.issue',
                'fine.confirm',
                'audit.view.all',
                'fine.appeal.record',
                /* As the Chief Inspector: the Center's portal, read
                   only. Verification at the CoK office is the work this
                   office does, and what the Center granted is half of
                   what a desk review is checking. */
                'osc.portal',
                /* And the decision on a review sent back for one, as the
                   Chief Inspector. */
                'review.decide',
                /* Inviting a premises owner to answer an inspection, as
                   the Chief Inspector - city-wide, like every other grant
                   in this list. */
                'owner.invite',
                /* The seal on a desk review's report, above the
                   district Director's own verification. Held city-wide,
                   like every other grant in this list, and unlike
                   report.approve above it is never scoped to a district
                   - a desk review's report can come from any of them.
                   The office asked for this to be the Senior
                   Inspector's, not the Chief Inspector's: verification
                   at the CoK office and the decision on a returned
                   review are already this office's own work, and the
                   seal follows the same hand. */
                'report.approve.senior',
                /* Correcting a fine that has already been confirmed -
                   the paid figure, the status, the premises name, back
                   to a proposal, or deleted outright. This office
                   alone, deliberately: fine.confirm is held by the
                   Secretary and the Chief Inspector too, and
                   fine.adjust by six roles, and neither could carry
                   this without handing every one of them the power to
                   rewrite a confirmed debt. Every use of it writes a
                   reason to fine_amendments. See
                   FineOverrideController, and the migration beside it
                   that carries this grant to an installation the
                   seeder has already run on. */
                'fine.override',
                /* Emailing the inspection Summary to the City Manager,
                   with the Vice Mayor and the Director of Inspection
                   copied in. One of the two offices the Unit asked to
                   hold it - see the permission's own note above. */
                'report.summary.transmit',
            ]),

            /* As stated in $chief, plus the one thing that is this
               office's and not every holder of $chief's reach: sending
               the Summary out of the platform. Added here rather than to
               $chief itself, because $oversight is carved out of that
               list - see below - and the Mayors, the City Manager and
               the DEA read these figures without sending them. */
            'Chief Inspector' => array_merge($chief, ['report.summary.transmit']),

            /* The Chief Inspector's reach without the final signature, and
               without the closure approval the Mayors carry. */
            'DEA' => $oversight,

            /* As DEA, plus the one signature that is theirs: a notice that
               shuts a premises, permanently or temporarily. And, unlike
               the DEA, the Center's portal - read only, as the Chief
               Inspector and the Senior Inspector hold it: see
               2026_12_03_090000_the_mayors_read_the_centers_portal.php
               for why that grant is also carried in a migration. */
            'Lord Mayor' => array_merge($oversight, ['document.approve.closure.permanent', 'osc.portal']),

            'Vice Mayor' => array_merge($oversight, ['document.approve.closure.temporary', 'osc.portal']),

            /* The office the inspection Summary is addressed to.

               Plain $oversight: the whole city read, nothing signed. The
               two closure signatures are the Mayors' own and are not
               shared out - a notice that shuts a premises is an elected
               office's act - and the Center's portal is withheld for the
               same reason it is withheld from the Mayors, which is that
               nobody has asked for it. Add 'osc.portal' here the day
               the question is put.

               City-wide and never pinned to a district; see
               UserController::CITY_WIDE, which is what actually enforces
               that when an account is created. */
            'City Manager' => $oversight,

            /* The City of Kigali's own secretariat: one registry and one
               fine register, read across all three districts. The
               account is never pinned to a district - UserController
               names it city-wide - so that the office that loads the
               paper register, which arrives as one city-wide sheet, can
               see every row it brought in. */
            'Secretary' => array_merge($secretary, ['inspection.view.all']),

            /* The same desk, kept for one district.
               The city's register grew past what one office could check
               row by row, so the confirming and the letter-attaching are
               done by a secretary in each district - and each of them
               should see their own district's work and no one else's.
               Bound to a district on the account (UserController names
               it district-bound, so a district is required), and given
               the district view permission in place of the city-wide
               one. That single swap is what every narrowing reads:
               FineImportController::scoped() and FineController both
               already fall back to the account's district_id for
               anybody without inspection.view.all, and the registry desk
               narrows the same way through User::coversDistrict(). */
            'District Secretary' => array_merge($secretary, ['inspection.view.district']),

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
