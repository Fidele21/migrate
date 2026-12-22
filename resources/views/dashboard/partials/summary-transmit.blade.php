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

       AUTOMATIC    the two sends that run on their own — the week's and
                    the month's — whether each is on, when it goes, and
                    when it last went.

       SEND         and what came of it, in the same place.

     A PANEL, AND IT CLOSES. It opens from the Transmit button, closes on
     the ×, on Cancel, on Escape and on a click anywhere outside it, and
     it starts closed. That last one is worth stating because it was once
     not true: `hidden` puts display:none on an element through the
     browser's own stylesheet, and .tx-panel below sets display:flex in
     this page's, which wins — so the panel was drawn open, over the
     figures, with a close button that set an attribute nothing was
     reading. The rule that fixes it is .tx-panel[hidden], beside the
     class itself, and it is the reason every show/hide here can go on
     being a plain `hidden =`.

     Deliberately OUTSIDE the .sum-filters form above it, and that is not
     a layout preference. The filter row's own script reads every element
     in that form to build the scope it re-fetches under — see
     scopeFrom() — so an email box nested inside it would travel as a
     filter, and an officer adding a recipient would silently narrow the
     Summary. The button stays in the row (a type=button is skipped);
     everything that holds a value lives out here.

     Takes: $schedules — ['weekly' => ReportSchedule, 'monthly' => …],
            for the initial state of the two switches.
            Everything else arrives from the preview endpoint when the
            panel opens, because it is live: who holds an office changes,
            and a panel rendered with the page would be answering for
            whoever held it when the page was drawn. --}}

<div class="tx-panel" hidden tabindex="-1"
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
        else — they reach no screen and hold no permission. Save the automatic
        sending below to keep them for the sends that run on their own.
      </p>
    </section>

    {{-- ---- The automatic sends ----
         Two of them, each with its own switch, because they are not
         alternatives: a Friday sheet for the unit's own week and a
         month-end sheet for the City Manager's file are both wanted by
         the offices that wanted either, and one control that chose
         between them would make turning the second on turn the first
         off. Two rows in report_schedules, two switches here.

         Both start off, and say so. A platform that begins mailing the
         City Manager in the week it is installed is mailing him because
         nobody decided not to; switching a send on is an act, and this
         is where it is made, with a name recorded against it. --}}
    <section class="tx-sec tx-auto-sec">
      <h5>Automatic sending</h5>

      <p class="tx-hint tx-auto-note">
        Neither send runs until it is switched on here. Transmit below is
        unaffected either way — it sends what is on screen, now, whatever
        these say.
      </p>

      {{-- The week --}}
      <div class="tx-auto" data-auto="weekly">
        <label class="tx-switch">
          <input type="checkbox" class="tx-enabled" @checked($schedules['weekly']->enabled)>
          <span>Every week</span>
          <i class="tx-state {{ $schedules['weekly']->enabled ? 'on' : '' }}">{{ $schedules['weekly']->enabled ? 'On' : 'Off' }}</i>
        </label>

        <div class="tx-when">
          <label>
            <span>Day</span>
            <select class="tx-day">
              @foreach(\App\Models\ReportSchedule::DAYS as $number => $name)
                <option value="{{ $number }}" @selected($schedules['weekly']->day_of_week === $number)>{{ $name }}</option>
              @endforeach
            </select>
          </label>

          <label>
            <span>Time</span>
            <input type="time" class="tx-time" value="{{ $schedules['weekly']->timeOfDay() }}" step="60">
          </label>

          <span class="tx-zone">{{ \App\Models\ReportSchedule::zone() }}</span>
        </div>

        <p class="tx-next"></p>
        <p class="tx-last"></p>
      </div>

      {{-- The month. No day to choose: the last day of the month is what
           monthly means here, and a selector offering the 29th would be
           offering a date three months of the year do not have. --}}
      <div class="tx-auto" data-auto="monthly">
        <label class="tx-switch">
          <input type="checkbox" class="tx-enabled" @checked($schedules['monthly']->enabled)>
          <span>Every month, on its last day</span>
          <i class="tx-state {{ $schedules['monthly']->enabled ? 'on' : '' }}">{{ $schedules['monthly']->enabled ? 'On' : 'Off' }}</i>
        </label>

        <div class="tx-when">
          <label>
            <span>Time</span>
            <input type="time" class="tx-time" value="{{ $schedules['monthly']->timeOfDay() }}" step="60">
          </label>

          <span class="tx-zone">{{ \App\Models\ReportSchedule::zone() }}</span>
        </div>

        <p class="tx-next"></p>
        <p class="tx-last"></p>
      </div>

      <button type="button" class="tx-save">Save automatic sending</button>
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
