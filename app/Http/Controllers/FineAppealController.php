<?php

namespace App\Http\Controllers;

use App\Models\Fine;
use App\Models\FineAppeal;
use App\Services\AppealNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Recording an owner's appeal against a fine.
 *
 * The Secretary's act, usually - a statement that an appeal was
 * presented, with whatever evidence came with it, against a fine the
 * owner was already told about - and the Senior Inspector's as well,
 * for an appeal that reaches the City directly. Nothing here decides
 * anything - that is the response letter's part, drafted by the
 * district's Director of Inspection alone.
 *
 * An appeal reaches this screen only while the fine is still open to one:
 * the letter signed, and nothing paid against it yet. See
 * Fine::isAppealable().
 */
class FineAppealController extends Controller
{
    /** Every appeal the signed-in officer may see, newest first. */
    public function index(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.view'), 403);

        $status = $request->query('status');

        $appeals = FineAppeal::with(['fine.entity', 'recorder', 'responseDocument'])
            ->when(! $user->can('inspection.view.all'), fn ($q) => $q->where('district_id', $user->district_id))
            ->when($status, fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('filed_on')
            ->paginate(30)
            ->withQueryString();

        return view('appeal.index', [
            'appeals' => $appeals,
            'status'  => $status,
        ]);
    }

    public function create(Fine $fine)
    {
        abort_unless(auth()->user()->can('fine.appeal.record'), 403);

        $this->assertAppealable($fine);

        return view('fine.appeal-create', ['fine' => $fine]);
    }

    public function store(Request $request, Fine $fine)
    {
        abort_unless(auth()->user()->can('fine.appeal.record'), 403);

        $this->assertAppealable($fine);

        $data = $request->validate([
            'appellant_name'    => ['nullable', 'string', 'max:160'],
            'appellant_contact' => ['nullable', 'string', 'max:60'],
            'grounds'           => ['required', 'string', 'min:10', 'max:4000'],
            'filed_on'          => ['required', 'date', 'before_or_equal:today'],
            'evidence'          => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,tif,tiff'],
        ], [
            'grounds.required' => 'Give the grounds of the appeal.',
            'evidence.max'     => 'That scan is larger than 10 MB. Scan it at a lower resolution.',
            'evidence.mimes'   => 'Attach the appeal letter as a PDF or a scanned image.',
        ]);

        $appeal = DB::transaction(function () use ($data, $fine, $request) {
            $appeal = FineAppeal::create([
                'fine_id'           => $fine->id,
                'district_id'       => $fine->district_id,
                'appellant_name'    => $data['appellant_name'] ?? null,
                'appellant_contact' => $data['appellant_contact'] ?? null,
                'grounds'           => $data['grounds'],
                'filed_on'          => $data['filed_on'],
                'recorded_by'       => auth()->id(),
                'recorded_at'       => now(),
                'status'            => FineAppeal::OPEN,
            ]);

            if ($request->hasFile('evidence')) {
                $file = $request->file('evidence');

                $appeal->forceFill([
                    'evidence_path'        => $file->store('fine-appeals', 'local'),
                    'evidence_name'        => $file->getClientOriginalName(),
                    'evidence_uploaded_at' => now(),
                    'evidence_uploaded_by' => auth()->id(),
                ])->save();
            }

            return $appeal;
        });

        /* Written first, mailed after: a mail failure must not lose the
           appeal that was just recorded. See SignatureRequested's own
           send sites for the same discipline. */
        app(AppealNotifier::class)->notify($appeal);

        return redirect()->route('appeal.show', $appeal)
            ->with('status', 'Appeal recorded. The district Director of Inspection '
                           . 'has been notified.');
    }

    public function show(FineAppeal $appeal)
    {
        abort_unless(auth()->user()->can('fine.view'), 403);

        $appeal->load(['fine.entity', 'fine.inspection.team', 'recorder', 'responseDocument']);

        return view('appeal.show', [
            'appeal'    => $appeal,
            'canDraft'  => $appeal->mayBeDraftedBy(auth()->user()),
        ]);
    }

    public function evidence(FineAppeal $appeal)
    {
        abort_unless(auth()->user()->can('fine.view'), 403);

        abort_unless($appeal->hasEvidence(), 404);
        abort_unless(Storage::disk('local')->exists($appeal->evidence_path), 404,
            'The appeal letter is recorded but the file is missing from storage.');

        return Storage::disk('local')->response(
            $appeal->evidence_path,
            $appeal->evidence_name ?: 'appeal',
            ['Content-Disposition' => 'inline; filename="'
                . addslashes($appeal->evidence_name ?: 'appeal') . '"']
        );
    }

    /**
     * An appeal disputes something that was actually served. A fine
     * whose letter was never signed has stated nothing yet to appeal
     * against.
     */
    private function assertAppealable(Fine $fine): void
    {
        abort_unless($fine->letterSigned(), 422,
            'An appeal can only be recorded once the enforcement letter has been '
            . 'signed and served.');

        /* And only while the figure is still being disputed rather than
           paid. See Fine::isAppealable() for why paying closes the route. */
        abort_unless($fine->isAppealable(), 422,
            'Payment has already been recorded against this fine, so it is no longer '
            . 'open to appeal. An owner who has begun paying has accepted the figure; '
            . 'anything beyond that is for the recovery officers to weigh.');
    }
}
