@extends('layouts.app')
@section('title', 'Check the register')

{{--
  Look before recording.

  The officer is holding a letter and wants one question answered: is this
  already in the register, and if it is, what is left to do with it? Until
  this screen the only search was inside a single batch, which is no use to
  somebody who does not know which load a letter arrived on.

  Every answer therefore ends in an instruction, not a status: confirm it,
  leave it, or record it. See FineImportController::check().
--}}

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Fines &middot; Before you record</div>
    <h2>Check the register</h2>
    <p>Search every fine the platform holds &mdash; loaded from a register, typed in, or
       raised from an inspection &mdash; before recording anything new. One letter served on
       one premises is one fine, however many sheets it appears on.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('fine.import.index') }}" class="btn btn-ghost">Load the register</a>
    <a href="{{ route('fine.import.duplicates') }}" class="btn btn-ghost">Duplicates</a>
  </div>
</div>

<section>
  <form method="get" action="{{ route('fine.import.check') }}" class="ck-form">
    <div class="ck-row">
      <input class="ck-input" type="search" name="q" value="{{ $term }}" autofocus
             placeholder="Letter reference, UPI, owner's name or telephone">
      <button type="submit" class="btn btn-primary">Check</button>
      @if($term !== '')
        <a href="{{ route('fine.import.check') }}" class="btn btn-ghost">Clear</a>
      @endif
    </div>
    <div class="ck-hint">
      For example <code>435/07.01.14/26</code>, <code>1/03/03/03/000700</code>, or
      <code>MUKAMANA</code>. Part of a reference is enough.
    </div>
  </form>
</section>

@if($term === '')

  <section>
    <div class="empty" style="padding:40px 30px">
      <b>Type what is on the letter</b>
      <span>The reference, the UPI or the owner's name. You will be told whether the
            register already holds it, and whether it has been confirmed.</span>
    </div>
  </section>

@elseif($fines->total() === 0)

  {{-- Nothing found: the one case where recording is the right next step,
       so the form to do it is one click away and arrives knowing what was
       searched for. --}}
  <section>
    <div class="ck-verdict ck-free">
      <b>Nothing recorded for &ldquo;{{ $term }}&rdquo;</b>
      <p>No fine in the register carries that reference, UPI, name or number. It is safe
         to record it &mdash; or load the sheet it belongs to.</p>
      @if($mayRegister)
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:4px">
          <a class="btn btn-success"
             href="{{ route('fine.import.index', ['prefill' => $term]) }}#manual-form">
            Record this premises
          </a>
          <a class="btn btn-ghost" href="{{ route('fine.import.index') }}">Load a register</a>
        </div>
      @endif
    </div>
  </section>

