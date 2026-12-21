{{-- ═══════ Transmitting the Summary ═══════

     What the Transmit button opens, rather than what it does.

     Sending puts a document under the City's name into the City
     Manager's inbox, and the figures in it get quoted at a meeting. The
     first version of this asked an officer to press the button twice,
     which is a confirmation of something it had not told them. This is
     the other way round: the button opens a composer, the composer says
     who it will reach and what it will cover, and Send is the second
     press — one that now means something.

     Four sections, in the order an officer reads them:

       COVERING     the scope and period the figures were read under.
                    First, because it decides whether anything else on
                    the panel is the right thing to send at all.

       RECIPIENTS   the offices the City addresses it to, resolved to the
                    addresses they currently hold, plus anything the
                    sender adds. An office with nobody in it is shown as
                    such rather than left out — that absence is the thing
                    most worth seeing before pressing Send.

       AUTOMATIC    whether the weekly send runs, on which day, at what
                    time, and when it last went out.

       SEND         and what came of it, in the same place.

     Deliberately OUTSIDE the .sum-filters form above it, and that is not
     a layout preference. The filter row's own script reads every element
     in that form to build the scope it re-fetches under — see
     scopeFrom() — so an email box nested inside it would travel as a
     filter, and an officer adding a recipient would silently narrow the
     Summary. The button stays in the row (a type=button is skipped);
     everything that holds a value lives out here.

     Takes: $schedule — App\Models\ReportSchedule, for the initial state.
            Everything else arrives from the preview endpoint when the
            panel opens, because it is live: who holds an office changes,
            and a panel rendered with the page would be answering for
            whoever held it when the page was drawn. --}}

<div class="tx-panel" hidden
     role="dialog" aria-modal="false" aria-label="Transmit the Summary"
     data-preview="{{ route('dashboard.transmit.preview') }}"
     data-send="{{ route('dashboard.transmit') }}"
     data-schedule="{{ route('dashboard.transmit.schedule') }}">

  <div class="tx-head">
    <b>Transmit the Summary</b>
    <button type="button" class="tx-x" aria-label="Close">&times;</button>
  </div>

  <div class="tx-body">

    {{-- ---- Covering ---- --}}
    <section class="tx-sec">
      <h5>Covering</h5>
      <p class="tx-scope">…</p>
    </section>

    {{-- ---- Recipients ----
         The named offices are listed and not editable here: who the City
         writes to is a decision made once, in config/reports.php, and a
         screen that could change it would make the addressing of an
         official report a Friday afternoon matter. What is editable is
         what rides along with it. --}}
    <section class="tx-sec">
      <h5>Addressed to</h5>
      <ul class="tx-offices tx-to-offices"></ul>

      <label class="tx-add">
        <span>Also send to</span>
        <input type="email" class="tx-add-to" placeholder="name@example.com"
               autocomplete="off" inputmode="email">
      </label>
      <ul class="tx-chips tx-chips-to"></ul>

      <h5>Copied to</h5>
      <ul class="tx-offices tx-cc-offices"></ul>

      <label class="tx-add">
        <span>Also copy to</span>
        <input type="email" class="tx-add-cc" placeholder="name@example.com"
               autocomplete="off" inputmode="email">
      </label>
      <ul class="tx-chips tx-chips-cc"></ul>

      <p class="tx-hint">
        Press Enter to add an address. Added addresses receive the PDF and nothing
        else — they reach no screen and hold no permission. Save the schedule below
        to keep them for the automatic send as well.
      </p>
    </section>

    {{-- ---- The automatic send ---- --}}
    <section class="tx-sec tx-auto-sec">
      <h5>Automatic weekly transmission</h5>

      <label class="tx-switch">
        <input type="checkbox" class="tx-enabled" @checked($schedule->enabled)>
        <span>Send automatically every week</span>
      </label>

      <div class="tx-when">
        <label>
          <span>Day</span>
          <select class="tx-day">
            @foreach(\App\Models\ReportSchedule::DAYS as $number => $name)
              <option value="{{ $number }}" @selected($schedule->day_of_week === $number)>{{ $name }}</option>
            @endforeach
          </select>
        </label>

        <label>
          <span>Time</span>
          <input type="time" class="tx-time" value="{{ $schedule->timeOfDay() }}" step="60">
        </label>

        <span class="tx-zone">{{ \App\Models\ReportSchedule::zone() }}</span>
      </div>

      <p class="tx-next"></p>
      <p class="tx-last"></p>

      <button type="button" class="tx-save">Save schedule</button>
      <p class="tx-save-say" hidden></p>
    </section>
  </div>

  {{-- ---- Send ----
       The result lands here, beside the button that caused it, rather
       than in a dialog the reader has to dismiss — and the panel stays
       open behind it, so the addresses it went to are still on screen
       to be read back. --}}
  <div class="tx-foot">
    <p class="tx-say" hidden></p>

    <div class="tx-actions">
      <button type="button" class="tx-cancel">Cancel</button>
      <button type="button" class="tx-send">Send now</button>
    </div>
  </div>
</div>
