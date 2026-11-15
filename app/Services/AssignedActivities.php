<?php

namespace App\Services;

use App\Http\Controllers\InspectionTypeController;
use App\Models\Assignment;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Which inspections an officer may start - the activities they were
 * actually given.
 *
 * A field officer used to be offered every live category on the
 * platform, whether or not any of it was theirs to do. So the Inspect
 * button opened a menu of eleven things, of which the officer's own
 * work plan might name one, and the choice of what to go and inspect
 * was theirs rather than the office's. Work is dispatched here - see
 * App\Models\Assignment - and this makes the button say so: it offers
 * the categories the officer holds an assignment in, and where they hold
 * none, it offers nothing and says who gives work out.
 *
 * It binds the officers work is dispatched *to*, and not the ranks that
 * dispatch it. A Director of Inspection, a Senior or Chief Inspector,
 * the DEA and the Mayors each keep every category: they hand work down,
 * they answer for a district or the city rather than for a list of
 * visits, and an officer who can create an assignment for themselves in
 * a moment is not meaningfully restricted by being asked to.
 *
 * Nothing here is about permission - that is inspection.create, and it
 * is asked first, everywhere it was asked before. This is about which
 * of the categories that permission covers are this officer's today.
 */
final class AssignedActivities
{
    /**
     * The roles whose fieldwork is given to them rather than chosen by
     * them. Everybody else who may record an inspection keeps the lot.
     *
     * Which is to say the Director of Inspection, the Senior Inspector
     * and the Chief Inspector inspect whatever they judge needs
     * inspecting, assigned or not - settled deliberately, not left to
     * fall out of a list. Add a rank here and you have told it to wait
     * to be given work.
     */
    public const DISPATCHED_TO = ['Inspector', 'Hygiene and Sanitation Officer'];

    /** Is this officer held to the work they were given? */
    public static function binds(User $user): bool
    {
        return $user->hasAnyRole(self::DISPATCHED_TO);
    }

    /**
     * The type codes this officer holds work in.
     *
     * Asked of assignments the way the rest of the platform asks it -
     * theirs if they are a member of one that has not been cancelled,
     * which is the same rule App\Services\InspectorMarks reads.
     *
     * An assignment past its due date still counts. The work was given
     * and has not been done; refusing to let it be recorded would make
     * overdue work impossible to record at all, and lateness is already
     * answered for - it costs marks, see InspectorMarks.
     *
     * @return array<int, string>
     */
    public static function codesFor(User $user): array
    {
        return Assignment::where('status', '!=', Assignment::CANCELLED)
            ->whereHas('members', fn ($q) => $q->where('users.id', $user->id))
            ->pluck('type_code')
            ->unique()
            ->values()
            ->all();
    }

    /** May this officer start an inspection of this category now? */
    public static function mayStart(User $user, string $code): bool
    {
        return ! self::binds($user) || in_array($code, self::codesFor($user), true);
    }

    /**
     * Why not, in words the officer can act on - who to ask, rather
     * than "forbidden".
     */
    public static function refusalFor(User $user, string $code): string
    {
        try {
            $type = InspectionTypeController::resolve($code)['name'];
        } catch (\Throwable $e) {
            $type = Str::headline($code);
        }

        return self::codesFor($user) === []
            ? 'No work has been assigned to you yet, so there is nothing to inspect. '
              . 'Your Director of Inspection dispatches the work; it appears on your '
              . 'dashboard and in My Box as soon as it does.'
            : $type . ' is not among the activities assigned to you. You may record the '
              . 'work you were given; ask your Director of Inspection if this category '
              . 'should be yours as well.';
    }

    /**
     * The category groups to offer this officer, in the shape the config
     * holds them, with the groups that have nothing left dropped.
     *
     * Read by the Inspect button, so the menu and the two screens behind
     * it - Add File and the checklist itself - cannot disagree about
     * what is on offer.
     *
     * @return array<string, array{label: string, types: array<string, array>}>
     */
    public static function groupsFor(User $user): array
    {
        $groups = config('inspection_types.groups', []);

        if (! self::binds($user)) {
            return $groups;
        }

        $mine = self::codesFor($user);
        $out  = [];

        foreach ($groups as $key => $group) {
            $types = collect($group['types'] ?? [])
                ->filter(fn ($type, $code) => in_array($code, $mine, true))
                ->all();

            if ($types !== []) {
                $out[$key] = ['label' => $group['label'], 'types' => $types];
            }
        }

        return $out;
    }
}
