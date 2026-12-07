@extends('layouts.app')
@section('title', $letter ? 'Edit Letter' : 'Draft Letter')

@section('content')

@php $e = $inspection?->entity; @endphp

<div class="page-head">
  <div>
    <div class="crumb">Enforcement correspondence</div>
    <h2>{{ $letter ? 'Edit Letter' : 'Draft Letter' }}</h2>
    <p>{{ $e?->name }} &middot; inspected {{ $inspection?->inspection_date->format('j F Y') }}
       &middot; {{ round((float) $inspection?->compliance, 1) }}% compliance</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('inspection.show', $inspection) }}" class="btn btn-ghost">Back to report</a>
  </div>
</div>

@if($errors->any())
  <div class="callout">
    <b>Please correct the following</b>
    <p style="font-size:14px;font-weight:400">
      @foreach($errors->all() as $err)&bull; {{ $err }}<br>@endforeach
    </p>
  </div>
@endif

<form method="post" action="{{ $action }}">
  @csrf
  @if($letter)@method('PUT')@endif

  <section>
    <h3>Letter type</h3>

    @if($letter?->type === 'appeal_response')
      {{--
        Fixed, not chosen: an appeal response is not one of the six
        letters an inspection can produce, and the type picker below
        only ever lists those - offering it here would let the type
        be switched away to one of them, which letter_type's own
        'in:' validation would then refuse outright, as it should.
        See config/letters.php's own 'appeal_response' entry and
        AppealResponseController, the only place one is created.
      --}}
      <div class="desc">The response to the owner's appeal against this fine. Fixed once started.</div>
      <input type="hidden" name="letter_type" value="appeal_response">
    @else
    <div class="desc">Determines which paragraphs appear and what the letter requires</div>

    {{--
      Which letters this inspection type has an approved form for.

      Each inspection type carries its own set: a notice to a petrol
      station cites the RURA regulation and a notice to a wastewater plant
      does not, so the approved .docx is chosen by the inspection as well
      as by the letter. A type with no form yet can still be drafted and
      read, but has no City stationery to print on - and that is said here
      rather than discovered after the letter has gone up the chain.
    --}}
    @if($outstanding)
      {{--
        What is pending for this inspection type.

        This used to say those letters "will export as a plain Word
        document rather than on City stationery", which was true and was
        the problem: the plain document was the general standard clauses -
        a fire-safety enforcement notice - standing in for whatever letter
        had not been written. They are pending now, and say so.
      --}}
      <div class="note" style="border-left-color:var(--warning);background:#FFF8E1">
        <strong style="color:#8D6E63">Pending &mdash; no approved wording yet</strong>
        {{ $typeName }} has no approved form yet for
        {{ collect($outstanding)->map(fn ($t) => \App\Services\LetterTemplates::typeName($t))->join(', ', ' or ') }}.
        Those letters cannot be produced until the Inspection Unit supplies the
        wording: nothing is written in their place, because standard clauses
        serving as a letter nobody has approved is worse than saying there is
        not one yet. A letter you have to send today can be written in Word and
        imported instead.
        <a href="{{ route('letter.templates') }}">See every inspection type</a>
      </div>
    @endif

    <div class="type-grid">
      @foreach($types as $key => $t)
        @php $ready = in_array($key, $available, true); @endphp
        <label class="type-card @unless($ready) no-form @endunless">
          <input type="radio" name="letter_type" value="{{ $key }}"
                 @checked(old('letter_type', $letter?->letter_type ?? 'enforcement') === $key)
                 data-subject="{{ $t['subject'] }}" data-deadline="{{ $t['deadline'] }}">
          <b>{{ $t['name'] }}</b>
          <span class="rw">{{ $t['name_rw'] }}</span>
          @if($t['deadline'])<span class="dl">{{ $t['deadline'] }} days</span>@endif
          <span class="form-state {{ $ready ? 'ok' : 'gap' }}">
            {{ $ready ? 'Approved form ready' : 'No approved form yet' }}
          </span>
        </label>
      @endforeach
    </div>
    @endif
  </section>

  <section>
    <h3>Particulars</h3>
    <div class="desc">These fill the reference block and opening of the letter</div>

    <div class="fgrid">
      <div class="f2">
        <label>Impamvu (subject)</label>
        <input type="text" name="subject" id="subject" required
               value="{{ old('subject', $letter?->subject) }}">
      </div>
      <div>
        <label>Salutation</label>
        <select name="salutation">
          <option value="company" @selected(old('salutation', $letter?->salutation) === 'company')>Bwana/Madamu (organisation)</option>
          <option value="male"    @selected(old('salutation', $letter?->salutation) === 'male')>Bwana</option>
          <option value="female"  @selected(old('salutation', $letter?->salutation) === 'female')>Madamu</option>
        </select>
      </div>
      <div>
        <label>Days allowed</label>
        <input type="number" name="deadline_days" id="deadline" min="1" max="365"
               value="{{ old('deadline_days', $letter?->deadline_days ?? 30) }}">
      </div>
    </div>
  </section>

  {{--
    The fine, written out.

    The unit's fine notice states the amount twice, as a legal instrument
    does: once in words and once in figures. The figures the platform has,
    from the fine recorded against the inspection. The words it does not,
    and it does not invent them - rendering a number into Kinyarwanda is a
    question of grammar, and a platform that gets it slightly wrong
    mis-states a sum on a signed notice beside figures that are right,
    which nobody would think to check.

    Without it the paragraph imposing the fine is dropped and the export
    refuses, so the letter cannot go out silently stating no amount.
  --}}
  <section id="fine-block">
    <h3>The fine, in words</h3>
    <div class="desc">
      The notice prints the amount in words and then in figures. The figures
      come from the fine recorded against this inspection; the words are yours.
    </div>

    <label for="fine_amount_words">Amount in words (Kinyarwanda)</label>
    <input type="text" name="fine_amount_words" id="fine_amount_words"
           maxlength="255" placeholder="ibihumbi magana atanu"
           value="{{ old('fine_amount_words', $letter?->fine_amount_words) }}">
    @if($letter && filled($bodyFacts['fine_amount'] ?? null))
      <div class="mini" style="margin-top:6px">
        The figures for this letter are
        <strong>{{ $bodyFacts['fine_amount'] }} Frw</strong>.
      </div>
    @endif
  </section>

  <section id="prior-block">
    <h3>Earlier correspondence</h3>
    <div class="desc">Where this letter answers or follows a previous notice</div>

    <div class="fgrid">
      <div>
        <label>Prior reference</label>
        <input type="text" name="prior_reference" placeholder="8210/07.01.14/26"
               value="{{ old('prior_reference', $letter?->prior_reference) }}">
      </div>
      <div>
        <label>Prior letter dated</label>
        <input type="date" name="prior_date"
               value="{{ old('prior_date', $letter?->prior_date?->format('Y-m-d')) }}">
      </div>
      <div>
        <label>Owner replied on</label>
        <input type="date" name="reply_date"
               value="{{ old('reply_date', $letter?->reply_date?->format('Y-m-d')) }}">
      </div>
    </div>
  </section>



  {{--
    The letter itself.

    A letter used to have no body of its own: the screen assembled one from
    the clauses in config/letters.php while the Word export filled the
    approved .docx, which carried its own wording. They drifted - a
    permanent closure read on screen as a suspension until the requirements
    were met and printed as a closure for good.

    What is typed here is the letter. It is what the screen shows, what the
    reviewer reads, what prints, and what the Word export carries. Not
    offered when drafting, because the body depends on which letter it is
    and that is chosen on this same form - draft it first, then correct the
    wording with the letter in front of you.
  --}}
  @if($letter)
  <section>
    <h3>The letter itself</h3>
    <div class="desc">
      The wording that will be read, signed, printed and exported &mdash; one letter, not two
    </div>

    @if($bodySource === \App\Services\LetterText::STORED)
      <div class="note" style="border-left-color:var(--tertiary)">
        <strong style="color:#A08B68">Your own wording</strong>
        This letter carries wording that was edited here. It no longer follows
        the approved form, so a change to that form will not reach it.
      </div>
    @elseif($bodySource === \App\Services\LetterText::FORM)
      <div class="note">
        <strong>From the approved form</strong>
        Taken from <code>{{ $bodyFile }}</code>, the City's approved stationery for
        {{ $typeName }}. Edit it and this letter keeps what you write; leave it and
        it follows the form.
      </div>
    @else
      <div class="note">
        <strong>From the standard clauses</strong>
        {{ $typeName }} has no approved form for this letter yet, so the wording is
        the unit's standard clauses. Edit it and this letter keeps what you write.
      </div>
    @endif

    <label for="letter_body">Body &mdash; one paragraph per block, separated by a blank line</label>
    <textarea name="letter_body" id="letter_body" rows="18" class="l-body"
      >{{ old('letter_body', $bodyText) }}</textarea>

    {{--
      What each marker will become, with the value this letter actually
      carries. An officer editing wording needs to know that ${premises}
      is not a typo and what it will print as - and a paragraph whose
      marker has no value is left out of the letter rather than printed
      with a gap, so the blanks matter.
    --}}
    <details class="l-facts">
      <summary>Markers you can use &mdash; {{ count($bodyFacts) }} facts from this inspection</summary>
      <div class="tbl-wrap">
        <table>
          <thead><tr><th style="width:190px">Marker</th><th>Prints as</th></tr></thead>
          <tbody>
            @foreach($bodyFacts as $name => $value)
              <tr>
                <td><code>${{ '{' . $name . '}' }}</code></td>
                <td>
                  @if(filled($value))
                    {{ \Illuminate\Support\Str::limit($value, 90) }}
                  @else
                    <em style="color:#8D6E63">not recorded &mdash; a paragraph using it is left out</em>
                  @endif
                </td>
              </tr>
            @endforeach
            <tr>
              <td><code>${{ '{recommendations}' }}</code></td>
              <td>The inspector's own list, as its own block. On a line of its own.</td>
            </tr>
          </tbody>
        </table>
      </div>
    </details>

    @if($bodySource === \App\Services\LetterText::STORED)
      <div style="margin-top:14px">
        <button type="submit" name="body_action" value="restore" class="btn btn-ghost"
                onclick="return confirm('Discard your wording and go back to the approved form?')">
          Restore the approved wording
        </button>
      </div>
    @endif
  </section>
  @endif

  <div class="save-bar">
    <div class="sb-note">The letter is drafted in Kinyarwanda using the unit's standard wording.
      Review the generated document before submitting it for verification.</div>
    <div class="sb-actions">
      <a href="{{ route('inspection.show', $inspection) }}" class="btn btn-ghost">Cancel</a>
      <button type="submit" class="btn btn-success">{{ $letter ? 'Save Letter' : 'Create Draft' }}</button>
    </div>
  </div>
