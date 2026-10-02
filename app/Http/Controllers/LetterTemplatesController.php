<?php

namespace App\Http\Controllers;

use App\Services\LetterTemplates;

/**
 * Which letters the unit can write, and for which inspections.
 *
 * Four letters escalate an enforcement action - improvement, fine,
 * temporary closure, permanent closure - and each inspection type needs
 * its own form of all four, because the instrument cited and the
 * obligation imposed differ by what was inspected.
 *
 * Several types have no approved wording yet. That gap used to surface
 * only when an officer had already drafted the letter, taken it through
 * review, and found the download refused. This page states it up front,
 * so the unit can see what it owes and an officer can see what can be
 * written today.
 */
class LetterTemplatesController extends Controller
{
    public function index()
    {
        abort_unless(auth()->user()->can('document.draft')
                  || auth()->user()->can('inspection.view.all'), 403);

        $rows = LetterTemplates::coverage();

        return view('letter.templates', [
            'rows'      => $rows,
            'required'  => LetterTemplates::requiredTypes(),
            'names'     => collect(LetterTemplates::requiredTypes())
                ->mapWithKeys(fn ($t) => [$t => LetterTemplates::typeName($t)])
                ->all(),
            'expected'  => count($rows) * count(LetterTemplates::requiredTypes()),
            'ready'     => array_sum(array_column($rows, 'ready')),
            'withGaps'  => LetterTemplates::inspectionTypesWithGaps(),
        ]);
    }
}
