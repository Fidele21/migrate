<?php

namespace App\Http\Controllers;

use App\Models\Entity;
use App\Services\PremisesLookup;
use Illuminate\Http\Request;

/**
 * A parcel of land, and the buildings standing on it.
 *
 * A UPI identifies a parcel, not a building. One parcel often carries
 * several buildings in separate occupancy - three houses behind one
 * gate, each with its own owner - and each is inspected and served its
 * own letter. Nothing in the platform showed that: a parcel was
 * assumed to be one premises, so an officer had no way to see the
 * neighbours and no way to say which building they had visited.
 *
 * Two things here. A page listing what stands on a parcel, so the
 * question can be answered by looking. And a lookup the inspection
 * form calls - as the UPI is typed, or when the officer presses Search
 * - so the officer is told what is already recorded there before they
 * describe a building, which is what stops a second record of a
 * building that already exists and what stops a neighbour being taken
 * for it.
 *
 * The lookup answers from App\Services\PremisesLookup rather than from
 * Entity directly, so the day the unit is given a feed from the land
 * registry or another City system, that source is added in one place
 * and this endpoint keeps its shape.
 */
class ParcelController extends Controller
{
    public function __construct(private PremisesLookup $lookup) {}

    /** Everything standing on one parcel. */
    public function show(Request $request, string $upi)
    {
        $buildings = Entity::onParcel($upi);

        abort_if($buildings->isEmpty(), 404, 'No premises are recorded on parcel ' . $upi . '.');

        $buildings->load(['inspections' => fn ($q) => $q->with('documents')]);

        return view('parcel.show', [
            'upi'       => $upi,
            'buildings' => $buildings,
        ]);
    }

    /**
     * What is already recorded on a parcel, for the inspection form.
     *
     * Answers as the UPI is typed and when the officer presses Search,
     * so the neighbours are seen before a building is described rather
     * than after one is saved over. Read-only and keyed on a parcel the
     * officer has typed in full, so it tells them nothing they could
     * not reach from the register.
     *
     * The inspection type is passed so the premises already inspected
     * under that kind come first - almost always the one meant - while
     * the rest still show: a hotel inspected for hygiene and for
     * wastewater is one building, and an officer who cannot see the
     * other record will make a second one.
     */
    public function lookup(Request $request)
    {
        $data = $request->validate([
            'upi'  => ['required', 'string', 'max:60'],
            'type' => ['nullable', 'string', 'max:40'],
        ]);

        $upi = trim($data['upi']);

        $buildings = $this->lookup->onParcel($upi, $data['type'] ?? null);

        return response()->json([
            'upi'       => $upi,

            /* Said plainly, so the form can tell "this parcel holds
               nothing" apart from "you have not finished typing it". The
               two need different words on screen and the officer should
               never have to guess which they are looking at. */
            'whole_upi' => PremisesLookup::isWholeUpi($upi),

            'buildings' => $buildings,
        ]);
    }
}
