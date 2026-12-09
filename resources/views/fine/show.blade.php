@extends('layouts.app')
@section('title', 'Fine ' . ($fine->reference ?: ''))

@section('content')

@php
  // Confirmed-but-unsettled reads as "Unpaid" everywhere a fine's status is
  // shown, matching the Recovery dashboard - every other status headlines as-is.
  $statusLabel = fn () => $fine->status === 'confirmed' ? 'Unpaid' : Str::headline($fine->status);
@endphp

<div class="page-head">
  <div>
    <div class="crumb">Enforcement &middot; {{ $statusLabel() }}</div>
    <h2>{{ $fine->entity->name }}</h2>
    <p>{{ $fine->reference ?: 'Reference assigned on confirmation' }}
       @if($fine->inspection) &middot; from the inspection of {{ $fine->inspection->inspection_date->format('j F Y') }}@endif</p>
  </div>
  <div class="head-actions">
    {{--
      The letter that carries this fine, in whichever of its two shapes
      it actually has - Fine::letterLink() answers for both, so this and
      the "Letter" row in the table below cannot disagree.
    --}}
    @if($link = $fine->letterLink(auth()->user()))
      <a href="{{ $link['url'] }}" class="btn btn-ghost"
         @if($link['kind'] === 'scan') target="_blank" @endif>Letter</a>
    @endif
    {{-- The Senior Inspector's own way in. The form itself is at the
         foot of the page, where an override belongs - this is so it can
         be reached without reading past the payments to find it. --}}
    @if($canOverride)
      <a href="#correct" class="btn btn-ghost">Correct</a>
    @endif
    <a href="{{ route('fine.index') }}" class="btn btn-ghost">Register</a>
  </div>
</div>

@if($errors->any())
  <div class="callout"><b>Cannot proceed</b><p style="font-size:14px;font-weight:400">{{ $errors->first() }}</p></div>
@endif

<div class="money {{ \App\Models\Fine::statusTone($fine->status) }}">
  <div>
    <div class="m-label">Amount</div>
    <div class="m-big">{{ number_format((float) $fine->amount) }} <span>RWF</span></div>
  </div>
  <div>
    <div class="m-label">Paid</div>
    <div class="m-mid">{{ number_format((float) $fine->amount_paid) }}</div>
  </div>
  <div>
    <div class="m-label">Outstanding</div>
    <div class="m-mid">{{ $fine->isPayable() ? number_format($fine->outstanding()) : '—' }}</div>
  </div>
  <div style="text-align:right">
    <div class="m-label">Status</div>
    <div class="m-status">{{ $statusLabel() }}</div>
    @if($fine->isOverdue())<div class="m-over">Overdue since {{ $fine->due_date->format('j M Y') }}</div>@endif
  </div>
</div>

