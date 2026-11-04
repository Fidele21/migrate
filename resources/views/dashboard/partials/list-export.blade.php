{{-- Take this list away, in whichever form it is wanted.

     One control for every panel. A spreadsheet is what somebody follows
     a case up in, a PDF is what gets tabled at a meeting and signed off,
     and a Word document is what gets pasted into a report - and until
     this was a choice, the only one of the three on offer was the
     spreadsheet.

     What leaves is what is on screen, filters and all: the script posts
     the pane's own rows up rather than asking the server to find them
     again, so the file and the table can never disagree. See
     DashboardController::exportPane().

     Expects: $exportName — the stem of the downloaded file, which is
              also the document's own title. --}}
<div class="lf-exp">
  <button type="button" class="lf-export" aria-haspopup="true" aria-expanded="false"
          data-title="{{ $exportName }}"
          title="Export this list" aria-label="Export this list">
    <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
      <path d="M7.1 1.2h1.8v7.2l2.4-2.4 1.3 1.3L8 12 3.4 7.3l1.3-1.3 2.4 2.4z"/>
      <path d="M1.5 12.4h13v2.4h-13z"/>
    </svg>
    Export
  </button>

  <div class="lf-exp-menu" hidden>
    @foreach(\App\Services\TableExport::FORMATS as $key => $spec)
      <button type="button" data-format="{{ $key }}">
        {{ $spec['label'] }}<i>.{{ $spec['extension'] }}</i>
      </button>
    @endforeach

    {{-- Where it could not be done, said here rather than in a dialog
         the reader has to dismiss - and in the one place they were
         looking when they asked. --}}
    <p class="lf-exp-say" hidden></p>
  </div>
</div>
