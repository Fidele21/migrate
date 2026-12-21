{{--
  An imported letter, as the file reads.

  Where partials/letter-document renders the assembly the platform made,
  this renders a letter the platform did not make. An officer supplied the
  file; it is the letter; and so it is what has to appear on the screen a
  reviewer approves from.

  The alternative - showing the standard clauses because that is what the
  platform can assemble - would put one letter on the screen and send
  another to the premises. That is the fault this codebase spent its
  history removing from the closure notices and the fine letters, and an
  import is exactly the thing that would bring it back.

  The wording is read out of the .docx, so the words are the file's. The
  layout is not: the letterhead, the fonts, the signature block and the
  tables stay in the file, and the officer is told so and given the file.
  A .doc cannot be read back at all, and that is said rather than guessed.

  $letter - the letter itself
--}}

@php
  /* The letter as the file actually reads - tables, lists, formatting and
     inline images - where a converter is installed to render it. Null
     otherwise, and the paragraph text below is what the screen has always
     shown. See App\Services\LetterRender. */
  $rendered = \App\Services\LetterRender::html($letter);

  $wording = $rendered === null ? \App\Services\LetterFile::wording($letter) : null;
  $name    = $letter->letter_import_name ?: 'the imported file';
@endphp

<div class="page imported-letter">

  <div class="imp-head no-print">
    <div>
      <div class="imp-kicker">Imported letter</div>
      <strong>{{ $name }}</strong>
      <div class="mini">
        Imported by {{ $letter->importer?->name ?? 'an officer' }}
        @if($letter->letter_file_at) &middot; {{ $letter->letter_file_at->format('j M Y, H:i') }} @endif
      </div>
    </div>

    <a href="{{ route('letter.docx', $letter) }}" class="btn btn-success btn-sm">
      Open the file
    </a>
  </div>

  @if($rendered !== null)
    {{-- The whole letter, as the file reads it.

         Escaped by App\Services\LetterRender::sanitise() rather than by
         Blade: this has to keep the file's tables, lists and emphasis, so
         it cannot be printed as text - and it came out of a file an
         officer uploaded, so it is stripped of script, handlers, frames
         and anything that loads from off the page before it reaches here. --}}
    <div class="imp-note no-print">
      The whole of {{ $name }} as it reads, and what will be served. The file
      itself is still the document — print from it rather than from this
      screen, so what goes out carries the City&rsquo;s stationery.
    </div>

    <div class="imp-body">{!! $rendered !!}</div>
  @elseif($wording === null)
    {{-- Nothing can be read back, so nothing is shown. Saying "no wording"
         would be a lie about the letter; the file has wording, this screen
         simply cannot reach it. --}}
    <div class="note" style="border-left-color:var(--warning);background:#FFF8E1">
      <strong style="color:#8D6E63">This letter can only be read in Word</strong>
      @if(\App\Services\LetterRender::available())
        {{ $name }} cannot be read back on screen — the file is damaged, or
        it is a kind of document the converter could not open.
      @else
        {{ $name }} is a .doc, which this installation cannot read back on
        screen. It can be read whole once a converter is installed.
      @endif
      Open the file before approving it. What it says is what will be served.
    </div>
  @else
    <div class="imp-note no-print">
      The wording below is read from {{ $name }} and is what will be served.
      Its layout — the letterhead, the signature block, any tables — is in the
      file and is not reproduced here, so open the file before printing.
    </div>

    @forelse($wording as $paragraph)
      <p class="l-body">{{ $paragraph }}</p>
    @empty
      <div class="note" style="border-left-color:var(--warning);background:#FFF8E1">
        <strong style="color:#8D6E63">The file carries no text</strong>
        {{ $name }} was read successfully but holds no paragraphs. If its
        content is a scan or a pasted picture, nothing in it can be read,
        checked or searched — import a Word document instead.
      </div>
    @endforelse
  @endif

</div>

@push('styles')
<style>
  .imported-letter{padding-top:18px}
  .imp-head{display:flex;justify-content:space-between;align-items:flex-start;
            gap:16px;flex-wrap:wrap;padding-bottom:12px;margin-bottom:16px;
            border-bottom:1px solid var(--border)}
  .imp-kicker{font-family:var(--f-head);font-size:11px;font-weight:600;
              letter-spacing:.5px;text-transform:uppercase;color:var(--tertiary)}
  .imp-note{font-size:12.5px;color:var(--tertiary);margin-bottom:18px;line-height:1.6}

  /* The converted file, given the letter's own type rather than
     LibreOffice's - whose stylesheet is stripped out with the rest of the
     head, so the markup arrives unstyled and would otherwise render as the
     browser's default serif at whatever size it likes. */
  /* overflow-x because the file may carry its own widths in attributes or
     inline styles, and the box rather than the file decides how wide this
     screen is. */
  .imp-body{font-family:var(--f-body);font-size:14px;line-height:1.8;
            color:var(--ink);overflow-x:auto}
  .imp-body p{margin:0 0 12px;text-align:justify}
  .imp-body h1,.imp-body h2,.imp-body h3,.imp-body h4{font-family:var(--f-head);
     font-size:15px;font-weight:600;margin:18px 0 8px}
  .imp-body ol,.imp-body ul{margin:0 0 12px 22px}
  .imp-body li{margin-bottom:5px}

  /* A table in a letter is usually a fine or a schedule, and it has to be
     readable rather than merely present. Scrolled inside its own box: a
     wide one from Word would otherwise push the whole review screen
     sideways. */
  .imp-body table{border-collapse:collapse;margin:0 0 14px;width:auto;max-width:100%}
  .imp-body td,.imp-body th{border:1px solid var(--border);padding:6px 9px;
     font-size:13px;vertical-align:top}
  .imp-body th{font-family:var(--f-head);font-weight:600;background:var(--canvas)}

  .imp-body img{max-width:100%;height:auto}
</style>
@endpush
