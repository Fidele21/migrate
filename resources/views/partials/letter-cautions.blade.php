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
  The strongest caution first: this letter cannot be printed at all.

  A notice of fine with no fine recorded is not a notice of fine. The
  approved .docx cannot leave a paragraph out, so printing it would put
  back the gap the screen avoided - and the printed letter would stop
  matching the one that was read and approved. The export refuses, and
  this says why before anyone reaches for it.
--}}
@if($body['incomplete'])
  <div class="note no-print" style="border-left-color:var(--danger,#C62828);background:#FDECEA">
    <strong style="color:#C62828">Cannot be printed yet</strong>
    {{ \App\Services\LetterBody::incompleteReason($letter) }}
  </div>
@endif

@if($body['omitted'])
  <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E1">
    <strong style="color:#8D6E63">Incomplete</strong>
    This letter is missing paragraphs because the facts they state have not
    been recorded. Each is left out rather than printed with a gap in it.
    <ul style="margin:8px 0 0 18px;font-weight:400">
      @foreach($body['omitted'] as $clause => $facts)
        <li>
          {{ $clauseNames[$clause] ?? 'The ' . str_replace('_', ' ', $clause) . ' paragraph' }}
          needs
          {{ collect($facts)->map(fn ($x) => $factNames[$x] ?? str_replace('_', ' ', $x))->join(', ', ' and ') }}.
        </li>
      @endforeach
    </ul>
  </div>
@endif

@if($body['unapproved'])
  <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E1">
    <strong style="color:#8D6E63">Wording not yet approved</strong>
    The Chief Inspector has not yet approved the standard wording for
    {{ collect($body['unapproved'])
        ->map(fn ($x) => $clauseNames[$x] ?? str_replace('_', ' ', $x))
        ->join(', ', ' and ') }}.
    It is printed as drafted. Have it reviewed before this letter is issued.
  </div>
@endif