<div class="grid2">
  <section>
    <h3>The penalty</h3>
    <div class="desc">As proposed and decided</div>
    <table>
      <tbody>
        <tr><td class="k">Premises</td><td><strong>{{ $fine->entity->name }}</strong><br>
          <span class="mini">{{ collect([$fine->entity->district, $fine->entity->sector])->filter()->implode(' · ') }}</span></td></tr>
        <tr><td class="k">Owner</td><td>{{ $fine->entity->owner ?: '—' }}</td></tr>
        @if($fine->building_category)
          <tr><td class="k">Building category</td><td>{{ $fine->building_category }}</td></tr>
        @endif
        @if($fine->removal_ordered)
          <tr><td class="k">Removal</td><td><span class="pill poor">Ordered</span></td></tr>
        @endif
        <tr><td class="k">Reason</td><td>{{ $fine->reason }}</td></tr>
        <tr><td class="k">Legal basis</td><td>{{ $fine->legal_basis ?: '—' }}</td></tr>
        <tr><td class="k">Due</td><td>{{ $fine->due_date?->format('j F Y') ?: 'Not set' }}</td></tr>
        {{-- Who proposed and who decided, and on what date, are not shown
             here: the penalty is the schedule's, not an individual's.

             This used to show confirm_note's own text instead - an
             auto-generated audit sentence such as "Served on paper.
             Loaded from Typed by [name], letter [ref]." for a fine
             recorded on paper, which put the officer's name back on the
             page through the one note nobody was reading for identity.
             The reference it was trying to name is shown directly now,
             as the link that actually opens the letter. --}}
        @php $link = $fine->letterLink(auth()->user()); @endphp
        <tr>
          <td class="k">Letter</td>
          <td>
            @if($link)
              <a href="{{ $link['url'] }}" @if($link['kind'] === 'scan') target="_blank" @endif>
                {{ $link['reference'] }}
              </a>
            @elseif($fine->case_reference)
              {{ $fine->case_reference }}
            @else
              &mdash;
            @endif
          </td>
        </tr>
        {{-- The letter that waived it, where one did. Shown to anyone who
             may read the fine: the Recovery Officer who would otherwise
             be chasing this money is who most needs to see why they are
             not. --}}
        @if($fine->hasWaiverLetter())
          <tr>
            <td class="k">Waiver</td>
            <td>
              <a href="{{ route('fine.waiver', $fine) }}" target="_blank" rel="noopener">
                {{ $fine->waiver_name }}
              </a>
              @if($fine->waiverUploader)
                <br><span class="mini">attached by {{ $fine->waiverUploader->name }}</span>
              @endif
            </td>
          </tr>
        @endif
      </tbody>
    </table>
  </section>

  {{--
    No letter yet - shown and fixable regardless of status.

    Independent of $canConfirm, which is true only while the fine is
    still proposed: a fine already confirmed - some of the register's own
    rows arrived that way, with nothing scanned - needs this exactly as
    much, and previously had no way at all to get it. Whoever holds
    fine.confirm may attach it here; nobody else is offered the form,
    since paperwork rather than collection is their part in this.
  --}}
  @can('fine.confirm')
    @unless($fine->hasLetter())
      <section>
        <div class="callout">
          <b>No letter yet</b>
          <p style="font-size:13.5px;font-weight:400">
            @if($fine->status === \App\Models\Fine::PROPOSED)
              Nothing is confirmed until the letter exists - either a scanned one
              attached to this fine, or one drafted and signed from the inspection.
            @else
              This fine is {{ $fine->status }}, but no letter was ever attached to
              it - nothing to show the business was served, or a court, if the
              debt were ever disputed.
            @endif
          </p>
          <form method="post" action="{{ route('fine.import.fine.attach', $fine) }}"
                enctype="multipart/form-data" style="margin-top:10px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            @csrf
            <input type="file" name="evidence" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff" required>
            <button type="submit" class="btn btn-success btn-sm">Attach the scanned letter</button>
          </form>
        </div>
      </section>
    @endunless
  @endcan

  <section>
    @if($canConfirm)
      <h3>Confirm this fine</h3>
      <div class="desc">Confirming makes it payable. The amount may be adjusted.</div>
      <form method="post" action="{{ route('fine.confirm', $fine) }}">
        @csrf
        <div style="display:grid;gap:14px">
          <div><label>Decision</label>
            <select name="decision" id="decision">
              <option value="confirm">Confirm the fine</option>
              <option value="waive">Waive it</option>
              <option value="cancel">Cancel it</option>
            </select></div>
          <div id="amt"><label>Amount (RWF)</label>
            <input type="number" name="amount" step="1" min="1" value="{{ (int) $fine->amount }}"></div>
          <div id="due"><label>Due date</label>
            <input type="date" name="due_date" value="{{ $fine->due_date?->format('Y-m-d') ?: now()->addDays(30)->format('Y-m-d') }}"></div>
          <div><label>Note</label><textarea name="note" rows="3"></textarea></div>
          <div><button type="submit" class="btn btn-success">Record Decision</button></div>
        </div>
      </form>
      <script>
        document.getElementById('decision').addEventListener('change', function () {
          var show = this.value === 'confirm';
          document.getElementById('amt').style.display = show ? '' : 'none';
          document.getElementById('due').style.display = show ? '' : 'none';
        });
      </script>

    @elseif($canRecord)
      <h3>Record a payment</h3>
      <div class="desc">{{ number_format($fine->outstanding()) }} RWF outstanding</div>
      <form method="post" action="{{ route('fine.pay', $fine) }}">
        @csrf
        <div style="display:grid;gap:14px">
          <div><label>Amount received (RWF)</label>
            <input type="number" name="amount" step="1" min="1" max="{{ (int) $fine->outstanding() }}"
                   value="{{ (int) $fine->outstanding() }}" required></div>
          <div><label>Date received</label>
            <input type="date" name="paid_on" max="{{ date('Y-m-d') }}" value="{{ date('Y-m-d') }}" required></div>
          <div><label>Bank</label>
            <select name="method" required>
              <option value="">Select the bank</option>
              <option>Bank of Kigali (BK)</option>
              <option>I&amp;M Bank</option>
              <option>Equity Bank</option>
              <option>Access Bank</option>
              <option>Ecobank</option>
              <option>GT Bank</option>
              <option>NCBA Bank</option>
              <option>BPR Bank</option>
              <option>Cogebanque</option>
              <option>Other</option>
            </select></div>
          <div><label>Deposit slip / transaction reference number</label>
            <input type="text" name="reference" required></div>
          <div><label>Note</label><textarea name="note" rows="2"></textarea></div>
          <div><button type="submit" class="btn btn-success">Record Payment</button></div>
        </div>
      </form>

    @else
      <h3>Status</h3>
      <div class="desc">No action is available to you on this fine</div>
      <div class="empty" style="padding:30px">
        <b>{{ $statusLabel() }}</b>
        <span>
          @switch($fine->status)
            @case('proposed') Awaiting confirmation by a Senior or Chief Inspector. @break
            @case('paid')     Settled in full. @break
            @case('waived')   Waived and no longer payable. @break
            @case('cancelled')Cancelled. @break
            @default          Payable. The Recovery Officer records settlement.
          @endswitch
        </span>
      </div>
    @endif
  </section>