</form>



<script>
(function () {
  var subject = document.getElementById('subject');
  var deadline = document.getElementById('deadline');
  var prior = document.getElementById('prior-block');

  /* The amount in words is asked for on a notice of fine and on nothing
     else, so the block is shown for that one letter type. */
  var fine = document.getElementById('fine-block');

  function show(type) {
    prior.style.display = (type === 'enforcement') ? 'none' : '';
    fine.style.display  = (type === 'fine') ? '' : 'none';
  }

  document.querySelectorAll('input[name=letter_type]').forEach(function (r) {
    r.addEventListener('change', function () {
      if (!subject.value || subject.dataset.auto !== 'no') {
        subject.value = r.dataset.subject;
        subject.dataset.auto = 'yes';
      }
      if (r.dataset.deadline && r.dataset.deadline !== '0') deadline.value = r.dataset.deadline;
      show(r.value);
    });
  });

  subject.addEventListener('input', function () { subject.dataset.auto = 'no'; });

  var checked = document.querySelector('input[name=letter_type]:checked');
  if (checked) {
    if (!subject.value) subject.value = checked.dataset.subject;
    show(checked.value);
  } else {
    fine.style.display = 'none';
  }
})();
</script>

@endsection

@push('styles')
{{-- The same skin the dashboards wear - typeface, text colours,
     the white panel and the green topbar. See partials/unit-skin. --}}