@else

  @php
    $proposed = $fines->getCollection()->where('status', \App\Models\Fine::PROPOSED)->count();
  @endphp

  <section>
    <div class="ck-verdict {{ $proposed > 0 ? 'ck-open' : 'ck-done' }}">
      <b>
        {{ number_format($fines->total()) }}
        {{ \Illuminate\Support\Str::plural('fine', $fines->total()) }} already recorded for
        &ldquo;{{ $term }}&rdquo;
      </b>
      <p>
        @if($proposed > 0)
          {{ $proposed }} of the {{ $fines->count() }} shown
          {{ $proposed === 1 ? 'is' : 'are' }} still a proposal &mdash; owed by nobody until
          somebody confirms it. Open it, check the figure against the letter, attach the
          scan and confirm. Do not record it again.
        @else
          All of them are confirmed. Nothing further is needed, and recording this letter
          again would charge the business twice.
        @endif
      </p>
    </div>

    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>Premises</th>
            <th>UPI</th>
            <th>Letter</th>
            <th>Inspected</th>
            <th class="num">Fine</th>
            <th>Where it came from</th>
            <th>What is left to do</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @foreach($fines as $fine)
            @php
              $isProposed = $fine->status === \App\Models\Fine::PROPOSED;
              $isDead     = in_array($fine->status, [\App\Models\Fine::CANCELLED,
                                                     \App\Models\Fine::WAIVED], true);
            @endphp
            <tr>
              <td>
                <strong>{{ $fine->entity?->owner ?: ($fine->entity?->name ?? '—') }}</strong>
                <div class="ck-sub">
                  {{ $fine->entity?->district ?? '—' }}
                  @if($fine->entity?->sector) &middot; {{ $fine->entity->sector }} @endif
                </div>
              </td>
              <td class="ck-mono">{{ $fine->entity?->upi ?? '—' }}</td>
              <td class="ck-mono">
                {{ $fine->case_reference ?: '—' }}
                <div class="ck-sub">{{ $fine->reference }}</div>
              </td>
              <td class="ck-small">{{ $fine->inspected_on?->format('j M Y') ?? '—' }}</td>
              <td class="num">{{ number_format((float) $fine->amount) }}</td>
              <td class="ck-small">
                @if($fine->import)
                  {{ $fine->import->filename }}
                  <div class="ck-sub">{{ $fine->import->created_at->format('j M Y') }}</div>
                @elseif($fine->inspection_id)
                  From an inspection
                @else
                  Recorded in the platform
                @endif
              </td>
              <td>
                @if($isProposed)
                  <span class="pill weak">Proposed</span>
                  <div class="ck-sub">
                    Entered, not yet confirmed.
                    {{ $fine->hasEvidence() ? 'The letter is attached — confirm it.'
                                            : 'Attach the scanned letter, then confirm.' }}
                  </div>
                @elseif($isDead)
                  <span class="pill na">{{ ucfirst($fine->status) }}</span>
                  <div class="ck-sub">No longer owed.</div>
                @else
                  <span class="pill good">
                    {{ ucfirst(str_replace('_', ' ', $fine->status)) }}
                  </span>
                  <div class="ck-sub">Entered and confirmed. Leave it as it is.</div>
                @endif
              </td>
              <td class="num" style="white-space:nowrap">
                @if($isProposed && $fine->import)
                  <a class="btn btn-primary btn-sm"
                     href="{{ route('fine.import.show', [$fine->import, 'status' => 'all',
                                   'q' => $fine->case_reference ?: $fine->entity?->upi]) }}">
                    Review &amp; confirm
                  </a>
                @else
                  <a class="btn btn-ghost btn-sm" href="{{ route('fine.show', $fine) }}">Open</a>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    <div style="margin-top:18px">{{ $fines->links() }}</div>

    @if($mayRegister)
      <div class="note" style="margin-top:18px">
        <strong>Is this a different letter to the same premises?</strong>
        A premises can be fined more than once &mdash; what must not happen twice is the same
        letter. If the reference above is not the one in your hand,
        <a href="{{ route('fine.import.index', ['prefill' => $term]) }}#manual-form">record it</a>.
      </div>
    @endif
  </section>

@endif

<footer>City of Kigali &mdash; IDMS (Inspection Data Management System) &middot; Fine register</footer>

@endsection

@push('styles')
<style>
  .ck-form{margin:0}
  .ck-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
  .ck-input{flex:1;min-width:260px;padding:14px 16px;border:1px solid #D3D8E0;border-radius:8px;
            font-size:16px;font-family:inherit;background:#fff;color:var(--ink)}
  .ck-input:focus{outline:none;border-color:var(--blue);box-shadow:0 0 0 3px rgba(0,51,160,.11)}
  .ck-hint{font-size:12px;color:var(--muted);margin-top:8px}
  .ck-hint code{background:var(--canvas);padding:1px 5px;border-radius:4px;font-size:11.5px}

  .ck-verdict{padding:18px 20px;border-radius:8px;margin-bottom:18px;border-left:4px solid var(--line)}
  .ck-verdict b{display:block;font-size:15px;margin-bottom:5px}
  .ck-verdict p{font-size:13px;margin:0 0 4px;max-width:70ch}
  .ck-free{background:#EAF7EE;border-left-color:var(--success)}
  .ck-free b{color:#1B6B3A}
  .ck-open{background:#FFF8E6;border-left-color:var(--warning)}
  .ck-open b{color:#8A6100}
  .ck-done{background:var(--canvas);border-left-color:var(--blue)}

  .ck-mono{font-family:Consolas,monospace;font-size:12px}
  .ck-small{font-size:12.5px}
  .ck-sub{font-size:11px;color:var(--muted);margin-top:3px;line-height:1.45}
</style>
@endpush
