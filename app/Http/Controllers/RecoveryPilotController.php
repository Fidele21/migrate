<?php

namespace App\Http\Controllers;

use App\Services\RecoveryDashboard;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The recovery desk, drawn by Vue instead of Blade.
 *
 * A pilot, deliberately at its own address: /recovery, beside the
 * Blade dashboard at / rather than instead of it. Both read the same
 * App\Services\RecoveryDashboard, so the two screens cannot disagree
 * about a figure - only about how it is laid out, which is the thing
 * being piloted. When the Vue version wins, DashboardController::recovery()
 * becomes a redirect here and the Blade view is deleted; nothing else
 * has to move.
 *
 * Who may open it is exactly who may open the Blade one: the four
 * revenue roles, whose reach is already narrowed inside the service
 * by district_id and sector on the account. The Lord Mayor and the
 * Vice Mayor read the same figures too, but through the Blade screen
 * directly - see DashboardController::recoveryDesk() - rather than
 * through this pilot.
 */
class RecoveryPilotController extends Controller
{
    /** The roles whose dashboard this is. */
    private const ROLES = [
        'Recovery Officer',
        'District Revenue Officer',
        'Sector Revenue Officer',
        'Assistant Recovery Officer',
    ];

    public function __construct(private RecoveryDashboard $dashboard) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        /* fine.view alone is not enough - a Secretary and a Chief
           Inspector both hold it and neither works this desk. The
           role list is the same one DashboardController::index()
           routes to recovery(), stated here because a controller
           reached directly by URL cannot rely on that routing having
           happened. */
        abort_unless($user->hasAnyRole(self::ROLES) && $user->can('fine.view'), 403);

        $role = $user->roles->pluck('name')->first() ?? 'Recovery Officer';

        return Inertia::render('Recovery/Dashboard', array_merge(
            $this->dashboard->build($user, $role, $request),
            [
                /* The district/sector/cell tree, so the filter bar can
                   narrow one select by the one above it without a
                   round trip per keystroke. The Blade screens get this
                   from a global the layout prints; an Inertia page has
                   no layout to read it from, and 2KB of JSON is
                   cheaper than three more endpoints. */
                'locations' => config('kigali'),
            ],
        ));
    }
}
