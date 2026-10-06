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
  $wording = \App\Services\LetterFile::wording($letter);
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

  @if($wording === null)
    {{-- Nothing can be read back, so nothing is shown. Saying "no wording"
         would be a lie about the letter; the file has wording, this screen
         simply cannot reach it. --}}
    <div class="note" style="border-left-color:var(--warning);background:#FFF8E1">
      <strong style="color:#8D6E63">This letter can only be read in Word</strong>
      {{ $name }} cannot be read back on screen — it is a .doc rather than a
      .docx, or the file is damaged. Open the file before approving it. What
      it says is what will be served.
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
</style>
@endpush
