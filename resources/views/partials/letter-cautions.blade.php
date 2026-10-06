{{--
  What an officer should know about this letter before approving it.

  Never part of the letter. These cautions used to live inside the letter's
  own wording - "[UMWANDIKO NTIWEMEJWE — DRAFT PENDING CHIEF INSPECTOR
  REVIEW]" was written into two clauses in config/letters.php - which was
  harmless only while nothing rendered those clauses. The moment the screen,
  the print view and the Word export all read the same assembly, that
  marker would have been served on a signed letter to a business.

  So the caution is shown here, on screen, marked no-print, and the
  paragraph itself carries none of it.

  $body   - the array from LetterBody::for()
  $letter - the letter itself, for the reason it cannot be printed
--}}

@php
  /* An imported letter is not assembled from anything, so every caution
     below it - a missing form, a dropped clause, wording awaiting
     approval - is about a letter this one is not. They are computed from
     $body, which for an imported letter describes the letter the platform
     *would* have written, and showing them would have a reviewer checking
     the wrong document. The import caution above says what matters
     instead. */
  $imported = \App\Services\LetterFile::isImported($letter);

  /* The facts a dropped clause wanted, in words rather than placeholder
     names: an officer needs to know a fine has not been recorded, not that
     ":fine_amount" was empty. */
  $factNames = [
      'prior_ref'        => 'the reference of the earlier letter',
      'prior_date'       => 'the date of the earlier letter',
      'reply_date'       => 'the date the owner replied',
      'fine_amount'      => 'the amount of the fine',
      'fine_legal_basis' => 'the legal basis of the fine',
      'fine_due_date'    => 'the date the fine falls due',
      'deadline'         => 'the number of days allowed',
      'authority'        => 'the instrument this letter relies on',

      /* Facts the unit's own forms ask for. Named by the fact rather than
         by the spelling the form used for it - a form asking for
         ${money_wordsi} is asking for the amount in words, and that is
         what an officer needs to be told. */
      'fine_amount_words' => 'the amount of the fine written out in words,'
                             . ' which you enter on the letter form',
      'fault_number'      => 'the number of the fault found',
      'fault_name'        => 'the name of the fault found',
      'building_category' => 'the category the building falls in',
      'permit_number'     => 'the number of the building permit',
      'permit_date'       => 'the date the building permit was issued',
  ];

  $clauseNames = [
      'prior_correspondence' => 'the paragraph citing the earlier letter',
      'fine'                 => 'the paragraph imposing the fine',
      'extension'            => 'the paragraph granting more time',
      'deadline'             => 'the paragraph stating the deadline',
      'requirements'         => 'the paragraph listing what must be corrected',
  ];
@endphp

{{--
  First of all: is this letter even the unit's wording?

  An imported letter did not come from an approved form and was not
  assembled from the clauses the Chief Inspector signed off. It is the
  officer's own document. That is allowed - the forms do not cover every
  letter the unit has to write - but it is the single most important thing
  a reviewer can know before signing, because none of the checks below
  apply to it: there is no form to be missing, no clause to be dropped,
  and no standard wording to be unapproved. There is a file, and whatever
  it says is what the premises will receive.

  So it is said first, and the reason the officer gave is shown with it.
--}}
@if($imported)
  <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E1">
    <strong style="color:#8D6E63">Imported — not the unit's approved wording</strong>
    This letter is a Word file supplied by
    {{ $letter->importer?->name ?? 'an officer' }}@if($letter->letter_import_name),
    <em>{{ $letter->letter_import_name }}</em>@endif. It was not drafted from an
    approved form, so the wording has not been through the Chief Inspector's
    review. Read it in full before you sign it.
    @if($letter->letter_import_reason)
      <div style="margin-top:8px;font-weight:400">
        <span class="mini">Reason given:</span> {{ $letter->letter_import_reason }}
      </div>
    @endif
  </div>
@endif

{{--
  The strongest caution first: this letter cannot be printed at all.

  A notice of fine with no fine recorded is not a notice of fine. The
  approved .docx cannot leave a paragraph out, so printing it would put
  back the gap the screen avoided - and the printed letter would stop
  matching the one that was read and approved. The export refuses, and
  this says why before anyone reaches for it.
--}}
@if(! $imported && $body['incomplete'])
  <div class="note no-print" style="border-left-color:var(--danger,#C62828);background:#FDECEA">
    <strong style="color:#C62828">Cannot be printed yet</strong>
    {{ \App\Services\LetterBody::incompleteReason($letter) }}
  </div>
@endif

{{--
  The form has nowhere to say something this letter must say.

  Distinct from "Incomplete" below, which is a fact the letter does not
  have. This is a fact the letter does have and will not print, because the
  approved form carries no marker for it and the body does not mention it -
  so a notice of fine goes out imposing no fine, with nothing dropped and
  nothing refused.

  A caution rather than a refusal: which form a letter is written on is the
  unit's decision. What the platform owes them is that nobody signs it
  without being told.
--}}
@if(! $imported && ($body['unstated'] ?? []))
  <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E1">
    <strong style="color:#8D6E63">Write the fine into this letter</strong>
    The approved form for a {{ $body['letter_name'] }} on
    {{ $body['inspection_type'] }} has no paragraph of its own for
    {{ collect($body['unstated'])
        ->map(fn ($x) => $factNames[$x] ?? str_replace('_', ' ', $x))
        ->join(', ', ' or ') }}, so the inspector writes it in.
    @if(in_array('fine_amount', $body['unstated'], true) && filled($f['fine_amount'] ?? null))
      <div style="margin-top:8px;font-weight:400">
        The fine recorded against this inspection is
        <strong>{{ $f['fine_amount'] }} Frw</strong>.
        <br>Put it in the recommendations and it will print with them,
        written any way you like so long as the figures are there.
      </div>
    @endif
    Nothing is dropped and nothing refuses, so as it stands this letter will
    print and can be signed without stating the fine at all. That is the
    only reason this is being said.
  </div>
@endif

@if(! $imported && $body['omitted'])
  <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E1">
    <strong style="color:#8D6E63">Incomplete</strong>
    This letter is missing paragraphs because the facts they state have not
    been recorded. Each is left out rather than printed with a gap in it.
    <ul style="margin:8px 0 0 18px;font-weight:400">
      @foreach($body['omitted'] as $clause => $facts)
        <li>
          {{-- A letter with its own wording has numbered paragraphs rather
               than named clauses, so say which one. --}}
          {{ $clauseNames[$clause]
              ?? (str_starts_with($clause, 'body_')
                  ? 'Paragraph ' . substr($clause, 5)
                  : 'The ' . str_replace('_', ' ', $clause) . ' paragraph') }}
          needs
          {{ collect($facts)->map(fn ($x) => $factNames[$x] ?? str_replace('_', ' ', $x))->join(', ', ' and ') }}.
        </li>
      @endforeach
    </ul>
  </div>
@endif

@if(! $imported && $body['unapproved'])
  <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E1">
    <strong style="color:#8D6E63">Wording not yet approved</strong>
    The Chief Inspector has not yet approved the standard wording for
    {{ collect($body['unapproved'])
        ->map(fn ($x) => $clauseNames[$x] ?? str_replace('_', ' ', $x))
        ->join(', ', ' and ') }}.
    It is printed as drafted. Have it reviewed before this letter is issued.
  </div>
@endif
