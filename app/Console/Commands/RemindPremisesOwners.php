<?php

namespace App\Console\Commands;

use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use App\Services\OwnerInvitations;
use App\Support\Kigali;
use Illuminate\Console\Command;

/**
 * Reminds premises owners whose response period is nearly over, and
 * closes the ones that have run out.
 *
 * Registered in routes/console.php to run each morning in Kigali time.
 * Also runnable by hand - `php artisan owners:remind` - so a day the
 * scheduler was down can be caught up without waiting for the next one,
 * and `--dry` prints what it would do without sending anything.
 *
 * TWO JOBS IN ONE COMMAND, deliberately. Reminding and expiring are the
 * same sweep over the same rows at the same moment, and splitting them
 * would mean two commands that have to agree about what "nearly over"
 * means and two chances to schedule only one of them.
 *
 * EXPIRY HERE IS BOOKKEEPING AND NOT ENFORCEMENT. The portal refuses an
 * invitation past its deadline whether or not this has ever run - every
 * guard in OwnerInvitation asks the clock, not the status column. What
 * this does is write the status down so that officers' lists and counts
 * read straight from the column, and record the moment in the audit
 * trail. If this command is never installed, nothing becomes accessible
 * that should not be; the lists simply go on saying "opened" about
 * invitations that are over, which currentStatus() already corrects on
 * the screen.
 */
class RemindPremisesOwners extends Command
{
    protected $signature = 'owners:remind {--dry : List what would be sent, and send nothing}';

    protected $description = 'Remind premises owners before their response deadline, and close expired invitations';

    public function handle(OwnerInvitations $invitations): int
    {
        $dry = (bool) $this->option('dry');

        $this->components->info($dry
            ? 'Dry run — nothing will be sent or changed.'
            : 'Sweeping premises owner invitations.');

        $reminded = $this->sendReminders($invitations, $dry);
        $closed   = $this->closeExpired($dry);

        $this->newLine();
        $this->components->info(
            ($dry ? 'Would remind ' : 'Reminded ') . $reminded . ' '
            . \Illuminate\Support\Str::plural('owner', $reminded)
            . ($dry ? ' and close ' : ' and closed ') . $closed . ' expired '
            . \Illuminate\Support\Str::plural('invitation', $closed) . '.'
        );

        return self::SUCCESS;
    }

    /**
     * One reminder each, a few days out.
     *
     * The window is config's, and the query asks for invitations whose
     * deadline falls inside it and that have not been reminded. Past
     * invitations are excluded by Live(), so a sweep that has not run for
     * a week does not send a flurry of reminders about deadlines that have
     * already gone.
     */
    private function sendReminders(OwnerInvitations $invitations, bool $dry): int
    {
        $lead = (int) config('owner_portal.reminder_days_before', 3);

        $due = OwnerInvitation::with(['entity', 'inspection'])
            ->live()
            ->whereNull('reminded_at')
            ->where('responds_by', '<=', Kigali::today()->addDays($lead)->endOfDay())
            ->get();

        if ($due->isEmpty()) {
            $this->line('  No reminders due.');

            return 0;
        }

        $sent = 0;

        foreach ($due as $invitation) {
            $line = '  ' . str_pad((string) $invitation->daysLeft() . 'd', 5)
                  . ($invitation->entity?->fullName() ?: 'premises not named')
                  . ' — ' . $invitation->email;

            if ($dry) {
                $this->line($line);
                $sent++;

                continue;
            }

            if ($invitations->remind($invitation)) {
                $this->line($line);
                $sent++;
            } else {
                /* remind() refuses where the invitation has since been
                   answered or withdrawn - between the query above and this
                   line, an owner may well have submitted. Said rather than
                   swallowed, because a reminder that silently does nothing
                   is indistinguishable from a mail server that is down. */
                $this->line($line . '  (skipped — no longer open)');
            }
        }

        return $sent;
    }

    /**
     * Write down the ones that have run out.
     *
     * Only the status and one audit line. Nothing is deleted: an expired
     * invitation and everything the owner drafted against it stays exactly
     * where it is, because an officer granting an extension next week
     * needs the draft to still be there, and because a record of what a
     * business was asked and did not answer is part of the file.
     */
    private function closeExpired(bool $dry): int
    {
        $expired = OwnerInvitation::with('entity')
            ->whereNull('revoked_at')
            ->whereNull('submitted_at')
            ->where('responds_by', '<=', now())
            ->whereNotIn('status', [OwnerInvitation::EXPIRED, OwnerInvitation::SUBMITTED,
                                    OwnerInvitation::REVOKED])
            ->get();

        if ($expired->isEmpty()) {
            return 0;
        }

        $this->newLine();
        $this->line('  Closing:');

        foreach ($expired as $invitation) {
            $this->line('    ' . ($invitation->entity?->fullName() ?: 'premises not named')
                . ' — due ' . $invitation->deadlineLabel());

            if ($dry) {
                continue;
            }

            $invitation->forceFill(['status' => OwnerInvitation::EXPIRED])->save();

            $invitation->record(
                OwnerInvitationEvent::EXPIRED,
                OwnerInvitationEvent::SYSTEM,
                null,
                [
                    'responds_by' => $invitation->responds_by->toDateTimeString(),
                    'opened'      => $invitation->first_opened_at !== null,
                    'verified'    => $invitation->verified_at !== null,
                    'drafted'     => $invitation->responses()->count(),
                ],
                /* No request to attach: this arrives from a scheduler and
                   from nowhere in particular, so the IP and agent columns
                   are left null rather than filled with the console's
                   nothing. */
                request: null,
            );
        }

        return $expired->count();
    }
}
