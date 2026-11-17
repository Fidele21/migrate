<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An officer going away hands their office to a colleague for a period.
 *
 * A public servant is entitled to leave, and the approval chain has one
 * owner at each stage by design - so the Director of Inspection going
 * away for a fortnight stops every report in that district from being
 * approved. This is the answer to that: the officer asks a colleague to
 * stand in, the colleague agrees or declines, and on agreement the
 * colleague exercises that office for the stated period and no longer.
 *
 * Deliberately NOT a row in model_has_roles. Three reasons:
 *
 *  - Nothing would end it. There is no scheduler in this application -
 *    routes/console.php schedules nothing - so a role written in on the
 *    first day has nothing to remove it on the last, and the stand-in
 *    would keep the office for good. Here, "active" is never stored: it
 *    is derived from the dates on every request, so the handover lapses
 *    on its own with nothing needing to run. See RoleDelegation::isActive().
 *
 *  - model_has_roles records what someone IS. A stand-in is not a
 *    Director; they are an Inspector doing a Director's work for eight
 *    days. Keeping that distinct keeps the org chart true, and keeps
 *    every signature honest about which authority produced it.
 *
 *  - A role carries permissions but not reach. district_id lives on the
 *    account, so a handover written as a role grant would move half of
 *    the authority and silently leave the rest behind.
 *
 * The office handed over is stored by name rather than as a role id, so
 * the record still reads correctly if a role is ever renamed or retired -
 * the same reason document_signatures.signer_role is a string.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_delegations', function (Blueprint $table) {
            $table->id();

            /* The officer going away, and the colleague asked to stand
               in. The request runs in that direction: whoever is leaving
               chooses who to ask, and the colleague answers. Consent is
               the point - standing in is real work and real liability,
               and neither is assignable without agreement. */
            $table->foreignId('delegator_id')->constrained('users');
            $table->foreignId('delegate_id')->constrained('users');

            /* The office being handed over, by name. */
            $table->string('office', 60);

            /* How far it reaches, snapshotted when the request is made
               rather than read off the delegator's account later: if
               that account is moved to another district mid-leave, the
               handover must stay what was agreed. Null means city-wide,
               the same as it does on users.district_id. */
            $table->foreignId('district_id')->nullable()->constrained('districts');

            /* The absence. Dates rather than timestamps: leave is
               granted in whole days, and these are read as Kigali days -
               see App\Support\Kigali. */
            $table->date('starts_on');
            $table->date('ends_on');

            /* requested -> accepted | declined, and accepted -> revoked
               where the handover is ended early. Whether an accepted
               handover is in force today is not recorded here; it is
               derived from the dates. */
            $table->string('status', 12)->default('requested');

            /* Why the officer is away, in their own words. Not a leave
               type from a list: this platform is not an HR system and
               has no business holding leave entitlements. It exists so
               the colleague being asked, and anyone reading the trail
               later, can see what the handover was for. */
            $table->text('reason')->nullable();

            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('responded_at')->nullable();
            $table->text('decline_reason')->nullable();

            /* Ended before its stated end. Either party may: the officer
               back early, or the stand-in who can no longer carry it. */
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users');

            $table->timestamps();

            /* The lookup on the hot path: every permission check asks
               whether the signed-in account is standing in for anyone
               today. See User::actingDelegation(). */
            $table->index(['delegate_id', 'status']);
            $table->index(['delegator_id', 'status']);
            $table->index(['office', 'starts_on', 'ends_on']);
        });

        $this->roleColumnWidth(120);
    }

    public function down(): void
    {
        Schema::dropIfExists('role_delegations');

        $this->roleColumnWidth(60);
    }

    /**
     * How much room the two audit columns give the acting officer's role.
     *
     * An acting officer's signature reads "Inspector (acting for Director
     * of Inspection)", which does not fit in the 60 characters those
     * columns were given once a position title is in front of it. They
     * are the record of which authority produced a document, so they have
     * to be able to say so in full rather than silently truncate.
     *
     * Skipped on SQLite, which the test suite runs on. SQLite does not
     * enforce a VARCHAR length at all - it stores the declared type and
     * ignores the bound - so there is nothing to widen there, and asking
     * for it would have Laravel rebuild two tables and their foreign keys
     * to achieve exactly nothing.
     */
    private function roleColumnWidth(int $length): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('document_signatures', function (Blueprint $table) use ($length) {
            $table->string('signer_role', $length)->change();
        });

        Schema::table('document_transitions', function (Blueprint $table) use ($length) {
            $table->string('actor_role', $length)->change();
        });
    }
};