@include('partials.unit-skin')

<style>
  .type-grid{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}
  .type-card{display:block;border:1px solid var(--border);padding:18px;cursor:pointer;
             transition:all .2s;margin:0;text-transform:none;color:inherit}
  .type-card:hover{border-color:var(--primary)}
  .type-card input{position:absolute;opacity:0}
  .type-card:has(input:checked){border-color:var(--primary);background:#E8F4FA;border-width:2px}
  .type-card b{display:block;font-family:var(--f-head);font-size:15px;font-weight:600;color:var(--ink)}
  .type-card .rw{display:block;font-family:var(--f-body);font-size:12.5px;color:var(--body-text);
                 font-style:italic;margin-top:3px;text-transform:none;letter-spacing:0}
  .type-card .dl{display:inline-block;margin-top:8px;font-family:var(--f-head);font-size:10.5px;
                 font-weight:600;letter-spacing:.5px;background:var(--canvas);color:var(--tertiary);
                 padding:2px 9px;text-transform:uppercase}
  .type-card.no-form{border-style:dashed}
  .form-state{display:block;margin-top:9px;font-family:var(--f-head);font-size:10.5px;
              font-weight:600;letter-spacing:.4px;text-transform:uppercase}
  .form-state.ok{color:var(--success,#2E7D32)}
  .form-state.gap{color:#8D6E63}
  .l-body{width:100%;min-height:300px;font-family:var(--f-body);font-size:14.5px;
           line-height:1.8;padding:14px;border:1px solid var(--border);resize:vertical}
  .l-facts{margin-top:16px;border:1px solid var(--border)}
  .l-facts summary{cursor:pointer;padding:11px 14px;font-family:var(--f-head);font-size:12px;
           font-weight:600;letter-spacing:.4px;text-transform:uppercase;color:var(--tertiary);
           background:var(--canvas)}
  .l-facts code{font-size:12.5px;background:var(--canvas);padding:1px 5px}
  .fgrid{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}
  .fgrid .f2{grid-column:span 2}
  @media(max-width:660px){.fgrid .f2{grid-column:span 1}}
  ol.reqs{margin:0 0 0 20px;font-size:14px;line-height:1.9}
  .save-bar{position:sticky;bottom:0;background:var(--white);padding:18px 22px;
    display:flex;justify-content:space-between;align-items:center;gap:18px;flex-wrap:wrap;
    box-shadow:0 -3px 16px rgba(0,0,0,.07)}
  .sb-note{font-size:13px;color:var(--body-text);flex:1;min-width:220px}
  .sb-actions{display:flex;gap:10px}
</style>
@endpush
