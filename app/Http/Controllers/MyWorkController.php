<?php

namespace App\Http\Controllers;

use App\Services\MyWork;
use Illuminate\Http\Request;

/**
 * The things behind a figure on the dashboard.
 *
 * A number on its own tells an officer that something is waiting without
 * telling them what, so every count now opens the records it counted. The
 * queries are MyWork's, the same ones that produced the figure.
 *
 * Personal by construction: every set is scoped to the signed-in officer, so
 * there is nothing here to authorise beyond being signed in. Nobody can reach
 * another officer's work through this screen because no parameter names one.
 */
class MyWorkController extends Controller
{
    public function show(Request $request, string $set, MyWork $work)
    {
        abort_unless($work->exists($set), 404);

        $user = $request->user();

        return view('mywork', [
            'set'     => $set,
            'meta'    => MyWork::SETS[$set],
            'records' => $work->listing($set, $user)->paginate(25)->withQueryString(),
            'isDocs'  => in_array($set, MyWork::DOCUMENT_SETS, true),
            'counts'  => collect(MyWork::SETS)
                            ->map(fn ($m, $key) => $work->count($key, $user))
                            ->all(),
        ]);
    }
}