</div>

@if($fine->payments->count())
<section>
  <h3>Payments received</h3>
  <div class="desc">{{ $fine->payments->count() }} recorded</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Date</th><th style="text-align:right">Amount</th><th>Bank</th>
                 <th>Reference</th><th>Recorded by</th><th>Note</th><th>Status</th>
                 @if($canConfirmPayment || $canEditPayment)<th></th>@endif</tr></thead>
      <tbody>
        @foreach($fine->payments as $p)
          <tr id="payment-row-{{ $p->id }}">
            <td style="white-space:nowrap">{{ $p->paid_on->format('j M Y') }}</td>
            <td class="num">{{ number_format((float) $p->amount) }}</td>
            <td style="font-size:12.5px">{{ $p->method }}</td>
            <td style="font-size:12.5px">{{ $p->reference ?: '—' }}</td>
            <td style="font-size:12.5px">{{ $p->recorder?->name }}</td>
            <td style="font-size:12.5px">{{ $p->note ?: '—' }}</td>
            <td style="font-size:12.5px">
              @if($p->isPending())
                <span class="pill weak">Pending confirmation</span>
              @else
                <span class="pill good">Confirmed</span>
              @endif
              @if($p->edited_at)
                <div class="mini" style="color:var(--tertiary);margin-top:3px">
                  Corrected by {{ $p->editor?->name }}
                  @if($p->edit_reason) &mdash; {{ $p->edit_reason }}@endif
                </div>
              @endif
            </td>
            @if($canConfirmPayment || $canEditPayment)
              <td style="white-space:nowrap">
                @if($canConfirmPayment && $p->isPending())
                  <form method="post" action="{{ route('fine.payment.confirm', [$fine, $p]) }}" style="display:inline">
                    @csrf
                    <button type="submit" class="btn btn-ghost btn-sm">Confirm</button>
                  </form>
                @endif
                @if($canEditPayment)
                  <button type="button" class="btn btn-ghost btn-sm"
                          onclick="document.getElementById('edit-payment-{{ $p->id }}').style.display='table-row'; document.getElementById('payment-row-{{ $p->id }}').style.display='none'">
                    Edit
                  </button>
                  <button type="button" class="btn btn-ghost btn-sm"
                          onclick="document.getElementById('delete-payment-{{ $p->id }}').style.display='table-row'; document.getElementById('payment-row-{{ $p->id }}').style.display='none'">
                    Delete
                  </button>
                @endif
              </td>
            @endif
          </tr>
          @if($canEditPayment)
            <tr id="edit-payment-{{ $p->id }}" style="display:none">
              <td colspan="8">
                <form method="post" action="{{ route('fine.payment.edit', [$fine, $p]) }}" style="padding:10px 0">
                  @csrf
                  @method('PUT')
                  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px">
                    <div><label>Amount received (RWF)</label>
                      <input type="number" name="amount" step="1" min="1" value="{{ (int) $p->amount }}" required></div>
                    <div><label>Date received</label>
                      <input type="date" name="paid_on" max="{{ date('Y-m-d') }}" value="{{ $p->paid_on->format('Y-m-d') }}" required></div>
                    <div><label>Bank</label>
                      <select name="method" required>
                        <option value="">Select the bank</option>
                        @foreach(['Bank of Kigali (BK)','I&M Bank','Equity Bank','Access Bank','Ecobank','GT Bank','NCBA Bank','BPR Bank','Cogebanque','Other'] as $bank)
                          <option @selected($p->method === $bank)>{{ $bank }}</option>
                        @endforeach
                      </select></div>
                    <div><label>Deposit slip / transaction reference</label>
                      <input type="text" name="reference" value="{{ $p->reference }}" required></div>
                    <div style="grid-column:1/-1"><label>Note</label>
                      <textarea name="note" rows="2">{{ $p->note }}</textarea></div>
                    @if((int) $p->recorded_by !== auth()->id())
                      <div style="grid-column:1/-1"><label>Reason for this change <span style="font-weight:400">(required &mdash; you did not record this payment)</span></label>
                        <textarea name="reason" rows="2" required></textarea></div>
                    @else
                      <div style="grid-column:1/-1"><label>Reason for this change <span style="font-weight:400">(optional)</span></label>
                        <textarea name="reason" rows="2"></textarea></div>
                    @endif
                  </div>
                  <div style="margin-top:12px;display:flex;gap:10px">
                    <button type="submit" class="btn btn-success btn-sm">Save correction</button>
                    <button type="button" class="btn btn-ghost btn-sm"
                            onclick="document.getElementById('edit-payment-{{ $p->id }}').style.display='none'; document.getElementById('payment-row-{{ $p->id }}').style.display='table-row'">
                      Cancel
                    </button>
                  </div>
                </form>
              </td>
            </tr>
            <tr id="delete-payment-{{ $p->id }}" style="display:none">
              <td colspan="8">
                <form method="post" action="{{ route('fine.payment.destroy', [$fine, $p]) }}" style="padding:10px 0">
                  @csrf
                  @method('DELETE')
                  <div class="alert-bad" style="margin-bottom:12px">
                    Removing this payment returns FRW {{ number_format((float) $p->amount) }} to outstanding
                    on this fine. This cannot be undone from here.
                  </div>
                  <label>Reason for removing this payment <span style="font-weight:400">(required)</span></label>
                  <textarea name="reason" rows="2" required placeholder="e.g. recorded against the wrong fine, or the owner never actually paid"></textarea>
                  <div style="margin-top:12px;display:flex;gap:10px">
                    <button type="submit" class="btn btn-danger btn-sm"
                            onclick="return confirm('Remove this payment? The fine will go back to being unpaid for this amount.')">
                      Remove payment
                    </button>
                    <button type="button" class="btn btn-ghost btn-sm"
                            onclick="document.getElementById('delete-payment-{{ $p->id }}').style.display='none'; document.getElementById('payment-row-{{ $p->id }}').style.display='table-row'">
                      Cancel
                    </button>
                  </div>
                </form>
              </td>
            </tr>
          @endif
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

