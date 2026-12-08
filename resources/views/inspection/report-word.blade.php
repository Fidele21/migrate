<html xmlns:o="urn:schemas-microsoft-com:office:office"
      xmlns:w="urn:schemas-microsoft-com:office:word"
      xmlns="http://www.w3.org/TR/REC-html40">
<head>
<meta charset="utf-8">
<title>Inspection Report — {{ $inspection->entity->name }}</title>
<!--[if gte mso 9]><xml>
  <w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom></w:WordDocument>
</xml><![endif]-->
<style>
  @page { size: A4 portrait; margin: 2cm 1.8cm; }
  body { font-family: "Merriweather", Georgia, sans-serif; font-size: 10.5pt; color: #1a1a1a; line-height: 1.4; }

  .lh { border-bottom: 2.5pt solid #34A8DB; padding-bottom: 8pt; margin-bottom: 16pt; }
  .lh .rep { font-size: 8pt; letter-spacing: 2pt; color: #606874; font-weight: bold; }
  .lh .city { font-size: 17pt; font-weight: bold; color: #34A8DB; }
  .lh .unit { font-size: 9.5pt; color: #606874; }

  h1 { font-size: 15pt; color: #34A8DB; text-align: center; margin: 0 0 3pt; }
  .ref { text-align: center; font-size: 8.5pt; color: #606874; margin-bottom: 14pt; }

  h2 { font-size: 11pt; color: #34A8DB; border-bottom: 0.75pt solid #d5d9e0;
       padding-bottom: 3pt; margin: 18pt 0 8pt; }

  table { width: 100%; border-collapse: collapse; font-size: 9.5pt; }
  td, th { border: 0.5pt solid #c9ced6; padding: 4.5pt 6pt; vertical-align: top; }
  th { background: #f2f4f7; text-align: left; font-size: 8pt; color: #606874; }
  td.k { background: #f2f4f7; width: 22%; font-size: 8.5pt; color: #606874; }

  .verdict { border: 1.5pt solid #34A8DB; background: #E8F4FA; padding: 10pt 14pt; margin: 12pt 0 16pt; }
  .verdict .score { font-size: 24pt; font-weight: bold; color: #34A8DB; }
  .verdict .lbl { font-size: 8pt; letter-spacing: 1.2pt; color: #606874; font-weight: bold; }
  .verdict .verd { font-size: 13pt; font-weight: bold; color: #34A8DB; }

  .sec { background: #34A8DB; color: #ffffff; padding: 5pt 9pt; font-size: 9.5pt;
         font-weight: bold; margin-top: 12pt; }
  table.chk td { font-size: 9pt; }
  table.chk td.stat { width: 100pt; text-align: right; font-weight: bold; }
  .ok   { color: #2E7D32; }
  .bad  { color: #C62828; }
  .na   { color: #707784; }
  .cmt  { color: #606874; font-size: 8pt; font-style: italic; }

  /* A requirement met by the absence of something, not its presence. */
  .prohibited { color: #B71C1C; font-size: 7.5pt; font-weight: bold;
                text-transform: uppercase; letter-spacing: 0.4pt; }

  .prose { font-size: 10pt; line-height: 1.55; }

  /* ---- Faults ---- */
  .rf-lead { font-size: 9.5pt; color: #444; margin-bottom: 8pt; text-align: justify; }
  table.rf-table { width: 100%; border-collapse: collapse; font-size: 9.5pt; margin-bottom: 8pt; }
  table.rf-table th { border: 0.5pt solid #c9ced6; background: #f2f4f7; padding: 4.5pt 6pt;
                      text-align: left; font-weight: bold; font-size: 8pt; color: #606874; }
  table.rf-table td { border: 0.5pt solid #c9ced6; padding: 4.5pt 6pt; vertical-align: top; }
  .rf-n { text-align: center; }
  .rf-scope { display: block; font-size: 8pt; color: #666; margin-top: 2pt; }
  .rf-note { font-size: 8pt; color: #444; font-style: italic; margin-top: 3pt; }
  .rf-action { font-size: 8.5pt; color: #333; }
  .rf-amt { text-align: right; }
  .rf-none { color: #B71C1C; font-size: 8.5pt; }
  .rf-total-l { text-align: right; font-weight: bold; background: #f2f4f7; }
  .rf-total { text-align: right; font-weight: bold; background: #f2f4f7; color: #B71C1C; }
  .rf-warn { font-size: 9pt; color: #8A6D00; font-style: italic; margin-bottom: 8pt; }

  /* Name, job position, signature — the columns the unit uses on paper.
     The old three-across grid stranded a fourth officer on a line of its
     own and gave a signature nowhere consistent to sit. */
  table.sig-table { width: 100%; border-collapse: collapse; font-size: 9.5pt; margin-bottom: 4pt; }
  table.sig-table th { border: 0.5pt solid #c9ced6; background: #f2f4f7; padding: 4.5pt 6pt;
                       text-align: left; font-size: 8pt; color: #606874; }
  table.sig-table td { border: 0.5pt solid #c9ced6; padding: 6pt; vertical-align: top; }
  .sigline { border-bottom: 0.75pt solid #7d848f; height: 26pt; }
  .signame { font-family: "Montserrat", sans-serif; font-size: 9.5pt; font-weight: bold;
             color: #333333; padding-top: 4pt; }
  .sigrole { font-size: 8pt; font-weight: bold; color: #34A8DB; letter-spacing: 0.4pt;
             text-transform: uppercase; }
  .siginst { font-size: 7.5pt; color: #8a8f98; }

  .foot { margin-top: 22pt; padding-top: 7pt; border-top: 0.5pt solid #d5d9e0;
          font-size: 8pt; color: #606874; text-align: center; }

  /* ---- Wastewater ---- */
  .ww-verd { font-size: 13pt; font-weight: bold; }
  .ww-verd.good { color: #2E7D32; } .ww-verd.weak { color: #A66A00; } .ww-verd.poor { color: #C62828; }
  td.photo { width: 50%; padding: 5pt; vertical-align: top; border: 1px solid #E0E0E0; }
  /* Word honours neither max-width nor auto sizing on an image, so the
     fitted size is written onto each img as real attributes instead.
     Only the block centring is left to CSS here. */
  td.photo img { display: block; margin: 0 auto; }
  td.photo p { font-size: 8pt; color: #555; margin-top: 4pt; }
</style>
</head>
<body>

@php
  $e = $inspection->entity;

  /* Wastewater has no checklist, no template, and no compliance score —
     the form ends in the inspector's own judgement. Everything that
     depends on a template is skipped for this one category, and its
     own section is produced in its place, further down. */
  $hasChecklist = (bool) $inspection->template;
  $ww = $hasChecklist ? null : $inspection->wastewaterInspection;

  if ($hasChecklist) {
    [$verdict] = $inspection->deliberation();

    /* Counted with prohibition items understood: a requirement asking
       whether something forbidden is present — a kitchen at a petrol
       station — is complied with by answering no. Counting every 'yes' as
       compliant would report the opposite of what was found. */
    $yes = 0; $no = 0; $na = 0;

    foreach ($inspection->template->sections as $s) {
      foreach ($s->items as $it) {
        $a = $answers->get($it->id);
        if (! $a || ! $a->status) continue;
        if ($a->status === 'na') { $na++; continue; }
        $ok = $it->is_prohibition ? $a->status === 'no' : $a->status === 'yes';
        $ok ? $yes++ : $no++;
      }
    }
  }

  /* Every zoning the premises spans, each with its name. A premises can
     sit across a Master Plan boundary, and the printed report should say
     so rather than naming only the primary code. */
  $zoneLines = collect($e->zoningList())
      ->map(function ($code) {
          $name = collect(config('zoning'))->flatMap(fn ($g) => $g)->get($code);
          return $name ? $code . ' — ' . $name : $code;
      });

  $faults      = $inspection->faults ?? collect();
  $faultTotal  = (float) $faults->sum('amount');
  $unpriced    = $faults->whereNull('amount');

  /* Sections are numbered as they appear, because which of them appear
     depends on what was recorded. Working it out inline meant a
     three-way ternary that would have become five with faults. */
  $n   = 0;
  $num = function () use (&$n) { return ++$n; };

  $sPremises = $num();
  $sSummary  = $hasChecklist ? $num() : null;
  $sFindings = $hasChecklist ? $num() : null;
  $sWaste    = $hasChecklist ? null : $num();
  $sFaults   = $faults->count() ? $num() : null;
  $sObs      = $inspection->observations ? $num() : null;
  $sRec      = $inspection->recommendations ? $num() : null;
  $sDec      = $inspection->decisions() ? $num() : null;
  $sSign     = $num();

  /* See Inspection::typeName(). A match stood here naming three
     categories and calling everything else a building. */
  $unitName = $inspection->typeName();
@endphp

{{-- Embedded rather than linked: a Word file opened on another machine
     cannot reach an image on this server. --}}
@php $mark = \App\Services\Branding::embedded(); @endphp

<table class="lh" style="width:100%;border:none">
  <tr>
    <td style="border:none;width:62pt;vertical-align:middle">
      @if($mark)
        <img src="{{ $mark }}" width="56" height="56" alt="City of Kigali">
      @endif
    </td>
    <td style="border:none;vertical-align:middle">
      <div class="rep">REPUBLIC OF RWANDA</div>
      <div class="city">CITY OF KIGALI</div>
      <div class="unit">Inspection Unit &mdash; {{ $unitName }} Inspection</div>
    </td>
  </tr>
</table>

<h1>INSPECTION REPORT</h1>
<div class="ref">
  @if($inspection->case_reference)
    Ref N<sup>o</sup> {{ $inspection->case_reference }}
  @elseif(! $inspection->letterIsRequired())
    {{-- A case reference is stamped when the Secretary registers the
         letter, so it can only be promised where a letter is actually
         owed. Promising one on the face of a sealed report that no
         letter will ever follow is a promise nobody can keep - and
         three reports are in that position, not one: a desk review and
         a substructure visit, which never owe a letter; a compliant
         finding, which requires nothing of the owner; and one the
         inspection team decided needs no letter. Asked of
         letterIsRequired(), which answers for all four at once. --}}
    Reference to be assigned
  @else
    Reference to be assigned upon issue of the letter
  @endif
  &middot; Visit {{ $inspection->visit_number }} of {{ count($history) }}
  @if($inspection->stage)
    &middot; {{ Str::headline($inspection->stage) }}
  @endif
</div>

<h2>{{ $sPremises }}. Particulars of the premises</h2>
<table>
  <tr><td class="k">Premises</td><td colspan="3"><b>{{ $e->name }}</b></td></tr>
  <tr>
    <td class="k">Parcel (UPI)</td>
    <td>@forelse($e->upis as $u){{ $u->upi }}@if(!$loop->last)<br>@endif @empty {{ $e->upi ?: '—' }} @endforelse</td>
    <td class="k">Zoning</td>
    <td>
      @forelse($zoneLines as $line)
        {{ $line }}@if(! $loop->last)<br>@endif
      @empty
        —
      @endforelse
    </td>
  </tr>
  <tr>
    <td class="k">Owner</td><td>{{ $e->owner ?: '—' }}</td>
    <td class="k">Use</td><td>{{ $e->use_type ?: '—' }}</td>
  </tr>
  <tr>
    <td class="k">Telephone</td><td>{{ $e->telephone ?: '—' }}</td>
    <td class="k">Email</td><td>{{ $e->email ?: '—' }}</td>
  </tr>
  <tr>
    <td class="k">District</td><td>{{ $e->district ?: '—' }}</td>
    <td class="k">Sector</td><td>{{ $e->sector ?: '—' }}</td>
  </tr>
  <tr>
    <td class="k">Cell</td><td>{{ $e->cell ?: '—' }}</td>
    <td class="k">Coordinates</td>
    <td>@if($e->latitude){{ $e->latitude }}, {{ $e->longitude }}@else—@endif</td>
  </tr>
  <tr>
    <td class="k">Date of inspection</td><td>{{ $inspection->inspection_date->format('j F Y') }}</td>
    {{-- The whole team, as in the PDF: one name read as though that officer
         had inspected alone, when the signature block names several. --}}
    <td class="k">Inspected by</td>
    <td>{{ $inspection->team->count()
              ? $inspection->team->pluck('name')->implode(', ')
              : $inspection->inspector_name }}</td>
  </tr>

  @if($inspection->type_code === 'construction')
    <tr>
      <td class="k">Construction permit</td>
      <td>{{ $inspection->permit_number ?: '—' }}</td>
      <td class="k">Permit expires</td>
      <td>
        @if($inspection->permit_expiry)
          {{ $inspection->permit_expiry->format('j F Y') }}
          @if($inspection->permit_expiry->isPast())
            <br><span class="bad">Expired</span>
          @endif
        @else — @endif
      </td>
    </tr>
    <tr>
      <td class="k">Permit issued</td>
      <td>{{ $inspection->permit_issued_on?->format('j F Y') ?: '—' }}</td>
      <td class="k">Building category</td><td>{{ $inspection->building_category ?: '—' }}</td>
    </tr>
    <tr>
      <td class="k">Status of works</td><td>{{ $inspection->building_status ?: '—' }}</td>
      <td class="k"></td><td></td>
    </tr>
    <tr>
      <td class="k">Contractor</td><td>{{ $inspection->contractor ?: '—' }}</td>
      <td class="k">Supervisor</td><td>{{ $inspection->supervisor ?: '—' }}</td>
    </tr>
    <tr>
      <td class="k">Dwelling units</td><td>{{ $inspection->dwelling_unit ?: '—' }}</td>
      <td class="k">Physical plan</td>
      <td>
        @if($inspection->has_physical_plan === null) —
        @elseif($inspection->has_physical_plan) Yes
        @else <span class="bad">No</span>
        @endif
      </td>
    </tr>
  @endif

  @if($inspection->type_code === 'waste_water' && $ww)
    <tr>
      <td class="k">TIN</td><td>{{ $ww->tin_number ?: '—' }}</td>
      <td class="k">Village</td><td>{{ $ww->village ?: '—' }}</td>
    </tr>
    <tr>
      <td class="k">Inspection type</td>
      <td>{{ \App\Models\WastewaterInspection::INSPECTION_TYPES[$ww->inspection_type] ?? '—' }}</td>
      <td class="k">System type</td>
      <td>{{ \App\Models\WastewaterInspection::SYSTEM_TYPES[$ww->system_type] ?? $ww->system_type_other ?: '—' }}</td>
    </tr>
  @endif
</table>

@if($hasChecklist)

  <div class="verdict">
    <table style="border:none">
      <tr>
        <td style="border:none;width:50%">
          <div class="lbl">OVERALL COMPLIANCE</div>
          <div class="score">{{ round((float) $inspection->compliance, 1) }}%</div>
          <div class="cmt">{{ $inspection->earned_score }} of {{ $inspection->possible_score }} points</div>
        </td>
        <td style="border:none;text-align:right">
          <div class="lbl">DELIBERATION</div>
          <div class="verd">{{ $verdict }}</div>
        </td>
      </tr>
    </table>
  </div>

  <h2>{{ $sSummary }}. Assessment summary</h2>
  <table>
    <tr>
      <td class="k">Complied</td><td>{{ $yes }}</td>
      <td class="k">Did not comply</td><td>{{ $no }}</td>
    </tr>
    <tr>
      <td class="k">Not applicable</td><td>{{ $na }}</td>
      <td class="k">Checklist</td><td>{{ $inspection->template->name }}, version {{ $inspection->template->version }}</td>
    </tr>
  </table>

  <h2>{{ $sFindings }}. Detailed findings</h2>
  @foreach($inspection->template->sections as $section)
    @php
      $earned = 0; $possible = 0;
      foreach ($section->items as $it) {
        $a = $answers->get($it->id);
        if (! $a || ! in_array($a->status, ['yes','no'], true)) continue;
        $possible += (float) $it->max_score;
        $ok = $it->is_prohibition ? $a->status === 'no' : $a->status === 'yes';
        if ($ok) $earned += (float) $it->max_score;
      }
      $pct = $possible > 0 ? round(100 * $earned / $possible) : null;
    @endphp

    <div class="sec">{{ $section->section_number }}. {{ $section->title }}@if($pct !== null) &mdash; {{ $pct }}%@endif</div>
    <table class="chk">
      @foreach($section->items as $item)
        @php
          $a  = $answers->get($item->id);
          $st = optional($a)->status;
          $ok = $st && in_array($st, ['yes','no'], true)
                ? ($item->is_prohibition ? $st === 'no' : $st === 'yes')
                : null;
        @endphp
        <tr>
          <td>
            {{ rtrim($item->label, '. ') }}
            @if($item->is_prohibition)
              <span class="prohibited">&mdash; prohibited</span>
            @endif
            @if(optional($a)->comment)<br><span class="cmt">{{ $a->comment }}</span>@endif
          </td>
          <td class="stat">
            @if($st === 'na')      <span class="na">N/A</span>
            @elseif($ok === true)  <span class="ok">Complied</span>
            @elseif($ok === false) <span class="bad">Did not comply</span>
            @else                  <span class="na">—</span>
            @endif
          </td>
        </tr>
      @endforeach
    </table>
  @endforeach

@else

  {{-- ══════════ Wastewater ══════════ --}}
  @if($ww)
    @php
      $toneClass = $ww->complianceTone() === 'good' ? 'good' : ($ww->complianceTone() === 'poor' ? 'poor' : 'weak');
      $WW = \App\Models\WastewaterInspection::class;
    @endphp

    <div class="verdict">
      <table style="border:none">
        <tr>
          <td style="border:none;width:60%">
            <div class="lbl">COMPLIANCE STATUS</div>
            <div class="ww-verd {{ $toneClass }}">{{ $ww->complianceLabel() }}</div>
            <div class="cmt">The inspector's own judgement &mdash; not a computed score</div>
          </td>
          <td style="border:none;text-align:right">
            @if($ww->compliance_deadline)
              <div class="lbl">DEADLINE</div>
              <div class="cmt" style="font-size:10pt">{{ $ww->compliance_deadline->format('j F Y') }}</div>
            @endif
            @if($ww->followup_inspection_date)
              <div class="lbl" style="margin-top:6pt">FOLLOW-UP</div>
              <div class="cmt" style="font-size:10pt">{{ $ww->followup_inspection_date->format('j F Y') }}</div>
            @endif
          </td>
        </tr>
      </table>
    </div>

    <h2>{{ $sWaste }}. Wastewater management system</h2>
    <table>
      <tr>
        <td class="k">Design capacity</td><td>{{ $ww->design_capacity_m3 ? $ww->design_capacity_m3.' m³/day' : '—' }}</td>
        <td class="k">Population served</td><td>{{ $ww->population_served ?: '—' }}</td>
      </tr>
      <tr>
        <td class="k">Year constructed</td><td>{{ $ww->year_constructed ?: '—' }}</td>
        <td class="k">Maintenance company</td><td>{{ $ww->maintenance_company ?: '—' }}</td>
      </tr>
      <tr>
        <td class="k">Last maintenance</td><td>{{ $ww->last_maintenance_date?->format('j F Y') ?: '—' }}</td>
        <td class="k">Last desludging</td><td>{{ $ww->last_desludging_date?->format('j F Y') ?: '—' }}</td>
      </tr>
      <tr>
        <td class="k">Desludging frequency</td>
        <td colspan="3">{{ $WW::DESLUDGING_FREQUENCIES[$ww->desludging_frequency] ?? '—' }}</td>
      </tr>
    </table>

    @if($ww->isSepticTank())
      <div class="sec">Septic tank system details</div>
      <table>
        <tr>
          <td class="k">Tank type</td><td>{{ $WW::SEPTIC_TANK_TYPES[$ww->septic_tank_type] ?? '—' }}</td>
          <td class="k">Chambers</td><td>{{ $ww->septic_chamber_count ?: '—' }}</td>
        </tr>
        <tr>
          <td class="k">Material</td><td>{{ $WW::SEPTIC_TANK_MATERIALS[$ww->septic_tank_material] ?? $ww->septic_tank_material_other ?: '—' }}</td>
          <td class="k">Location</td><td>{{ $WW::SEPTIC_TANK_LOCATIONS[$ww->septic_tank_location] ?? $ww->septic_tank_location_other ?: '—' }}</td>
        </tr>
        <tr>
          <td class="k">Tank adequacy</td><td>{{ $WW::TANK_ADEQUACY[$ww->tank_adequacy] ?? '—' }}</td>
          <td class="k">Desludging provider</td><td>{{ $ww->desludging_provider ?: '—' }}</td>
        </tr>
      </table>

      @if($ww->septic_components)
        <table class="chk" style="margin-top:6pt">
          @foreach($WW::SEPTIC_COMPONENTS as $ck => $clabel)
            @if(!empty($ww->septic_components[$ck]))
              <tr>
                <td>{{ $clabel }}</td>
                <td class="stat">
                  @php $cond = $ww->septic_components[$ck]; @endphp
                  <span class="{{ $cond === 'good' ? 'ok' : ($cond === 'poor' ? 'bad' : 'na') }}">
                    {{ $WW::CONDITION_RATINGS[$cond] ?? $cond }}
                  </span>
                </td>
              </tr>
            @endif
          @endforeach
        </table>
      @endif

      <table style="margin-top:6pt">
        @foreach([
          'signs_of_leakage'          => 'Signs of leakage / seepage',
          'signs_of_overflow'         => 'Signs of overflow / ponding',
          'structural_damage_visible' => 'Structural cracks / damage',
          'odour_detected'            => 'Odour detected',
        ] as $field => $label)
          @if(! is_null($ww->$field))
            <tr>
              <td class="k">{{ $label }}</td>
              <td class="{{ $ww->$field ? 'bad' : 'ok' }}">{{ $ww->$field ? 'Yes' : 'No' }}</td>
            </tr>
          @endif
        @endforeach
      </table>

      @if($ww->septic_observations)
        <p class="prose">{!! nl2br(e($ww->septic_observations)) !!}</p>
      @endif
    @endif

    @if($ww->isTreatmentPlant())
      <div class="sec">Operational status</div>
      <table>
        <tr><td class="k">Status</td><td colspan="3">{{ $WW::OPERATIONAL_STATUSES[$ww->operational_status] ?? '—' }}</td></tr>
      </table>

      @if($ww->stp_components)
        <table class="chk" style="margin-top:6pt">
          @foreach($WW::STP_COMPONENTS as $ck => $clabel)
            @if(!empty($ww->stp_components[$ck]))
              <tr>
                <td>{{ $clabel }}</td>
                <td class="stat">
                  @php $cond = $ww->stp_components[$ck]; @endphp
                  <span class="{{ $cond === 'good' ? 'ok' : ($cond === 'poor' ? 'bad' : 'na') }}">
                    {{ $WW::CONDITION_RATINGS[$cond] ?? $cond }}
                  </span>
                </td>
              </tr>
            @endif
          @endforeach
        </table>
      @endif

      @if($ww->general_condition)
        <p class="prose">{!! nl2br(e($ww->general_condition)) !!}</p>
      @endif
    @endif

    <div class="sec">Environmental compliance</div>
    <table>
      <tr>
        <td class="k">Effluent test available</td>
        <td>{{ is_null($ww->effluent_test_available) ? '—' : ($ww->effluent_test_available ? 'Yes' : 'No') }}</td>
        <td class="k">Meets standards</td>
        <td>{{ $WW::EFFLUENT_STANDARDS[$ww->effluent_meets_standards] ?? '—' }}</td>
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
        <td class="k">Untreated discharge evidence</td>
        <td>{{ is_null($ww->untreated_discharge_evidence) ? '—' : ($ww->untreated_discharge_evidence ? 'Yes' : 'No') }}</td>
        <td class="k">Pollution evidence</td>
        <td>{{ is_null($ww->pollution_evidence) ? '—' : ($ww->pollution_evidence ? 'Yes' : 'No') }}</td>
      </tr>
    </table>

    @if(!empty($ww->pollution_types))
      <p class="prose"><b>Type of pollution:</b>
        {{ collect($ww->pollution_types)->map(fn($p) => $WW::POLLUTION_TYPES[$p] ?? $p)->implode(', ') }}
      </p>
    @endif

    @if($ww->key_findings)
      <div class="sec">Key findings</div>
      <p class="prose">{!! nl2br(e($ww->key_findings)) !!}</p>
    @endif

    @if($ww->environmental_risks)
      <div class="sec">Environmental risks identified</div>
      <p class="prose">{!! nl2br(e($ww->environmental_risks)) !!}</p>
    @endif

    @if(!empty($ww->non_compliances))
      <div class="sec">Observed non-compliances</div>
      <p class="prose">
        {{ collect($ww->non_compliances)->map(fn($n) => $WW::NON_COMPLIANCES[$n] ?? $n)->implode(', ') }}
        @if($ww->non_compliances_other), {{ $ww->non_compliances_other }}@endif
      </p>
    @endif

  @else
    <div class="sec">Wastewater management</div>
    <p class="prose bad">No wastewater detail record was found for this inspection.</p>
  @endif

@endif

{{-- ══════════ Faults ══════════ --}}
@if($faults->count())
<h2>{{ $sFaults }}. Faults observed</h2>

@php
  /* Whether money can be owed on this inspection - the same question the
     sealed PDF and the editable report ask. See
     Inspection::mayBeFined(). */
  $priced = $inspection->mayBeFined();
@endphp

<p class="rf-lead">
  @if($priced)
    The following contraventions were found. The amounts are those set by the
    administrative sanctions schedule; nothing is owed until this report is
    signed and an enforcement letter issued.
  @elseif($inspection->letterNeverApplies())
    The following contraventions were found in the application. The action
    stated against each is the one set by the administrative sanctions
    schedule. No fine arises on a review: the sanction is the action, not a
    payment.
  @else
    {{-- Unpriced for the other reason there is: the inspection team
         decided this premises does not have to be written to, and a fine
         is confirmed against the letter that served it. Said in its own
         terms - "found in the application" would be plainly wrong on a
         site somebody stood on. See Inspection::mayBeFined(). --}}
    The following contraventions were found. The action stated against each is
    the one set by the administrative sanctions schedule. No fine arises: the
    inspection team decided this premises does not have to be written to, and
    a fine is payable only against the letter that serves it.
  @endif
</p>

<table class="rf-table">
  <thead>
    <tr>
      <th style="width:24pt">No</th>
      <th>Fault</th>
      <th style="width:110pt">Sanction</th>
      @if($priced)<th style="width:70pt;text-align:right">Amount (FRW)</th>@endif
    </tr>
  </thead>
  <tbody>
    @foreach($faults as $i => $f)
      <tr>
        <td class="rf-n">{{ $i + 1 }}</td>
        <td>
          <strong>{{ $f->fault?->title ?? '—' }}</strong>
          @if($f->scope)<span class="rf-scope">{{ $f->scope }}</span>@endif
          @if($f->note)<div class="rf-note">{{ $f->note }}</div>@endif
        </td>
        <td class="rf-action">{{ $f->action ?: '—' }}</td>
        @if($priced)
          <td class="rf-amt">
            @if($f->amount)
              {{ number_format((float) $f->amount, 0) }}
            @else
              <span class="rf-none">No fine</span>
            @endif
          </td>
        @endif
      </tr>
    @endforeach
  </tbody>
  @if($priced)
    <tfoot>
      <tr>
        <td colspan="3" class="rf-total-l">Total proposed under the schedule</td>
        <td class="rf-total">{{ number_format($faultTotal, 0) }}</td>
      </tr>
    </tfoot>
  @endif
</table>

@if($priced && $unpriced->count())
  <p class="rf-warn">
    {{ $unpriced->count() }} {{ Str::plural('fault', $unpriced->count()) }}
    above {{ $unpriced->count() === 1 ? 'carries' : 'carry' }} no fine. The
    sanction is the action stated, not a payment, and is excluded from the
    total.
  </p>
@endif
@endif

@if($sObs)
  <h2>{{ $sObs }}. Observations</h2>
  <div class="prose">{!! nl2br(e($inspection->observations)) !!}</div>
@endif

@if($sRec)
  <h2>{{ $sRec }}. Recommendations</h2>
  <div class="prose">{!! nl2br(e($inspection->recommendations)) !!}</div>
@endif

@if($sDec)
  <h2>{{ $sDec }}. Decision</h2>
  <div class="prose">{{ collect($inspection->decisions())
        ->map(fn ($d) => \App\Models\Inspection::DECISIONS[$d]['label'])
        ->implode(', ') }}</div>
  {{-- As in the PDF: the sealed report states the original decision and
       is not re-signed, so a fresh rendering says what changed it. --}}
  @if($inspection->decisionAmendedOnAppeal())
    <div class="prose"><i>{{ $inspection->decisionAmendmentNote() }}</i></div>
  @endif
@endif

@if(count($history) > 1)
  <h2>Inspection history</h2>
  <table>
    <tr><th>Visit</th><th>Date</th><th>Inspector</th><th>{{ $hasChecklist ? 'Compliance' : 'Status' }}</th></tr>
    @foreach($history as $h)
      <tr>
        <td>{{ $h->visit_number }}</td>
        <td>{{ $h->inspection_date->format('j M Y') }}</td>
        <td>{{ $h->inspector_name }}</td>
        <td>
          @if($h->template)
            {{ round((float) $h->compliance, 1) }}%
          @else
            @php $hww = $h->wastewaterInspection; @endphp
            {{ $hww?->complianceLabel() ?? '—' }}
          @endif
        </td>
      </tr>
    @endforeach
  </table>
@endif

@if($inspection->team->count())
  <h2>Inspection team</h2>
  <table>
    <tr><th>Name</th><th>Institution</th></tr>
    @foreach($inspection->team as $m)
      <tr><td>{{ $m->name }}</td><td>{{ $m->institution ?: '—' }}</td></tr>
    @endforeach
  </table>
@endif

@php
  $photos = $inspection->photos ?? collect();
@endphp

@if($photos->count())
<h2>Photographic record</h2>

<p style="font-size:9pt;color:#555;margin-bottom:10pt">
  {{ $photos->count() }} {{ Str::plural('photograph', $photos->count()) }}
  taken at the premises on {{ $inspection->inspection_date?->format('j F Y') }}.
</p>

<table style="width:100%;border-collapse:collapse;table-layout:fixed">
  <tr>
    @foreach($photos as $i => $photo)
      @php
        /* Asked of the photograph rather than built from a hardcoded
           storage/app/public, which stopped being where photographs live
           when they became evidence served through the application. A
           photograph taken before that is still found on the public
           disk. */
        $path = $photo->absolutePath();
        $data = null;
        $w = $h = null;

        if ($path && is_file($path) && filesize($path) < 12_000_000) {
            $mime = mime_content_type($path) ?: 'image/jpeg';
            $data = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($path));

            /* Word ignores max-width on an image, so a photograph arrives
               at its natural size: 1600 pixels is about 1200pt against a
               printable width of 493pt on A4 at these margins, which is
               why the table ran off the paper. The fitted size is worked
               out here and written as real width and height attributes,
               which Word does obey. */
            $box = [220, 165];   // pt, inside a half-width cell with padding

            if ($size = @getimagesize($path)) {
                $scale = min($box[0] / max(1, $size[0]), $box[1] / max(1, $size[1]), 1);
                $w = (int) round($size[0] * $scale);
                $h = (int) round($size[1] * $scale);
            } else {
                [$w, $h] = $box;
            }
        }
      @endphp

      <td class="photo">
        @if($data)
          <img src="{{ $data }}" width="{{ $w }}" height="{{ $h }}"
               style="width:{{ $w }}pt;height:{{ $h }}pt"
               alt="Photograph {{ $i + 1 }}">
        @else
          <p style="font-size:9pt;color:#999">
            Photograph {{ $i + 1 }} could not be embedded.
          </p>
        @endif

        <p>
          <strong>Photograph {{ $i + 1 }}.</strong>
          {{ $photo->caption ?: 'No caption recorded.' }}
        </p>
      </td>

      @if($i % 2 === 1 && ! $loop->last)</tr><tr>@endif
    @endforeach

    @if($photos->count() % 2 === 1)
      <td style="width:50%;border:1px solid #E0E0E0"></td>
    @endif
  </tr>
</table>
@endif

<h2>{{ $sSign }}. Signatures</h2>

<p style="font-size:9.5px;margin-bottom:10pt">
  This inspection was conducted by the following officers, whose signatures appear below.
</p>

@php
  $team = $inspection->team;

  if ($team->isEmpty()) {
      $team = collect([(object) [
          'name'        => $inspection->inspector_name,
          'position'    => $inspection->inspector?->position ?? 'Inspector',
          'institution' => 'City of Kigali',
          'user_id'     => $inspection->inspector_id ?? null,
      ]]);
  }

  $chunks = $team->chunk(3);

  /* Who has actually signed, by account id.
     A registered signature image says what somebody's signature looks
     like. It does not say they signed this report. Placing it here on the
     strength of the image alone put a signature on an unsigned report,
     which is the one thing a report must never do — so the image is shown
     only where the register holds a signature for this report by that
     officer, and a blank rule is left everywhere else. */
  $reportSignatures = collect();

  if ($report = $inspection->report()) {
      $reportSignatures = $report->signatures->keyBy('signer_id');
  }

  /* Read from disk and inlined, as the photographs are. A path to this
     server means nothing once the file is opened on somebody else's
     machine, which is where these reports are read. */
  $inlineSignature = function (?string $path): ?string {
      if (! $path) {
          return null;
      }

      /* Through the disk rather than by building a path under storage_path():
         the disk is where the configuration says these files live, and a
         hard-coded path silently finds nothing the moment that differs. */
      $disk = \Illuminate\Support\Facades\Storage::disk('public');

      if (! $disk->exists($path) || $disk->size($path) > 2_000_000) {
          return null;
      }

      return 'data:' . ($disk->mimeType($path) ?: 'image/png')
           . ';base64,' . base64_encode($disk->get($path));
  };
@endphp

{{-- Prepared by: every officer on the team, one row each.

     Laid out as a table with the columns the unit uses on paper - name, job
     position, signature - rather than a grid of three across. The grid put
     three officers on a line and left a fourth stranded, and it gave a
     signature nowhere consistent to sit. --}}
<p style="font-size:9.5pt;margin:0 0 6pt"><strong>Prepared by:</strong>
  <span style="color:#606874">(the team that conducted this inspection)</span></p>

<table class="sig-table">
  <tr>
    <th style="width:34%">Name</th>
    <th style="width:30%">Job position</th>
    <th style="width:36%">Signature</th>
  </tr>
  @foreach($team as $m)
    @php
      /* Preferring the linked account: matching on name alone fails whenever
         a name is recorded differently from the account. */
      $signer = ($m->user_id ?? null)
          ? \App\Models\User::find($m->user_id)
          : \App\Models\User::whereRaw('LOWER(TRIM(name)) = ?',
                [mb_strtolower(trim($m->name))])->first();

      $signature = $signer ? $reportSignatures->get($signer->id) : null;

      /* The ink they signed with, not whatever their account holds today. */
      $ink = $signature
          ? ($inlineSignature($signature->signature_path)
              ?? $inlineSignature($signer?->signature_path))
          : null;
    @endphp
    <tr>
      <td>
        <span class="signame">{{ $m->name }}</span>@if($m->is_lead ?? false) <span class="siginst">(lead)</span>@endif
        @if(($m->institution ?? 'City of Kigali') !== 'City of Kigali')
          <br><span class="siginst">{{ $m->institution }}</span>
        @endif
      </td>
      <td><span class="sigrole">{{ $m->position ?: 'Inspector' }}</span></td>
      <td style="height:44pt">
        @if($ink)
          <img src="{{ $ink }}" width="120" height="38" alt="Signature of {{ $m->name }}">
        @else
          <div class="sigline"></div>
        @endif
        @if($signature)
          {{-- Said whether or not there is ink: a signature given without a
               registered image is still a signature, and a blank cell would
               read as an officer who had not signed. --}}
          <div class="siginst">
            Signed {{ $signature->signed_at?->format('j M Y') }}@if($signature->signature_method === 'certificate') &middot; digital certificate @endif
          </div>
        @endif
      </td>
    </tr>
  @endforeach
</table>

@php
  /* Whoever signed without being on the team - a Senior Inspector who
     verified it, a Director who approved it. */
  $teamIds = $team->pluck('user_id')->filter()
      ->merge($team->pluck('name')->filter()->map(
          fn ($n) => \App\Models\User::whereRaw('LOWER(TRIM(name)) = ?',
                        [mb_strtolower(trim($n))])->value('id')
      ))->filter()->unique();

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
  $others = $reportSignatures->filter(
      fn ($s) => in_array($s->stage, \App\Models\Document::REVIEW_STAGES, true)
  )->values();

  /* Reports sealed before the stage was recorded reliably fall back to
     the older test, so an existing document still prints its approval. */
  if ($others->isEmpty()) {
      $others = $reportSignatures->reject(fn ($s) => $teamIds->contains($s->signer_id))->values();
  }
@endphp

<p style="font-size:9.5pt;margin:14pt 0 6pt"><strong>Verified and approved by:</strong></p>

<table class="sig-table">
  <tr>
    <th style="width:34%">Name</th>
    <th style="width:30%">Job position</th>
    <th style="width:36%">Signature</th>
  </tr>
  @if($others->count())
    @foreach($others as $s)
      @php
        $signer = \App\Models\User::find($s->signer_id);
        $ink    = $inlineSignature($s->signature_path)
                    ?? $inlineSignature($signer?->signature_path);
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
        <td style="height:44pt">
          @if($ink)
            <img src="{{ $ink }}" width="120" height="38" alt="Signature of {{ $s->signer_name }}">
          @else
            <div class="sigline"></div>
          @endif
          <div class="siginst">
            Signed {{ $s->signed_at?->format('j M Y') }}@if($s->signature_method === 'certificate') &middot; digital certificate @endif
          </div>
        </td>
      </tr>
    @endforeach
  @else
    {{-- Nobody has approved it yet: a ruled line to sign by hand. --}}
    <tr>
      <td><span class="signame">{{ $director?->name ?? '' }}</span></td>
      <td><span class="sigrole">Director of Inspection Unit</span><br>
          <span class="siginst">{{ $inspection->entity->district }} District</span></td>
      <td style="height:44pt"><div class="sigline"></div></td>
    </tr>
  @endif
</table>


<div class="foot">
  Generated by the City of Kigali IDMS (Inspection Data Management System) on
  {{ ($sealedAt ?? null) ? $sealedAt->format('j F Y \a\t H:i') : now()->format('j F Y \a\t H:i') }}.<br>
  @if(($verifyToken ?? null))
    {{-- Printed inside the document before it is signed, so a copy on paper
         or forwarded by e-mail carries its own way of being checked. Without
         this a sealed report is only as good as whoever hands it over. --}}
    This report has been signed and sealed. Its content is fixed.<br>
    <strong>Verify this report at {{ url('/verify/' . $verifyToken) }}</strong><br>
    Anyone holding this document can confirm there who signed it and that nothing has
    been altered since. The check does not depend on trusting the sender.
  @elseif($inspection->hasSealedReport())
    This report has been signed and sealed. Its content is fixed.
  @else
    This report remains a draft until signed by the Director of Inspection.
  @endif
</div>

</body>
</html>