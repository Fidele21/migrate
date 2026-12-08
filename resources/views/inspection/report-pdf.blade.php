{{--
  The inspection report as a PDF.

  Separate from report-word.blade.php because TCPDF reads a small subset of
  HTML and none of Word's mso- markup: no flexbox, no grid, no shorthand
  borders on cells, and CSS only from a single <style> block or inline. Trying
  to serve both from one template produced a document that was wrong in both.

  What must stay true of this file: it is the document that gets signed, so
  everything shown here is inside the signature, and nothing here may vary
  between two renderings of the same sealed report - no now(), no random
  ordering, nothing read from the session.
--}}
@php
  $e       = $inspection->entity;
  $faults  = $inspection->faults ?? collect();
  $answers = $answers ?? collect();

  $hasChecklist = $inspection->template && $inspection->template->sections->count();

  /* A wastewater inspection has no checklist: its substance is the treatment
     system's own record. Omitting this section left the sealed report for
     such an inspection describing nothing that was inspected.

     Read through WastewaterFacts because those findings live in two places -
     a detail record for some inspections, columns on the inspection itself
     for most - and reading only the first left 49 of 78 reporting that no
     record was found while their findings sat in the database. */
  /* Asked as "are there wastewater findings", not "is this instead of a
     checklist". Several inspections carry both, and gating the section on
     the absence of a checklist hid the treatment system's record on every
     one of them - including inspection 224, whose plant details were
     recorded in full and printed nowhere. What was recorded gets reported. */
  $ww = \App\Services\WastewaterFacts::for($inspection);
  $WW = \App\Models\WastewaterInspection::class;

  $n   = 0;
  $num = function () use (&$n) { return ++$n; };

  $sPremises = $num();
  $sSummary  = $hasChecklist ? $num() : null;
  $sFindings = $hasChecklist ? $num() : null;
  $sWaste    = ($ww || $inspection->type_code === 'waste_water') ? $num() : null;
  $sFaults   = $faults->count() ? $num() : null;
  $sObs      = $inspection->observations ? $num() : null;
  $sRec      = $inspection->recommendations ? $num() : null;
  $sDec      = $inspection->decisions() ? $num() : null;
  $sPhotos   = $inspection->photos->count() ? $num() : null;
  $sSign     = $num();

  /* The unit's own name for this kind of inspection, from the file that
     declares the categories. A match stood here naming three of them and
     calling everything else a building, so a desk review was headed
     "Inspection Unit - Building Inspection". See Inspection::typeName(). */
  $unitName = $inspection->typeName();

  /* Read through the disk, and embedded, because a PDF opened on another
     machine cannot reach a path on this server. */
  $inline = function (?string $path, int $limit = 2_000_000): ?string {
      if (! $path) { return null; }
      /* Whichever disk holds it: the letterhead and the signatures are
         public, an inspection photograph is private, and a photograph
         taken before that change is still on the public disk. */
      $disk = \App\Services\StoredImage::diskFor($path);
      if (! $disk->exists($path) || $disk->size($path) > $limit) { return null; }
      return 'data:' . ($disk->mimeType($path) ?: 'image/jpeg')
           . ';base64,' . base64_encode($disk->get($path));
  };

  /**
   * A photograph for the report, shrunk to fit rather than dropped.
   *
   * A third of the photographs on the platform are larger than the old
   * inlining limit, and they were skipped in silence - the report simply
   * showed fewer photographs than were taken, with nothing saying so. In a
   * document that may be produced in court, evidence disappearing without a
   * gap in the numbering is indistinguishable from evidence being removed.
   *
   * So a large photograph is re-encoded smaller, and only if that cannot be
   * done does the report say so in the photograph's place.
   */
  $photograph = function (?string $path): ?string {
      if (! $path) { return null; }

      /* Whichever disk holds it: the letterhead and the signatures are
         public, an inspection photograph is private, and a photograph
         taken before that change is still on the public disk. */
      $disk = \App\Services\StoredImage::diskFor($path);

      if (! $disk->exists($path)) { return null; }

      $bytes = $disk->get($path);
      $mime  = $disk->mimeType($path) ?: 'image/jpeg';

      if (strlen($bytes) <= 1_600_000) {
          return 'data:' . $mime . ';base64,' . base64_encode($bytes);
      }

      /* Down to what an A4 page can actually show. A printed photograph is
         about 150mm across at 150dpi, so beyond ~900px nothing is gained on
         the page and everything is paid for in file size. */
      $image = @imagecreatefromstring($bytes);

      if ($image === false) { return null; }

      $scaled = imagescale($image, min(900, imagesx($image)));
      imagedestroy($image);

      if ($scaled === false) { return null; }

      ob_start();
      imagejpeg($scaled, null, 78);
      $small = (string) ob_get_clean();
      imagedestroy($scaled);

      return $small === '' ? null : 'data:image/jpeg;base64,' . base64_encode($small);
  };

  $signatures = collect();
  if ($report = $inspection->report()) {
      $signatures = $report->signatures->keyBy('signer_id');
  }
