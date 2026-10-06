{{--
  The letter, as it is read, printed, signed and exported.

  One file, four places. Before this the body was written out in
  letter/show.blade.php and again in letter/review.blade.php, both times
  as the same fixed sequence of fire-safety paragraphs - so a closure
  notice displayed on screen as a request to put things right within
  thirty days, while the Word export filled the approved closure .docx
  and said something else entirely. An officer approved one document and
  the premises received another.

  Everything printed here comes from App\Services\LetterBody, which
  assembles the clauses the letter type actually declares. Change the
  wording in config/letters.php and all four places change together.

  $body    - the array from LetterBody::for()
  $forWord - true for the Word export, where the letterhead image has to
             travel inside the file and CSS classes cannot be relied on
--}}

@php
  $forWord = $forWord ?? false;
  $sig     = $body['signatory'];

  /* Word's HTML renderer ignores most of a stylesheet, so the export
     carries its own geometry inline. On screen the classes in
     letter/show.blade.php do the work. */
  $s = fn (string $inline) => $forWord ? ' style="' . $inline . '"' : '';
@endphp

{{-- ---------- Page one: the letter ---------- --}}
<div class="page letter-page">
  @include('partials.letterhead', ['forWord' => $forWord])

  <div class="letter-header"{!! $s('width:100%;margin-bottom:10pt') !!}>
    <div class="l-ref"{!! $s('float:left') !!}>Ref N<sup>o</sup> {{ $body['ref'] }}/{{ $body['registry'] }}/{{ $body['year'] }}</div>
    <div class="l-date"{!! $s('float:right') !!}>{{ $body['place_date'] }}</div>
    @if($forWord)<div style="clear:both"></div>@endif
  </div>

  <div class="l-to"{!! $s('margin:18pt 0 14pt') !!}>
    @foreach($body['addressee'] as $line)
      <strong>{{ $line }}</strong>@if(! $loop->last)<br>@endif
    @endforeach
  </div>

  <div class="l-subject"{!! $s('margin-bottom:12pt') !!}>
    <span class="u-bold"{!! $s('font-weight:bold') !!}>Impamvu</span>: {{ $body['subject'] }}
  </div>

  <div class="l-salut"{!! $s('margin-bottom:10pt') !!}>{{ $body['salutation'] }}</div>

  {{-- The body this letter type declares, and no other letter's. A block
       is a paragraph, or the inspector's own list where the letter sets it
       out in the body rather than an annex. --}}
  @forelse($body['paragraphs'] as $paragraph)
    @if(! empty($paragraph['list']))
      {{-- The inspector's own lines, set down as they wrote them.

           This was an <ol>, which numbered them - and the inspector
           numbers them too, so the letter went out reading "1. 1. TO STOP
           ACTIVITIES". The numbering in these lines is theirs, whether
           they used numbers, letters, dashes or nothing at all, and it is
           not the platform's business to add a second scheme on top of
           it. --}}
      <div class="l-reqs"{!! $s('margin:0 0 10pt 20pt;line-height:1.8;text-align:left') !!}>
        @foreach($paragraph['list'] as $line)<div class="l-req"{!! $s('margin:0 0 5pt') !!}>{{ $line }}</div>@endforeach
      </div>
    @elseif(filled($paragraph['text'] ?? null))
      <p class="l-body"{!! $s('text-align:justify;margin:0 0 10pt') !!}>{{ $paragraph['text'] }}</p>
    @endif
  @empty
    <p class="l-body"{!! $s('text-align:justify;margin:0 0 10pt') !!}>
      <em>No standard wording has been recorded for a {{ $body['letter_name'] }}.
      Please report this to the Inspection Unit before the letter is issued.</em>
    </p>
  @endforelse

  <div class="l-closing"{!! $s('margin:14pt 0') !!}>{{ $body['closing'] }}</div>

  <div class="l-sig"{!! $s('margin-top:10pt') !!}>
    @if($sig['signature_path'] && $sig['signed_at'])
      <img src="{{ \App\Services\Branding::signature($sig['signature_path'], $forWord) }}"
           alt="Signature" class="sig-img"{!! $s('height:52pt') !!}>
    @endif
    <strong>{{ $sig['name'] }}</strong><br>
    <strong>{{ $sig['title'] }}</strong>
    @if($sig['signed_at'])
      <div class="signed"{!! $s('font-size:8pt;color:#555') !!}>
        Signed {{ $sig['signed_at']->format('j F Y, H:i') }}
      </div>
    @endif
  </div>

  <div class="l-copies"{!! $s('margin-top:18pt;font-size:10pt') !!}>
    <span class="u-bold"{!! $s('font-weight:bold') !!}>Bimenyeshejwe:</span>
    @foreach($body['distribution'] as $line)
      <div>- {{ $line }}</div>
    @endforeach
  </div>

  <div class="u-bold" style="margin-top:22px{{ $forWord ? ';font-weight:bold' : '' }}">KIGALI</div>

  <div class="l-footer">
    Umujyi wa Kigali B.P. 3527 Kigali&nbsp;|&nbsp;Hotline: 3260&nbsp;|&nbsp;Info@kigalicity.gov.rw&nbsp;|&nbsp;www.kigalicity.gov.rw
  </div>
</div>

{{-- ---------- Page two: the annex ---------- --}}
{{-- Only where the body does not already set the list out. The
     ongoing-construction letter carries it inline, as the unit's own
     template does, and an annex would be the same page twice. --}}
@if($body['annex'])
<div class="page annex-page" @if($forWord) style="page-break-before:always" @endif>
  @include('partials.letterhead', ['forWord' => $forWord])

  <div class="u-bold" style="text-align:center;margin-bottom:14px{{ $forWord ? ';font-weight:bold' : '' }}">
    {{ $body['annex']['title'] }}
  </div>

  {{-- Numbered by the inspector if at all, never by the annex. --}}
  <div class="l-reqs"{!! $s('margin:0 0 0 20pt;line-height:1.8') !!}>
    @foreach($body['annex']['lines'] as $line)<div class="l-req"{!! $s('margin:0 0 5pt') !!}>{{ $line }}</div>@endforeach
  </div>

  <div class="l-footer">
    Umujyi wa Kigali B.P. 3527 Kigali&nbsp;|&nbsp;Hotline: 3260&nbsp;|&nbsp;Info@kigalicity.gov.rw&nbsp;|&nbsp;www.kigalicity.gov.rw
  </div>
</div>
@endif
