<?php

namespace App\Http\Controllers;

use App\Models\Inspection;
use App\Models\InspectionPhoto;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serving an inspection photograph.
 *
 * A photograph is evidence of what was found at a premises, and it used to
 * be a public file: written to the public disk and linked straight off it,
 * so anybody holding the address could open it without signing in, without
 * covering the district and without having had any part in the inspection.
 *
 * It is served from the private disk now, through here, so the question
 * "may this person see this?" is asked before any bytes are sent.
 *
 * The same rule the inspection lists use, because a photograph is part of
 * the inspection and it would be odd for the two to disagree: city-wide
 * viewers see everything, a district viewer sees their own district, and
 * the officers who conducted the visit see their own work wherever it was.
 */
class InspectionPhotoController extends Controller
{
    public function show(Inspection $inspection, InspectionPhoto $photo): StreamedResponse
    {
        /* The photograph has to belong to the inspection in the address.
           Without this, any photograph on the platform could be fetched
           through an inspection the viewer happens to be allowed to see. */
        abort_unless((int) $photo->inspection_id === (int) $inspection->id, 404);

        abort_unless($this->mayView($inspection), 403,
            'You may only view photographs from inspections in your district, '
            . 'or from inspections you carried out.');

        abort_unless($photo->exists(), 404, 'This photograph is no longer on the server.');

        $disk = $photo->disk();

        /* Streamed from the disk rather than read into memory: a report's
           worth of photographs at a few megabytes each is a great deal of
           memory to hold for a response that is just going to be written
           to the socket. */
        /* Shown in the page rather than downloaded - these are rendered in
           an <img> on the inspection and review screens - which is the
           default disposition, taken with the name below. */
        return \Illuminate\Support\Facades\Storage::disk($disk)->response(
            $photo->path,
            $photo->original_name ?: basename($photo->path),
            [
                'Content-Type' => $photo->mimeType(),

                /* Cached by the officer's own browser and by nothing in
                   between. A shared cache holding evidence would undo the
                   point of serving it privately. */
                'Cache-Control' => 'private, max-age=3600, no-transform',
            ]
        );
    }

    /**
     * May this person see this inspection's photographs?
     *
     * Stated here rather than taken from a policy because the inspection
     * has none - viewing an inspection is not checked at all today, which
     * is its own gap and a wider change than this one. The rule is the one
     * the drafts list, the dashboard and the document policy already use,
     * so nothing here is novel.
     */
    private function mayView(Inspection $inspection): bool
    {
        $user = auth()->user();

        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($user->can('inspection.view.all')) {
            return true;
        }

        if ($user->can('inspection.view.district')
            && $user->coversDistrict($inspection->district_id)) {
            return true;
        }

        return $inspection->conductedBy($user);
    }
}
