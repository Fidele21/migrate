<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A password alone no longer signs an inspector in.
 *
 * Four columns on users, and the reason each one is separate from the
 * others is worth stating, because a single "two_factor_enabled" flag
 * would have been shorter and wrong.
 *
 *   SECRET          the shared key the authenticator app holds a copy
 *                   of. Written the moment the QR code is drawn, so
 *                   that reloading the enrolment page does not hand
 *                   out a second key and silently invalidate the one
 *                   already scanned. Encrypted at rest - see the cast
 *                   on App\Models\User.
 *
 *   CONFIRMED AT    the actual switch, and the reason the secret is
 *                   not one. Holding a key proves nothing; typing a
 *                   code it generated proves the app has it. Until
 *                   this is set the account still signs in on its
 *                   password alone, which is what keeps a half-
 *                   finished enrolment from locking somebody out of
 *                   their own account.
 *
 *   RECOVERY CODES  eight single-use codes, for the phone that was
 *                   lost, replaced or wiped. Without them the only way
 *                   back in is an administrator clearing the columns,
 *                   which puts every lost phone on somebody else's
 *                   desk. Encrypted, like the secret, and spent one at
 *                   a time.
 *
 *   LAST USED AT    the 30-second slice of the last code accepted, so
 *                   the same six digits cannot be presented twice.
 *                   Stored as a time rather than the slice number
 *                   because it reads as one in the table; the slice is
 *                   recovered by dividing - see App\Services\TwoFactor.
 *
 * Nullable throughout, and nothing is backfilled: an account that has
 * not enrolled has four nulls and signs in exactly as it did
 * yesterday. Which accounts must enrol is not recorded here at all,
 * because it follows from the role - see
 * User::TWO_FACTOR_REQUIRED_ROLES.
 *
 * Idempotent, like its neighbours. Safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'two_factor_secret')) {
                /* text rather than string: the value stored is the
                   ciphertext of a 32-character base32 key, and Laravel's
                   encryption carries an IV, a MAC and base64 framing
                   around it, which overruns a 255-character column. */
                $table->text('two_factor_secret')->nullable()->after('remember_token');
            }

            if (! Schema::hasColumn('users', 'two_factor_confirmed_at')) {
                $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_secret');
            }

            if (! Schema::hasColumn('users', 'two_factor_recovery_codes')) {
                $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_confirmed_at');
            }

            if (! Schema::hasColumn('users', 'two_factor_last_used_at')) {
                $table->timestamp('two_factor_last_used_at')->nullable()->after('two_factor_recovery_codes');
            }
        });
    }

    /**
     * The columns go, and with them every enrolment.
     *
     * Rolling this back means every officer re-scans a fresh QR code.
     * There is no gentler down(): the secret is the enrolment, and a
     * column that has been dropped cannot be put back with its contents.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach ([
                'two_factor_secret',
                'two_factor_confirmed_at',
                'two_factor_recovery_codes',
                'two_factor_last_used_at',
            ] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