<section>
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap">
    <div>
      <h3>Appeals</h3>
      <div class="desc">Disputes an owner has raised against this fine</div>
    </div>
    @if($canAppeal)
      <a href="{{ route('fine.appeal.create', $fine) }}" class="btn btn-ghost btn-sm">File an appeal</a>
    @endif
  </div>

  @if($fine->appeals->isEmpty())
    <div class="empty" style="padding:30px">
      <b>None filed</b>
      <span>
        @if($canAppeal)
          Nothing has been raised against this fine yet.
        @elseif(! $fine->letterSigned())
          The letter has not been signed and served yet, so there is nothing stated
          to appeal against.
        @elseif($fine->payments()->exists())
          Payment has been recorded against this fine, so it is no longer open to
          appeal. Anything beyond that is for the recovery officers to weigh.
        @else
          Either nothing has been raised, or this fine is no longer open to appeal.
        @endif
      </span>
    </div>
  @else
    <div class="tbl-wrap">
      <table>
        <thead><tr><th>Filed</th><th>Appellant</th><th>Status</th><th>Recorded by</th><th></th></tr></thead>
        <tbody>
          @foreach($fine->appeals as $a)
            <tr>
              <td style="white-space:nowrap">{{ $a->filed_on->format('j M Y') }}</td>
              <td>{{ $a->appellant_name ?: '—' }}</td>
              <td><span class="pill {{ $a->status === 'responded' ? 'good' : 'weak' }}">{{ Str::headline($a->status) }}</span></td>
              <td style="font-size:12.5px">{{ $a->recorder?->name ?: '—' }}</td>
              <td><a href="{{ route('appeal.show', $a) }}">Open</a></td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
