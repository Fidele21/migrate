<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The invitation that lets a premises owner answer one inspection.
 *
 * This row is a credential. It is the only thing standing between the
 * public internet and what an inspection found at a named business, so
 * three things about its shape are deliberate:
 *
 *   token_hash and not token. What goes in the email is never stored.
 *   A database copy, a backup, a careless log line or a read-only
 *   reporting account would otherwise each be a set of working keys to
 *   every premises that has ever been invited. The column holds a
 *   SHA-256 of the token and the lookup hashes what it was given, so
 *   this table can be read in full by somebody who still cannot open a
 *   single portal. There is no path in the application that recovers a
 *   token: a lost link is re-issued, never retrieved.
 *
 *   otp_hash, and attempts beside it. The link proves possession of a
 *   URL and nothing else - links get forwarded - so a code goes to the
 *   registered address and has to come back. It is hashed for the same
 *   reason the token is, expires on its own clock, and the attempt count
 *   lives here rather than in a cache so that it survives a flush and so
 *   an officer can see that somebody was guessing.
 *
 *   One inspection and one premises, named on the row. Not derived at
 *   request time from anything the visitor sends. Every authorisation
 *   check in the portal reads these two columns, which is what makes an
 *   invitation incapable of reaching a second inspection however the
 *   request is shaped.
 *
 * The status column is the single answer to "may this still be used?",
 * but it is never trusted alone: App\Models\OwnerInvitation re-checks the
 * dates on every request, because a status is only as current as the last
 * thing that wrote it and an expiry must not wait on a scheduled job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_invitations', function (Blueprint $table) {
            $table->id();

            /* What is being answered. Both named, though the premises is
               reachable through the inspection: the portal authorises
               against both, and a check that has to join to find its own
               subject is a check somebody will one day write without the
               join. */
            $table->foreignId('inspection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained('entities')->cascadeOnDelete();

            /* Who was invited. Taken from the premises record where it has
               an address, or typed by the officer - a property manager or
               an authorised representative acting for the owner, which is
               ordinary and is why the name is recorded separately rather
               than assumed to be the owner's. */
            $table->string('email', 180);
            $table->string('recipient_name', 160)->nullable();
            /* "Owner", "Property manager", "Authorised representative" -
               as the officer described them. Shown on the review screen so
               the inspector reading a response knows who answered. */
            $table->string('recipient_role', 60)->nullable();

            /* The credential. Unique so an issued token can never be
               issued twice, and indexed because every portal request is a
               lookup on it. */
            $table->char('token_hash', 64)->unique();

            /* Proving the address. Null between verifications. */
            $table->string('otp_hash')->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->timestamp('otp_sent_at')->nullable();
            $table->unsignedSmallInteger('otp_attempts')->default(0);

            /* What the owner is being asked to meet, and when the link
               itself stops answering. See config/owner_portal.php for why
               these are two dates and not one. */
            $table->timestamp('responds_by');
            $table->timestamp('expires_at');

            /*
             | pending    issued, never opened
             | opened     the link has been followed, the address unproven
             | verified   a code came back; the findings are readable
             | submitted  the owner has formally answered. Final.
             | expired    the deadline passed with no submission
             | revoked    an officer withdrew it
             |
             | Final states are final: nothing in the application moves a
             | row out of submitted or revoked.
             */
            $table->string('status', 20)->default('pending');

            /* Who invited them. An invitation is an official act of the
               Unit and answers to an officer by name. */
            $table->foreignId('created_by')->constrained('users');

            /* What happened to it, in the order it happens. Every one of
               these is also an owner_invitation_events row; they are
               duplicated here because a list of thirty invitations should
               not have to aggregate an audit table to say which have been
               opened. */
            $table->timestamp('first_opened_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reminded_at')->nullable();

            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users');
            $table->string('revoked_reason', 300)->nullable();

            /* Asking for more time. One request stands at a time; the
               history of every request and answer is in the event log.
               `extension_days` is what was asked for, kept after the
               decision so the row says what was granted or refused. */
            $table->timestamp('extension_requested_at')->nullable();
            $table->string('extension_reason', 300)->nullable();
            $table->unsignedSmallInteger('extension_days')->nullable();
            $table->timestamp('extension_decided_at')->nullable();
            $table->foreignId('extension_decided_by')->nullable()->constrained('users');
            $table->string('extension_outcome', 20)->nullable();   // granted | refused

            $table->timestamps();

            /* The officer's list: this inspection's invitations, newest
               first. And the reminder command's sweep, which asks for
               everything live with a deadline inside the window. */
            $table->index(['inspection_id', 'created_at']);
            $table->index(['status', 'responds_by']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_invitations');
    }
};
