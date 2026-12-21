<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Immutable record of everything that happens to an owner invitation.
 *
 * Insert only. Never updated, never deleted, no soft delete, and note the
 * absence of updated_at - the same rule document_transitions states, for
 * the same reason: a row that can be modified is not an audit trail.
 *
 * This table is the answer to questions that will be asked by somebody
 * who does not work here. An owner says they were never invited; an owner
 * says they answered and the Unit lost it; an owner says the link was
 * dead before the deadline; a lawyer asks who opened the portal and from
 * where. None of those can be settled from the invitation row alone,
 * because the invitation row only ever shows its latest state.
 *
 * Both sides are recorded, which is the point. Officers' acts - issuing,
 * reminding, revoking, deciding an extension, deciding a response - carry
 * actor_id. The owner's acts carry none, because there is no account to
 * name: they are identified by the invitation they hold, and by the
 * address and agent the request arrived with. A failed code attempt is
 * recorded exactly as a successful one is; a verification trail that only
 * keeps the successes cannot show that somebody was guessing.
 *
 * `detail` is JSON rather than columns because these events are not
 * alike: a revocation has a reason, an extension has a number of days, a
 * mail send has a provider outcome, a failed OTP has an attempt number.
 * Columns for the union of that would be mostly null and would need a
 * migration every time a new event is recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_invitation_events', function (Blueprint $table) {
            $table->id();

            $table->foreignId('owner_invitation_id')->constrained()->cascadeOnDelete();

            /* What happened, from App\Models\OwnerInvitationEvent's own
               constants. Stated as a string rather than an enum so that
               recording a new kind of event is a line of code and not a
               schema change on a table nobody should be altering. */
            $table->string('event', 40);

            /* officer | owner | system - who acted. "system" is the
               scheduler: a reminder sent, an expiry noticed. */
            $table->string('actor_type', 10);
            $table->foreignId('actor_id')->nullable()->constrained('users');

            /* How the request arrived. Null for a scheduled job, which
               arrives from nowhere. */
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            $table->json('detail')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['owner_invitation_id', 'created_at']);
            $table->index(['event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_invitation_events');
    }
};
