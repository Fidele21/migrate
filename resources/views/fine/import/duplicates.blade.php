@extends('layouts.app')
@section('title', 'Duplicates in the register')

{{--
  The same decision, recorded more than once.

  Grouped by what makes two fines the same enforcement decision - one letter
  served on one premises - rather than by an identical row, because the
  copies are never identical: the serial number differs, the figure may have
  been corrected, the second load carried amounts the first did not.

  Nothing is removed in bulk here. Each group says which copy is furthest
  along, and only a proposal can be taken out; a confirmed fine is cancelled
  properly, with a reason, from the fine itself. See
  FineImportController::duplicates() and Fine::duplicateKey().
--}}

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Fines &middot; Cleaning the register</div>
    <h2>Recorded more than once</h2>
    <p>One letter served on one premises is one fine. These are the letters the register
       holds twice or more &mdash; from a sheet loaded again, or a letter typed in that a
       sheet had already brought.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('fine.import.check') }}" class="btn btn-ghost">Check the register</a>
    <a href="{{ route('fine.import.index') }}" class="btn btn-ghost">Load the register</a>
  </div>
</div>

@if(session('status'))
  <div class="flash">{{ session('status') }}</div>
@endif

@if($errors->any())
  <div class="callout">
    <b>That could not be done</b>
    <p style="font-size:13.5px;font-weight:400">
      @foreach($errors->all() as $e)&bull; {{ $e }}<br>@endforeach
    </p>
  </div>
@endif

@if($groups->isEmpty())

  <section>
    <div class="empty" style="padding:40px 30px">
      <b>Nothing is recorded twice</b>
      <span>Every letter in the register appears once against its premises.</span>
    </div>
  </section>

@else

  <div class="stats">
    <div class="stat y"><b>{{ number_format($groups->count()) }}</b><span>Letters held twice or more</span></div>
    <div class="stat r"><b>{{ number_format($copies) }}</b><span>Extra copies</span></div>
  </div>

  <div class="note">
    <strong>Keep one of each, remove the rest</strong>
    Keep the copy that is furthest along &mdash; the one with the scanned letter attached, or
    the one already confirmed &mdash; and remove the others. Only a proposal can be removed
    here: a confirmed fine has been served on a business and is cancelled from the fine
    itself, with a reason.
  </div>

  @foreach($groups as $key => $rows)
    @php
      $first     = $rows->first();
      $reference = $first->case_reference;
      $confirmed = $rows->whereNotIn('status', [\App\Models\Fine::PROPOSED])->count();
    @endphp

    <section class="dup">
      <div class="dup-head">
        <div>
          <h3 style="margin:0">
            @if($reference)
              Letter {{ $reference }}
            @else
              No letter reference &mdash; {{ $first->inspected_on?->format('j M Y') ?? 'no date' }},
              {{ number_format((float) $first->amount) }} RWF
            @endif
          </h3>
          <div class="dup-sub">
            {{ $first->entity?->owner ?: ($first->entity?->name ?? 'Unknown premises') }}
            @if($first->entity?->upi) &middot; <span class="dup-mono">{{ $first->entity->upi }}</span> @endif
            @if($first->entity?->district) &middot; {{ $first->entity->district }} @endif
          </div>
        </div>
        <div>
          <span class="pill poor">{{ $rows->count() }} copies</span>
          @if($confirmed > 0)
            <span class="pill good">{{ $confirmed }} confirmed</span>
          @endif
        </div>
      </div>

      <div class="tbl-wrap">
        <table>
          <thead>
            <tr>
              <th>Reference</th>
              <th>Where it came from</th>
              <th>Recorded</th>
              <th class="num">Fine</th>
              <th class="num">Paid</th>
              <th>Letter</th>
              <th>Status</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            @foreach($rows as $fine)
              @php $isProposed = $fine->status === \App\Models\Fine::PROPOSED; @endphp
              <tr>
                <td class="dup-mono">{{ $fine->reference ?: ('#' . $fine->id) }}</td>
                <td class="dup-small">
                  @if($fine->import)
                    {{ $fine->import->filename }}
                    <div class="dup-sub">batch {{ $fine->import->id }}</div>
                  @elseif($fine->inspection_id)
                    From an inspection
                  @else
                    Recorded in the platform
                  @endif
                </td>
                <td class="dup-small">{{ $fine->created_at?->format('j M Y') ?? '—' }}</td>
                <td class="num">{{ number_format((float) $fine->amount) }}</td>
                <td class="num">{{ number_format((float) $fine->amount_paid) }}</td>
                <td class="dup-small">
                  @if($fine->hasEvidence())
                    <span class="pill good">Attached</span>
                  @else
                    <span class="pill weak">None</span>
                  @endif
                </td>
                <td>
                  @switch($fine->status)
                    @case(\App\Models\Fine::PROPOSED)  <span class="pill weak">Proposed</span> @break
                    @case(\App\Models\Fine::CONFIRMED) <span class="pill good">Confirmed</span> @break
                    @case(\App\Models\Fine::PART_PAID) <span class="pill weak">Part paid</span> @break
                    @case(\App\Models\Fine::PAID)      <span class="pill good">Paid</span> @break
                    @default
                      <span class="pill na">{{ ucfirst(str_replace('_', ' ', $fine->status)) }}</span>
                  @endswitch
                </td>
                <td class="num" style="white-space:nowrap">
                  @if($isProposed && $fine->import)
                    <a class="btn btn-ghost btn-sm"
                       href="{{ route('fine.import.show', [$fine->import, 'status' => 'all',
                                     'q' => $fine->case_reference ?: $fine->entity?->upi]) }}">
                      Review
                    </a>
                    @can('fine.confirm')
                      <form method="post" action="{{ route('fine.import.fine.destroy', $fine) }}"
                            style="display:inline"
                            onsubmit="return confirm('Remove this copy? The other {{ $rows->count() - 1 }} stay.')">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-sm dup-remove">Remove copy</button>
                      </form>
                    @endcan
                  @else
                    <a class="btn btn-ghost btn-sm" href="{{ route('fine.show', $fine) }}">Open</a>
                  @endif
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </section>
  @endforeach

@endif

<footer>City of Kigali &mdash; IDMS (Inspection Data Management System) &middot; Fine register</footer>

@endsection

@push('styles')
<style>
  .dup{border-left:3px solid var(--warning)}
  .dup-head{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;
            flex-wrap:wrap;margin-bottom:14px}
  .dup-sub{font-size:12px;color:var(--muted);margin-top:4px}
  .dup-mono{font-family:Consolas,monospace;font-size:11.5px}
  .dup-small{font-size:12.5px}
  .dup-remove{background:var(--danger);color:#fff}
  .dup-remove:hover{background:#C62828}
</style>
@endpush
