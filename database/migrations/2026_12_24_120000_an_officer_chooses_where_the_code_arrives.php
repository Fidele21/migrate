<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A code by email, as well as a code from the app.
 *
 * The authenticator app asks an officer to set something up before it
 * can be used. An email address every account already has, so this is
 * the method that works on the first sign-in after the feature ships,
 * on a phone that has been lost, and for the roles nobody is making
 * enrol. From here on every account signs in with a second factor,
 * because every account can receive one.
 *
 * Four columns, and they are the owner portal's four under another
 * name - see App\Models\OwnerInvitation::issueOtp() and the config at
 * config/owner_portal.php. The same questions arise (how long does a
 * code live, how many guesses, how often may one be asked for) and
 * they are answered the same way, because an emailed one-time code is
 * an emailed one-time code whoever is typing it.
 *
 *   HASH         what is stored. Never the code itself: a database copy
 *                must not hand over a live credential, exactly as the
 *                owner portal's otp_hash and token_hash do not.
 *
 *   EXPIRES AT   ten minutes, the owner portal's figure.
 *
 *   SENT AT      drives the resend throttle. A screen that mails a
 *                fresh code on every click is a way to flood an
 *                officer's inbox from outside.
 *
 *   ATTEMPTS     guesses at the CURRENT code, reset when a new one is
 *                issued. Five wrong and this code is dead - the officer
 *                asks for another - which is a different thing from the
 *                account lockout and sits alongside it.
 *
 * Nullable throughout. An account with four nulls has no code
 * outstanding, which is every account most of the time.
 *
 * Idempotent, like its neighbours.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'two_factor_email_hash')) {
                $table->string('two_factor_email_hash')->nullable()->after('two_factor_last_used_at');
            }

            if (! Schema::hasColumn('users', 'two_factor_email_expires_at')) {
                $table->timestamp('two_factor_email_expires_at')->nullable()->after('two_factor_email_hash');
            }

            if (! Schema::hasColumn('users', 'two_factor_email_sent_at')) {
                $table->timestamp('two_factor_email_sent_at')->nullable()->after('two_factor_email_expires_at');
            }

            if (! Schema::hasColumn('users', 'two_factor_email_attempts')) {
                $table->unsignedSmallInteger('two_factor_email_attempts')->default(0)
                      ->after('two_factor_email_sent_at');
            }
        });
    }

    /**
     * The columns go. Nothing is lost that matters: they only ever hold
     * a code that was about to expire anyway.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach ([
                'two_factor_email_hash',
                'two_factor_email_expires_at',
                'two_factor_email_sent_at',
                'two_factor_email_attempts',
            ] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