@endphp

@php
  /* Embedded, because a PDF read on another machine cannot fetch anything
     from this server. The City's mark ships with the code; the wide
     letterhead artwork is optional and only used where an installation has
     uploaded one. */
  $mark       = \App\Services\Branding::embedded();
  $letterhead = \App\Services\Branding::letterhead();
@endphp

<style>
  /* Matched to report-word.blade.php so the two documents are recognisably
     the same report: the City's cyan, the same grey label cells and hairline
     borders, the same type sizes. Spacing is deliberately tighter than a
     screen would want - a report runs to several pages and every line of
     padding is paid for in paper. */
  h1     { font-size: 14pt; font-weight: bold; color: #34A8DB; text-align: center; }
  h2     { font-size: 10.5pt; font-weight: bold; color: #34A8DB; }
  .rep   { font-size: 7.5pt; color: #606874; font-weight: bold; }
  .city  { font-size: 15pt; font-weight: bold; color: #34A8DB; }
  .unit  { font-size: 9pt; color: #606874; }
  .ref   { text-align: center; font-size: 8pt; color: #606874; }
  table  { font-size: 8.5pt; }
  th     { background-color: #f2f4f7; font-weight: bold; font-size: 7.5pt; color: #606874; }
  .k     { background-color: #f2f4f7; font-size: 8pt; color: #606874; }
  .small { font-size: 7.5pt; color: #606874; }
  .ok    { color: #2E7D32; font-weight: bold; }
  .bad   { color: #C62828; font-weight: bold; }
  .na    { color: #707784; }
  .cmt   { font-size: 7.5pt; color: #606874; font-style: italic; }
  .signame { font-size: 8.5pt; font-weight: bold; }
  .sigrole { font-size: 7.5pt; color: #34A8DB; font-weight: bold; }
  .foot  { font-size: 7.5pt; color: #606874; text-align: center; }
</style>

@if($letterhead)
  <img src="{{ $letterhead }}" width="520">
  <div class="unit">Inspection Unit &mdash; {{ $unitName }} Inspection</div>
@else
  <table border="0" cellpadding="0">
    <tr>
      <td width="14%">@if($mark) <img src="{{ $mark }}" width="56"> @endif</td>
      <td width="86%">
        <div class="rep">REPUBLIC OF RWANDA</div>
        <div class="city">CITY OF KIGALI</div>
        <div class="unit">Inspection Unit &mdash; {{ $unitName }} Inspection</div>
      </td>
    </tr>
  </table>
@endif

<h1>INSPECTION REPORT</h1>

{{-- No reference line on a desk review. A case reference is stamped when
     the Secretary registers the letter and a review has none to register,
     so the line could only ever promise one that will not come; the kind
     of application it also carried is stated properly in the particulars
     below, under its own name rather than as "Ncp". --}}
@unless($inspection->letterNeverApplies())
  <div class="ref">
    @if($inspection->case_reference)
      Ref N&deg; {{ $inspection->case_reference }}
    @elseif(! $inspection->letterIsRequired())
      {{-- No letter will follow this one, so the reference cannot be
           promised "upon issue of the letter": a compliant finding
           requires nothing of the owner, and one the inspection team
           decided needs no letter has none to issue. The two categories
           that never owe a letter do not reach this line at all - see
           the @unless above. --}}
      Reference to be assigned
    @else
      Reference to be assigned upon issue of the letter
    @endif
    &middot; Visit {{ $inspection->visit_number ?: 1 }}@if(count($history) > 1) of {{ count($history) }} @endif
    @if($inspection->stage) &middot; {{ \Illuminate\Support\Str::headline($inspection->stage) }} @endif
  </div>
@endunless

<h2>{{ $sPremises }}. Particulars of the premises</h2>
<table border="1" cellpadding="2">
  <tr>
    <td class="k" width="22%">Premises</td><td width="28%">{{ $e->name ?? '—' }}</td>
    <td class="k" width="22%">UPI</td><td width="28%">{{ $e->upi ?: '—' }}</td>
  </tr>
  <tr>
    <td class="k">Owner</td><td>{{ $e->owner ?: '—' }}</td>
    <td class="k">Telephone</td><td>{{ $e->telephone ?: '—' }}</td>
  </tr>
  <tr>
    <td class="k">Location</td>
    <td colspan="3">{{ collect([$e->district, $e->sector, $e->cell, $e->village])
            ->filter()->implode(', ') ?: '—' }}@if($e->latitude && $e->longitude)
      &nbsp; <span class="small">({{ $e->latitude }}, {{ $e->longitude }})</span> @endif</td>
  </tr>
  <tr>
    <td class="k">Date of inspection</td>
    <td>{{ $inspection->inspection_date?->format('j F Y') ?? '—' }}</td>
    <td class="k">Visit type</td>
    <td>{{ $inspection->visit_type ? \Illuminate\Support\Str::headline($inspection->visit_type) : '—' }}</td>
  </tr>
  @if($inspection->type_code === 'desk_review')
    {{-- What the review was of. The kind of application decides which
         checklist it was scored against, so a report that does not state
         it cannot be read against the right one - and it is named here as
         the unit names it, not as the code in the stage column. Gated on
         the category itself rather than letterNeverApplies(), which a
         substructure-stage construction visit now also answers true to
         but has no "application" to name. --}}
    <tr>
      <td class="k">Kind of application</td>
      <td>{{ config('construction.desk_review_kinds.' . $inspection->stage)
              ?: ($inspection->stage ? \Illuminate\Support\Str::upper($inspection->stage) : '—') }}</td>
      <td class="k">Application N&deg;</td>
      <td>{{ $inspection->application_number ?: '—' }}</td>
    </tr>
  @endif
  @if($inspection->building_category || $inspection->building_status)
    <tr>
      <td class="k">Building category</td><td>{{ $inspection->building_category ?: '—' }}</td>
      <td class="k">Building status</td><td>{{ $inspection->building_status ?: '—' }}</td>
    </tr>
  @endif
  @if($inspection->dwelling_unit || $e->use_type)
    <tr>
      <td class="k">Use / units</td><td>{{ $inspection->dwelling_unit ?: ($e->use_type ?: '—') }}</td>
      <td class="k">Zoning</td><td>{{ $e->zoningLabel() }}</td>
    </tr>
  @endif
  @if($inspection->permit_number || $inspection->permit_expiry)
    <tr>
      <td class="k">Permit number</td><td>{{ $inspection->permit_number ?: '—' }}</td>
      <td class="k">Permit valid to</td>
      <td>{{ $inspection->permit_expiry?->format('j F Y') ?: '—' }}</td>
    </tr>
  @endif
  @if($inspection->permit_issued_on)
    <tr>
      <td class="k">Permit issued</td>
      <td>{{ $inspection->permit_issued_on->format('j F Y') }}</td>
      <td class="k"></td><td></td>
    </tr>
  @endif
  @if($inspection->contractor || $inspection->supervisor)
    <tr>
      <td class="k">Contractor</td><td>{{ $inspection->contractor ?: '—' }}</td>
      <td class="k">Supervisor</td><td>{{ $inspection->supervisor ?: '—' }}</td>
    </tr>
  @endif
  @if($inspection->on_main_corridor)
    <tr>
      <td class="k">On main corridor</td>
      <td colspan="3">Yes @if($inspection->corridor_road) — {{ $inspection->corridor_road }} @endif</td>
    </tr>
  @endif
  @if($inspection->owner_rep_name)
    <tr>
      <td class="k">Represented by</td>
      <td colspan="3">{{ $inspection->owner_rep_name }}
        <span class="small">— present at the inspection on behalf of the premises</span></td>
    </tr>
  @endif
</table>

@if($sSummary)
  <h2>{{ $sSummary }}. Assessment summary</h2>
  <table border="1" cellpadding="2">
    <tr>
      <td class="k" width="22%">Score</td>
      <td width="28%">{{ round((float) $inspection->earned_score) }} of {{ round((float) $inspection->possible_score) }}</td>
      <td class="k" width="22%">Compliance</td>
      <td width="28%"><b>{{ round((float) $inspection->compliance) }}%</b></td>
    </tr>
    <tr>
      <td class="k">Status</td><td>{{ ucfirst($inspection->status) }}</td>
      {{-- The whole team. One name here read as though that officer had
           carried out the inspection alone, when the signature block below
           names several. --}}
      <td class="k">Inspected by</td>
      <td>{{ $inspection->team->count()
                ? $inspection->team->pluck('name')->implode(', ')
                : ($inspection->inspector_name ?: '—') }}</td>
    </tr>
  </table>
@endif

@if($sFindings)
  <br>
  <h2>{{ $sFindings }}. Detailed findings</h2>

  @foreach($inspection->template->sections as $section)
    @php
      /* Scored the way the Word report scores it, so the two documents
         cannot disagree about the same inspection. A prohibited item is
         complied with by answering "no" to it. */
      $earned = 0; $possible = 0;

      foreach ($section->items as $it) {
          $a = $answers->get($it->id);

          if (! $a || ! in_array($a->status, ['yes', 'no'], true)) {
              continue;
          }

          $possible += (float) $it->max_score;

          if ($it->is_prohibition ? $a->status === 'no' : $a->status === 'yes') {
              $earned += (float) $it->max_score;
          }
      }

      $pct = $possible > 0 ? round(100 * $earned / $possible) : null;
    @endphp

    <table border="1" cellpadding="3">
      {{-- Marked as the table's head so TCPDF repeats it at the top of
           every page the section runs onto. Without it a checklist
           continued over a page break is a grid of answers with nothing
           saying what is being answered. --}}
      <thead>
        <tr>
          <th colspan="2">
            {{ $section->section_number }}. {{ $section->title }}@if($pct !== null) — {{ $pct }}% @endif
          </th>
        </tr>
        <tr><th width="76%">Item inspected</th><th width="24%">Result</th></tr>
      </thead>

      @foreach($section->items as $item)
        @php
          $a  = $answers->get($item->id);
          $st = $a?->status;
          $ok = $st && in_array($st, ['yes', 'no'], true)
                  ? ($item->is_prohibition ? $st === 'no' : $st === 'yes')
                  : null;
        @endphp
        <tr>
          <td>
            {{ rtrim($item->label, '. ') }}@if($item->is_prohibition) <i>— prohibited</i> @endif
            @if($a?->comment)
              <br><span class="small">{{ $a->comment }}</span>
            @endif
          </td>
          <td>
            @if($st === 'na')
              Not applicable
            @elseif($ok === true)
              Complied
            @elseif($ok === false)
              <b>Did not comply</b>
            @else
              Not recorded
            @endif
          </td>
        </tr>
      @endforeach
    </table>
    <br>
  @endforeach
@endif

@if($sWaste)
  <br>
  <h2>{{ $sWaste }}. Wastewater management system</h2>

  @if($ww)
    <table border="0" cellpadding="3">
      <tr><td class="k">Compliance status</td>
          <td><b>{{ $ww->complianceLabel() }}</b>
            <div class="small">The inspector's own judgement — not a computed score</div></td></tr>
      @if($ww->compliance_deadline)
        <tr><td class="k">Deadline</td><td>{{ $ww->compliance_deadline->format('j F Y') }}</td></tr>
      @endif
      @if($ww->followup_inspection_date)
        <tr><td class="k">Follow-up</td><td>{{ $ww->followup_inspection_date->format('j F Y') }}</td></tr>
      @endif
    </table>

    <br>
    <table border="1" cellpadding="3">
      <tr><th colspan="4">System</th></tr>
      <tr>
        <td class="k" width="26%">System type</td>
        <td width="24%">{{ $WW::SYSTEM_TYPES[$ww->system_type] ?? $ww->system_type_other ?: '—' }}</td>
        <td class="k" width="26%">Treatment process</td>
        <td width="24%">{{ $inspection->stp_type ? \Illuminate\Support\Str::headline($inspection->stp_type) : '—' }}</td>
      </tr>
      <tr>
        <td class="k">Design capacity</td>
        <td width="24%">{{ $ww->design_capacity_m3 ? $ww->design_capacity_m3 . ' m3/day' : '—' }}</td>
        <td class="k" width="26%">Population served</td>
        <td width="24%">{{ $ww->population_served ?: '—' }}</td>
      </tr>
      <tr>
        <td class="k">Year constructed</td><td>{{ $ww->year_constructed ?: '—' }}</td>
        <td class="k">Maintenance company</td><td>{{ $ww->maintenance_company ?: '—' }}</td>
      </tr>
      <tr>
        <td class="k">Last maintenance</td>
        <td>{{ $ww->last_maintenance_date?->format('j F Y') ?: '—' }}</td>
        <td class="k">Last desludging</td>
        <td>{{ $ww->last_desludging_date?->format('j F Y') ?: '—' }}</td>
      </tr>
      <tr>
        <td class="k">Desludging frequency</td>
        <td colspan="3">{{ $WW::DESLUDGING_FREQUENCIES[$ww->desludging_frequency] ?? '—' }}</td>
      </tr>
    </table>

    @if($ww->isSepticTank())
      <br>
      <table border="1" cellpadding="3">
        <tr><th colspan="4">Septic tank system</th></tr>
        <tr>
          <td class="k" width="26%">Tank type</td>
          <td width="24%">{{ $WW::SEPTIC_TANK_TYPES[$ww->septic_tank_type] ?? '—' }}</td>
          <td class="k" width="26%">Chambers</td>
          <td width="24%">{{ $ww->septic_chamber_count ?: '—' }}</td>
        </tr>
        <tr>
          <td class="k">Material</td>
          <td>{{ $WW::SEPTIC_TANK_MATERIALS[$ww->septic_tank_material] ?? $ww->septic_tank_material_other ?: '—' }}</td>
          <td class="k">Location</td>
          <td>{{ $WW::SEPTIC_TANK_LOCATIONS[$ww->septic_tank_location] ?? $ww->septic_tank_location_other ?: '—' }}</td>
        </tr>
        <tr>
          <td class="k">Tank adequacy</td><td>{{ $WW::TANK_ADEQUACY[$ww->tank_adequacy] ?? '—' }}</td>
          <td class="k">Desludging provider</td><td>{{ $ww->desludging_provider ?: '—' }}</td>
        </tr>
      </table>

      @if($ww->septic_components)
        <table border="1" cellpadding="3">
          <tr><th width="70%">Component</th><th width="30%">Condition</th></tr>
          @foreach($WW::SEPTIC_COMPONENTS as $ck => $clabel)
            @if(! empty($ww->septic_components[$ck]))
              <tr>
                <td>{{ $clabel }}</td>
                <td>{{ $WW::CONDITION_RATINGS[$ww->septic_components[$ck]] ?? $ww->septic_components[$ck] }}</td>
              </tr>
            @endif
          @endforeach
        </table>
      @endif

      <table border="1" cellpadding="3">
        @foreach([
          'signs_of_leakage'          => 'Signs of leakage / seepage',
          'signs_of_overflow'         => 'Signs of overflow / ponding',
          'structural_damage_visible' => 'Structural cracks / damage',
          'odour_detected'            => 'Odour detected',
        ] as $field => $label)
          @if(! is_null($ww->$field))
            <tr>
              <td class="k" width="70%">{{ $label }}</td>
              <td width="30%">{{ $ww->$field ? 'Yes' : 'No' }}</td>
            </tr>
          @endif
        @endforeach
      </table>

      @if($ww->septic_observations)
        <p>{!! nl2br(e($ww->septic_observations)) !!}</p>
      @endif
    @endif

    @if($ww->isTreatmentPlant())
      <br>
      <table border="1" cellpadding="3">
        <tr><th colspan="2">Treatment plant</th></tr>
        <tr>
          <td class="k" width="40%">Operational status</td>
          <td width="60%">{{ $WW::OPERATIONAL_STATUSES[$ww->operational_status] ?? '—' }}</td>
        </tr>
      </table>

      @if($ww->stp_components)
        <table border="1" cellpadding="3">
          <tr><th width="70%">Component</th><th width="30%">Condition</th></tr>
          @foreach($WW::STP_COMPONENTS as $ck => $clabel)
            @if(! empty($ww->stp_components[$ck]))
              <tr>
                <td>{{ $clabel }}</td>
                <td>{{ $WW::CONDITION_RATINGS[$ww->stp_components[$ck]] ?? $ww->stp_components[$ck] }}</td>
              </tr>
            @endif
          @endforeach
        </table>
      @endif

      @if($ww->general_condition)
        <p>{!! nl2br(e($ww->general_condition)) !!}</p>
      @endif
    @endif

    <br>
    <table border="1" cellpadding="3">
      <tr><th colspan="4">Environmental compliance</th></tr>
      <tr>
        <td class="k" width="26%">Effluent test available</td>
        <td width="24%">{{ is_null($ww->effluent_test_available) ? '—' : ($ww->effluent_test_available ? 'Yes' : 'No') }}</td>
        <td class="k" width="26%">Meets standards</td>
        <td width="24%">{{ $WW::EFFLUENT_STANDARDS[$ww->effluent_meets_standards] ?? '—' }}</td>
      </tr>
      <tr>
        <td class="k">Test date</td><td>{{ $ww->effluent_test_date?->format('j F Y') ?: '—' }}</td>
        <td class="k">Laboratory</td><td>{{ $ww->laboratory_name ?: '—' }}</td>
      </tr>
      <tr>
        <td class="k">Final discharge point</td>
        <td colspan="3">{{ $WW::DISCHARGE_POINTS[$ww->final_discharge_point] ?? $ww->final_discharge_point_other ?: '—' }}</td>
      </tr>
      <tr>
        <td class="k">Untreated discharge</td>
        <td>{{ is_null($ww->untreated_discharge_evidence) ? '—' : ($ww->untreated_discharge_evidence ? 'Yes' : 'No') }}</td>
        <td class="k">Pollution evidence</td>
        <td>{{ is_null($ww->pollution_evidence) ? '—' : ($ww->pollution_evidence ? 'Yes' : 'No') }}</td>
      </tr>
    </table>

    @if(! empty($ww->pollution_types))
      <p><b>Type of pollution:</b>
        {{ collect($ww->pollution_types)->map(fn ($p) => $WW::POLLUTION_TYPES[$p] ?? $p)->implode(', ') }}</p>
    @endif

    @if($ww->key_findings)
      <p><b>Key findings</b><br>{!! nl2br(e($ww->key_findings)) !!}</p>
    @endif

    @if($ww->environmental_risks)
      <p><b>Environmental risks identified</b><br>{!! nl2br(e($ww->environmental_risks)) !!}</p>
    @endif

    @if(! empty($ww->non_compliances))
      <p><b>Observed non-compliances</b><br>
        {{ collect($ww->non_compliances)->map(fn ($nc) => $WW::NON_COMPLIANCES[$nc] ?? $nc)->implode(', ') }}@if($ww->non_compliances_other), {{ $ww->non_compliances_other }} @endif
      </p>
    @endif
  @else
    <p><b>No wastewater detail record was found for this inspection.</b></p>
  @endif
@endif

@if($sFaults)
  @php
    /* Whether money can be owed on this inspection. A desk review is
       answered by this report and never by a letter, and a fine is
       confirmed against the letter that served it - so the sealed
       document states the contravention and the action required, with no
       amount column and no total to mislead whoever holds it. See
       Inspection::mayBeFined(). */
    $priced = $inspection->mayBeFined();
  @endphp
  <br>
  <h2>{{ $sFaults }}. Faults observed</h2>
  <table border="1" cellpadding="3">
    @if($priced)
      <thead>
        <tr><th width="46%">Fault</th><th width="30%">Action</th><th width="24%">Amount (RWF)</th></tr>
      </thead>
      @foreach($faults as $f)
        <tr>
          <td>{{ $f->fault?->title ?? 'Recorded fault' }}</td>
          <td>{{ $f->action ?: '—' }}</td>
          <td align="right">{{ $f->amount !== null ? number_format((float) $f->amount) : '—' }}</td>
        </tr>
      @endforeach
      <tr>
        <th colspan="2">Total</th>
        <th align="right">{{ number_format((float) $faults->sum('amount')) }}</th>
      </tr>
    @else
      <thead>
        <tr><th width="58%">Fault</th><th width="42%">Action required</th></tr>
      </thead>
      @foreach($faults as $f)
        <tr>
          <td>{{ $f->fault?->title ?? 'Recorded fault' }}</td>
          <td>{{ $f->action ?: '—' }}</td>
        </tr>
      @endforeach
    @endif
  </table>
  @unless($priced)
    <p><i>The sanction against each contravention above is the action
    stated, not a payment. No fine arises from a review.</i></p>
  @endunless
@endif

@if($sObs)
  <h2>{{ $sObs }}. Observations</h2>
  <p>{!! nl2br(e($inspection->observations)) !!}</p>
@endif

@if($sRec)
  <h2>{{ $sRec }}. Recommendations</h2>
  <p>{!! nl2br(e($inspection->recommendations)) !!}</p>
@endif

@if($sDec)
  <h2>{{ $sDec }}. Decision</h2>
  <p>{{ collect($inspection->decisions())
        ->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])
        ->implode(', ') }}</p>
  {{-- A rendering made after an appeal amended the decision would
       otherwise contradict the sealed report, which still states the
       original and cannot be re-signed to say anything else. --}}
  @if($inspection->decisionAmendedOnAppeal())
    <p><i>{{ $inspection->decisionAmendmentNote() }}</i></p>
  @endif
@endif

@if($inspection->owner_recommendations)
  <h2>Recommendations to the owner</h2>
  <p>{!! nl2br(e($inspection->owner_recommendations)) !!}</p>
@endif

@if(count($history) > 1)
  <h2>Inspection history</h2>
  <table border="1" cellpadding="2">
    <thead>
      <tr>
        <th width="12%">Visit</th><th width="26%">Date</th>
        <th width="42%">Inspector</th><th width="20%">{{ $hasChecklist ? 'Compliance' : 'Status' }}</th>
      </tr>
    </thead>
    @foreach($history as $h)
      <tr>
        <td>{{ $h->visit_number }}</td>
        <td>{{ $h->inspection_date?->format('j M Y') }}</td>
        <td>{{ $h->inspector_name }}</td>
        <td>
          @if($h->template)
            {{ round((float) $h->compliance) }}%
          @else
            {{ \App\Services\WastewaterFacts::for($h)?->complianceLabel() ?? '—' }}
          @endif
        </td>
      </tr>
    @endforeach
  </table>
@endif

@if($sPhotos)
  <h2>{{ $sPhotos }}. Photographic record</h2>
  @php
    $shotCount = $inspection->photos->count();
    /* Built as one string: split across lines in the markup, the number and
       its noun arrive separated by a newline and the sentence reads oddly. */
    $shotLine  = $shotCount . ' ' . \Illuminate\Support\Str::plural('photograph', $shotCount)
               . ' were taken at this inspection.';
  @endphp
  <p class="small">{{ $shotLine }} Each is numbered below; a number that carries no image says
    so in its place, so nothing is missing without being accounted for.</p>

  {{-- Two to a row, as the Word report lays them out. One per row turned a
       three-photograph inspection into three pages of mostly white paper. --}}
  @foreach($inspection->photos->chunk(2) as $pair)
    <table border="0" cellpadding="3">
      <tr>
        @foreach($pair as $photo)
          @php
            $src = $photograph($photo->path);
            /* One string: split across markup lines, the number and "of N"
               arrive separated by a newline and the label reads oddly. */
            $exhibit = 'Photograph ' . ($loop->parent->index * 2 + $loop->iteration)
                     . ' of ' . $inspection->photos->count();
          @endphp
          <td width="50%" align="center">
            @if($src)
              <img src="{{ $src }}" width="230">
            @else
              {{-- Never a silent gap: a numbered exhibit that cannot be shown
                   is itself a fact the reader is entitled to. --}}
              <b>[ this photograph could not be included ]</b>
            @endif
            <div class="small">
              <b>{{ $exhibit }}</b>
              @if($photo->caption) <br>{{ $photo->caption }} @endif
              @if(! $src)
                <br>The original is held on the platform. Ask the Inspection Unit for it,
                quoting this report and the photograph number.
              @endif
            </div>
          </td>
        @endforeach
        @if($pair->count() === 1)<td width="50%">&nbsp;</td>@endif
      </tr>
    </table>
  @endforeach
@endif

{{-- The team and their signatures are one table, placed after the
     photographs: an officer signs for the whole report, evidence included,
     so their name belongs after what they are attesting to rather than
     before it. --}}
{{-- The heading, what it introduces and the table itself travel as one
     block: whole rows alone still left "Prepared by" at the foot of a page
     with the signatures it introduces overleaf. A team is eight officers
     at most, so the block fits a page with room to spare and TCPDF moves
     all of it rather than breaking it up. See PdfHtml. --}}
<div nobr="true">
<h2>{{ $sSign }}. Signatures</h2>

@php
  /* The same shape as the Word report: name, job position, signature. The
     two documents are the same report and must read as one. */
  $team = $inspection->team->count() ? $inspection->team : collect([(object) [
      'name'        => $inspection->inspector_name,
      'position'    => 'Inspector',
      'institution' => 'City of Kigali',
      'user_id'     => $inspection->inspector_id,
      'is_lead'     => true,
  ]]);

  $accountFor = function ($m) {
      return ($m->user_id ?? null)
          ? \App\Models\User::find($m->user_id)
          : \App\Models\User::whereRaw('LOWER(TRIM(name)) = ?',
                [mb_strtolower(trim($m->name))])->first();
  };
@endphp

<p class="small"><b>Prepared by:</b> the team that conducted this inspection.</p>

<table border="1" cellpadding="4">
  {{-- No <thead> on a signature table, deliberately. The block around it
       travels as one, so the table never spans pages and has no header to
       repeat - and asking for one would open a second transaction inside
       the block's, which commits it. See PdfHtml. --}}
  <tr>
    <th width="34%">Name</th>
    <th width="30%">Job position</th>
    <th width="36%">Signature</th>
  </tr>
  @foreach($team as $m)
    @php
      $person    = $accountFor($m);
      $signature = $person ? $signatures->get($person->id) : null;
      $ink       = $signature
          ? ($inline($signature->signature_path, 500_000)
              ?? $inline($person?->signature_path, 500_000))
          : null;
    @endphp
    <tr>
      <td>
        <span class="signame">{{ $m->name }}</span>@if($m->is_lead ?? false) <span class="small">(lead)</span> @endif
        @if(($m->institution ?? 'City of Kigali') !== 'City of Kigali')
          <br><span class="small">{{ $m->institution }}</span>
        @endif
      </td>
      <td><span class="sigrole">{{ $m->position ?: 'Inspector' }}</span></td>
      <td>
        @if($ink)
          <img src="{{ $ink }}" width="120">
        @else
          <div class="small">&nbsp;<br>&nbsp;</div>
        @endif
        @if($signature)
          {{-- Said whether or not there is ink: a signature given without a
               registered image is still a signature, and a blank cell would
               read as an officer who had not signed. --}}
          <div class="small">
            Signed {{ $signature->signed_at?->format('j M Y') }}@if($signature->signature_method === 'certificate') &middot; digital certificate @endif
          </div>
        @endif
      </td>
    </tr>
  @endforeach
</table>
</div>

@php
  $teamIds = $team->pluck('user_id')->filter()
      ->merge($team->pluck('name')->filter()->map(
          fn ($nm) => \App\Models\User::whereRaw('LOWER(TRIM(name)) = ?',
                        [mb_strtolower(trim($nm))])->value('id')))
      ->filter()->unique();

  /* The approval, by the stage it was given at. Selecting "signed by
     somebody not on the team" was the same thing only while the
     Director was never on the visit: where one officer holds both
     signatures that set is empty, and this block printed the
     Director's name over a blank box on a report already sealed.

     REVIEW_STAGES rather than APPROVAL_STAGES: a desk review's report
     carries both the Director's verification and the Senior Inspector's
     seal, and both belong in this block. STAGE_SENIOR never matches a
     signature on any other kind of report, so this is no wider for
     them. */
  $others = $signatures->filter(
      fn ($s) => in_array($s->stage, \App\Models\Document::REVIEW_STAGES, true)
  )->values();

  /* Reports sealed before the stage was recorded reliably fall back to
     the older test, so an existing document still prints its approval. */
  if ($others->isEmpty()) {
      $others = $signatures->reject(fn ($s) => $teamIds->contains($s->signer_id))->values();
  }
@endphp

<div nobr="true">
<p class="small"><b>Verified and approved by:</b></p>

<table border="1" cellpadding="4">
  {{-- No <thead> on a signature table, deliberately. The block around it
       travels as one, so the table never spans pages and has no header to
       repeat - and asking for one would open a second transaction inside
       the block's, which commits it. See PdfHtml. --}}
  <tr>
    <th width="34%">Name</th>
    <th width="30%">Job position</th>
    <th width="36%">Signature</th>
  </tr>
  @if($others->count())
    @foreach($others as $s)
      @php
        $person = \App\Models\User::find($s->signer_id);
        $ink    = $inline($s->signature_path, 500_000) ?? $inline($person?->signature_path, 500_000);
      @endphp
      <tr>
        <td><span class="signame">{{ $s->signer_name }}</span></td>
        <td><span class="sigrole">{{ $s->signer_role ?: 'Director of Inspection Unit' }}</span>
          @if($s->stage === 'inspector_director')
            {{-- Said plainly, so a reader can see the same officer held both
                 roles rather than wondering why a name appears twice. --}}
            <br><span class="small">Signed as Director of Inspection,
              and as a member of the inspection team</span>
          @endif
          {{-- Which act each signature is, on a desk review's report -
               two offices sign it above the reviewer and they do not do
               the same thing. The Director verifies the reading; the
               Senior Inspector approves it, and that signature is the
               seal. Said on the document itself, because the reader
               holding the paper at the One Stop Center's counter cannot
               ask the platform which was which. --}}
          @if($inspection->type_code === 'desk_review')
            @if($s->stage === \App\Models\Document::STAGE_SENIOR)
              <br><span class="small">Approved and sealed</span>
            @elseif(in_array($s->stage, \App\Models\Document::APPROVAL_STAGES, true))
              <br><span class="small">Verified</span>
            @endif
          @endif
        </td>
        <td>
          @if($ink)
            <img src="{{ $ink }}" width="120">
          @else
            <div class="small">&nbsp;<br>&nbsp;</div>
          @endif
          <div class="small">
            Signed {{ $s->signed_at?->format('j M Y') }}@if($s->signature_method === 'certificate') &middot; digital certificate @endif
          </div>
        </td>
      </tr>
    @endforeach
  @else
    <tr>
      <td><span class="signame">{{ $director?->name ?? '' }}</span></td>
      <td><span class="sigrole">Director of Inspection Unit</span><br>
          <span class="small">{{ $e?->district }} District</span></td>
      <td><div class="small">&nbsp;<br>&nbsp;</div></td>
    </tr>
  @endif
</table>
</div>


<br>
<hr>
<div class="foot">
  @if(($verifyToken ?? null))
    This report has been signed and sealed on
    {{ ($sealedAt ?? null)?->format('j F Y \a\t H:i') }}. Its content is fixed.<br>
    <strong>Verify at {{ url('/verify/' . $verifyToken) }}</strong><br>
    This document also carries its own digital signature: opening it in a PDF reader will
    show who signed it and whether anything has been altered since. Neither check requires
    access to the City of Kigali's systems.
  @else
    Draft — this report is not signed. It becomes final when signed by the inspecting
    officers and the Director of Inspection.
  @endif
</div>