</section>

{{--
  Correcting the fine after it was confirmed - the Senior Inspector's
  alone, behind fine.override.

  Every other route into a fine is one-way: the Secretary confirms and
  may then change nothing, an adjustment may only reduce and only before
  the letter is signed, and the import screen's edit form locks on
  confirmation. That left a confirmed row with the wrong premises name,
  paid figure or status with no remedy at all, which is why hundreds of
  the paper register's rows were standing wrong. This is the remedy, and
  what holds it is the permission and the written reason rather than a
  narrower set of fields. See FineOverrideController.
--}}
@if($canOverride)
<section id="correct">
  <h3>Correct this fine</h3>
  <div class="desc">For a fine already confirmed &mdash; the figures, the status, the
    premises name, or back to a proposal. A fine already settled in full is reached the
    same way. Every change is kept with your name and the reason you give.</div>

  <form method="post" action="{{ route('fine.override', $fine) }}"
        enctype="multipart/form-data">
    @csrf
    @method('PUT')

    <div class="ov-grid">
      <div>
        <label>Status</label>
        <select name="status" id="ov-status" required>
          @foreach(\App\Http\Controllers\FineOverrideController::STATUSES as $value => $label)
            <option value="{{ $value }}" @selected(old('status', $fine->status) === $value)>
              {{ $label }}
            </option>
          @endforeach
        </select>
        <div class="hint">
          &ldquo;Paid in full&rdquo; sets the paid figure to the whole amount;
          &ldquo;Unpaid&rdquo; and &ldquo;Proposal&rdquo; set it to nothing.
          Waiving takes the signed letter below.
        </div>
      </div>

      <div>
        <label>Fine to be paid (RWF)</label>
        <input type="number" name="amount" step="0.01" min="1"
               value="{{ old('amount', (float) $fine->amount) }}" required>
        <div class="hint">May be raised as well as reduced. What the schedule first set is kept.</div>
      </div>

      <div>
        <label>Paid (RWF)</label>
        <input type="number" name="amount_paid" step="0.01" min="0"
               value="{{ old('amount_paid', (float) $fine->amount_paid) }}" required>
        <div class="hint">
          @if($paidFromPayments)
            {{ $fine->payments->count() }}
            {{ \Illuminate\Support\Str::plural('entry', $fine->payments->count()) }}
            {{ $fine->payments->count() === 1 ? 'is' : 'are' }} recorded above. Changing this
            figure reverses {{ $fine->payments->count() === 1 ? 'it' : 'them' }} &mdash; kept on
            record, with your reason &mdash; and restates what you enter here as the amount
            received. Leave it as it stands to correct anything else without touching the money.
          @else
            Nothing was collected through the platform on this fine, so this column is the only
            record of what was paid.
          @endif
        </div>
      </div>

      <div>
        <label>Premises</label>
        <input type="text" name="premises_name" maxlength="255"
               value="{{ old('premises_name', $fine->entity->name) }}" required>
        <div class="hint">Changing this changes the premises everywhere, not only on this fine.</div>
      </div>

      <div>
        <label>Owner</label>
        <input type="text" name="premises_owner" maxlength="255"
               value="{{ old('premises_owner', $fine->entity->owner) }}">
      </div>

      <div>
        <label>Letter reference</label>
        <input type="text" name="case_reference" maxlength="60"
               value="{{ old('case_reference', $fine->case_reference) }}">
        <div class="hint">As it is written on the letter.</div>
      </div>

      <div>
        <label>Letter issued</label>
        <input type="date" name="issued_on" value="{{ old('issued_on', $fine->issued_on?->format('Y-m-d')) }}">
      </div>

      <div>
        <label>Premises inspected</label>
        <input type="date" name="inspected_on" value="{{ old('inspected_on', $fine->inspected_on?->format('Y-m-d')) }}">
      </div>

      <div>
        <label>Due</label>
        <input type="date" name="due_date" value="{{ old('due_date', $fine->due_date?->format('Y-m-d')) }}">
      </div>

      <div>
        <label>Building category</label>
        <input type="text" name="building_category" maxlength="40"
               value="{{ old('building_category', $fine->building_category) }}">
      </div>

      <div>
        <label>Action taken</label>
        <input type="text" name="legal_basis" maxlength="255"
               value="{{ old('legal_basis', $fine->legal_basis) }}">
      </div>

      <div>
        <label>&nbsp;</label>
        <label style="font-size:13px;display:inline-flex;gap:8px;align-items:center;padding-top:8px">
          <input type="checkbox" name="removal_ordered" value="1"
                 @checked(old('removal_ordered', $fine->removal_ordered))>
          Removal ordered
        </label>
      </div>
    </div>

    <div style="margin-top:14px">
      <label>Faults</label>
      <textarea name="faults" rows="2" maxlength="2000" required>{{ old('faults', $fine->reason) }}</textarea>
    </div>

    {{--
      The letter that waives the fine.

      Required to waive and asked for nowhere else, because waiving is
      the one correction here that gives money away: the written reason
      stands behind a misspelt name, but not behind six million francs
      the register says is owed and is not going to be collected. Shown
      only when Waived is chosen - the server requires it on that status
      regardless of what this does, so the toggle is a courtesy.

      A fine already carrying a waiver keeps it; choosing another file
      replaces it.
    --}}
    <div style="margin-top:14px" id="ov-waiver" hidden>
      <label>Signed waiver letter
        <span style="font-weight:400">(required to waive)</span></label>
      <input type="file" name="waiver" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff">
      <div class="hint">
        PDF or a scan, up to {{ \App\Http\Controllers\FineOverrideController::WAIVER_MAX_MB }} MB.
        @if($fine->hasWaiverLetter())
          On file:
          <a href="{{ route('fine.waiver', $fine) }}" target="_blank" rel="noopener">{{ $fine->waiver_name }}</a>
          @if($fine->waiver_uploaded_at)
            &middot; {{ $fine->waiver_uploaded_at->copy()->setTimezone(\App\Services\TableExport::ZONE)->format('j M Y') }}
          @endif
          &middot; choosing another file replaces it.
        @else
          This is what the City would be asked to produce if the waiver were ever questioned.
        @endif
      </div>
    </div>

    <div style="margin-top:14px">
      <label>Reason for this correction <span style="font-weight:400">(required)</span></label>
      <textarea name="reason" rows="2" required
                placeholder="e.g. typed from the wrong line of the register - this letter was served on the neighbouring parcel">{{ old('reason') }}</textarea>
      <div class="hint">Kept against the fine with your name, whatever is changed.</div>
    </div>

    <div style="margin-top:14px">
      <button type="submit" class="btn btn-success">Save correction</button>
    </div>
  </form>

  <script>
    (function () {
      var status = document.getElementById('ov-status');
      var waiver = document.getElementById('ov-waiver');

      function sync() { waiver.hidden = status.value !== 'waived'; }

      status.addEventListener('change', sync);
      /* Run once on load, so a form coming back from a refused save -
         the waiver was the thing missing - reopens showing the field
         that was asked for rather than hiding it again. */
      sync();
    })();
  </script>

  {{--
    And deleting it outright. Behind a link and a reason, the way the
    whole register's deletion is: soft-deleted, so it stops counting
    anywhere while what it was worth stays on the record.
  --}}
  <div style="margin-top:26px;padding-top:18px;border-top:1px solid var(--line)">
    <button type="button" class="link-danger" id="fine-del-link"
            onclick="document.getElementById('fine-del').hidden=false;this.hidden=true">
      Delete this fine
    </button>

    <div id="fine-del" hidden style="margin-top:12px">
      <form method="post" action="{{ route('fine.destroy', $fine) }}">
        @csrf
        @method('DELETE')
        <div class="alert-bad" style="margin-bottom:12px">
          This fine stops counting in the register and in every arrears total.
          @if($fine->payments->count())
            <strong>FRW {{ number_format((float) $fine->amount_paid) }} has been recorded as paid
            against it</strong> &mdash; those payments stay on record and are not reversed by this.
          @endif
          @if($fine->appeals->count())
            An appeal has been filed against it.
          @endif
          Correct it above instead, unless it should never have existed.
        </div>
        <label>Reason for deleting this fine <span style="font-weight:400">(required)</span></label>
        <textarea name="reason" rows="2" required
                  placeholder="e.g. the same letter was loaded twice and this is the duplicate row"></textarea>
        <div style="margin-top:12px;display:flex;gap:10px">
          <button type="submit" class="btn btn-danger btn-sm"
                  onclick="return confirm('Delete this fine? It will stop counting anywhere in the register.')">
            Delete the fine
          </button>
          <button type="button" class="btn btn-ghost btn-sm"
                  onclick="document.getElementById('fine-del').hidden=true;document.getElementById('fine-del-link').hidden=false">
            Cancel
          </button>
        </div>
      </form>
    </div>
  </div>
