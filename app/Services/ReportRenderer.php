<?php

namespace App\Services;

use App\Models\Inspection;
use App\Models\User;

/**
 * Builds the inspection report document.
 *
 * One place, because two callers need the same bytes for different reasons:
 * the download an officer asks for, and the artefact frozen when the report
 * is sealed. If these diverged by so much as a footer, a sealed report would
 * fail its own verification and nobody could say why - so the rendering is
 * shared rather than duplicated, and that is the whole reason this class
 * exists.
 */
class ReportRenderer
{
    /**
     * Word-flavoured HTML, as the download has always produced.
     *
     * $seal carries what only exists at sealing time - the verification token
     * and the moment of sealing. They have to be inside the file before it is
     * signed, because the signature covers the bytes: a token added afterwards
     * would either break the signature or be absent from the document, and a
     * report nobody can trace back to a verification page is no better than a
     * photocopy.
     *
     * @param  array{verifyToken?: string, sealedAt?: \Illuminate\Support\Carbon}  $seal
     */
    public function html(Inspection $inspection, array $seal = []): string
    {
        $inspection->load([
            'entity.upis', 'template.sections.items', 'answers', 'team', 'photos', 'faults.fault',
        ]);

        return view('inspection.report-word', [
            'inspection'  => $inspection,
            'answers'     => $inspection->answers->keyBy('item_id'),
            'history'     => $inspection->entity->inspections,
            'director'    => $this->directorFor($inspection),
            'verifyToken' => $seal['verifyToken'] ?? null,
            'sealedAt'    => $seal['sealedAt'] ?? null,
        ])->render();
    }

    /**
     * The same report, as markup TCPDF can read.
     *
     * A separate template rather than the Word one: TCPDF understands a small
     * subset of HTML and none of Word's mso- markup, and serving both from one
     * file produced a document that was wrong in both.
     *
     * @param  array{verifyToken?: string, sealedAt?: \Illuminate\Support\Carbon}  $seal
     */
    public function pdfHtml(Inspection $inspection, array $seal = []): string
    {
        $inspection->load([
            'entity.upis', 'template.sections.items', 'answers', 'team', 'photos', 'faults.fault',
        ]);

        return view('inspection.report-pdf', [
            'inspection'  => $inspection,
            'answers'     => $inspection->answers->keyBy('item_id'),
            'history'     => $inspection->entity->inspections,
            'director'    => $this->directorFor($inspection),
            'verifyToken' => $seal['verifyToken'] ?? null,
            'sealedAt'    => $seal['sealedAt'] ?? null,
        ])->render();
    }

    /** A filename an officer will recognise in their downloads folder. */
    public function filename(Inspection $inspection, string $extension = 'doc'): string
    {
        return 'Inspection-Report-'
            . preg_replace('/[^A-Za-z0-9]+/', '-', $inspection->entity->name) . '-'
            . $inspection->inspection_date->format('Y-m-d') . '.' . $extension;
    }

    /**
     * The Director who covers the premises, not the one who covers the officer.
     *
     * district_id on an inspection is the inspector's own district, so a
     * Kicukiro inspector recording a Nyarugenge site had Kicukiro's Director
     * named above the words "Nyarugenge District". A report signed on that
     * basis would be wrong on its face.
     */
    private function directorFor(Inspection $inspection): ?User
    {
        return User::whereHas('roles', fn ($q) => $q->where('name', 'Director of Inspection'))
            ->where('is_active', true)
            ->get()
            ->first(fn ($u) => $u->coversDistrict($inspection->district_id));
    }
}