</section>
@endif

{{--
  What has been corrected on this fine, and why.

  Shown to anyone who may read the fine rather than only to the office
  that may correct it: a Recovery Officer chasing a figure that changed
  last week is the person who most needs to know it changed, and by
  whose hand.
--}}
@if($fine->amendments->isNotEmpty())
<section>
  <h3>Corrections</h3>
  <div class="desc">{{ $fine->amendments->count() }} recorded against this fine since it was confirmed</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>When</th><th>What</th><th>Was</th><th>Now</th><th>By</th><th>Reason</th></tr></thead>
      <tbody>
        @foreach($fine->amendments as $a)
          <tr>
            {{-- Kigali time. The column is written in UTC, which the app
                 still runs on, so a correction made at four would read
                 as two if it were printed raw. --}}
            <td style="white-space:nowrap;font-size:12.5px">{{ $a->created_at->copy()->setTimezone(\App\Services\TableExport::ZONE)->format('j M Y, H:i') }}</td>
            <td style="font-size:12.5px">{{ $a->label() }}</td>
            <td style="font-size:12.5px">{{ $a->was() }}</td>
            <td style="font-size:12.5px"><strong>{{ $a->now() }}</strong></td>
            <td style="font-size:12.5px">{{ $a->actor?->name ?: '—' }}<br>
              <span class="mini">{{ $a->actor_role }}</span></td>
            <td style="font-size:12.5px">{{ $a->reason }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
@endif

@endsection

@push('styles')
<style>
  .ov-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px}
  .ov-grid .hint,#correct .hint{font-size:11.5px;color:var(--tertiary);margin-top:4px}
  .money{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:20px;
         padding:24px 26px;margin-bottom:22px;color:#fff;align-items:center}
  .money.good{background:var(--success)} .money.weak{background:var(--warning)}
  .money.poor{background:var(--danger)}  .money.fair{background:var(--primary)}
  .money.na{background:#9E9E9E}
  .m-label{font-family:var(--f-head);font-size:10px;letter-spacing:1.2px;text-transform:uppercase;
           opacity:.9;font-weight:600}
  .m-big{font-family:var(--f-head);font-size:34px;font-weight:800;line-height:1.1}
  .m-big span{font-size:15px;font-weight:600}
  .m-mid{font-family:var(--f-head);font-size:23px;font-weight:700}
  .m-status{font-family:var(--f-head);font-size:19px;font-weight:700}
  .m-over{font-size:11.5px;opacity:.95;margin-top:3px}
  td.k{color:var(--tertiary);width:30%;font-family:var(--f-head);font-size:11.5px;
       text-transform:uppercase;letter-spacing:.5px}
  .mini{font-size:11.5px;color:var(--tertiary)}
</style>
@endpush
