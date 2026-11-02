@extends('layouts.app')
@section('title', $meta['label'])

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">My work</div>
    <h2>{{ $meta['label'] }}</h2>
    <p>{{ $meta['heading'] }}.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('dashboard') }}" class="btn btn-ghost">Dashboard</a>
    <a href="{{ route('mybox') }}" class="btn btn-ghost">My Box</a>
  </div>
</div>

{{-- The other figures from the dashboard, so an officer who came here to
     clear one pile can move to the next without going back for the menu. --}}
<div class="tabs-sm">
  @foreach(\App\Services\MyWork::SETS as $key => $info)
    <a class="tsm {{ $set === $key ? 'on' : '' }}" href="{{ route('mywork', $key) }}">
      {{ $info['label'] }} ({{ number_format($counts[$key] ?? 0) }})
    </a>
  @endforeach
</div>

<section>
  @if($records->isEmpty())
    <div class="empty" style="padding:36px">
      <b>Nothing here</b>
      <span>{{ $meta['empty'] }}</span>
    </div>
  @elseif($isDocs)
    {{-- Documents: a letter or a report, and what it concerns. --}}
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr><th>Document</th><th>Premises</th><th>Status</th><th>Last moved</th><th></th></tr>
        </thead>
        <tbody>
          @foreach($records as $doc)
            <tr>
              <td>
                <strong>{{ $doc->title ?: ucfirst($doc->type) }}</strong>
                <div class="mw-sub">
                  {{ $doc->reference_number ?: 'No reference yet' }}
                  @if($doc->letter_type) &middot; {{ str_replace('_', ' ', $doc->letter_type) }} @endif
                </div>
              </td>
              <td>
                {{ $doc->inspection?->entity?->name ?? '—' }}
                @if($doc->inspection?->entity?->upi)
                  <div class="mw-sub mw-mono">{{ $doc->inspection->entity->upi }}</div>
                @endif
              </td>
              <td>
                <span class="pill {{ $doc->status === \App\Models\Document::RETURNED ? 'poor' : 'weak' }}">
                  {{ ucfirst(str_replace('_', ' ', $doc->status)) }}
                </span>
              </td>
              <td style="font-size:12.5px">{{ $doc->updated_at?->format('j M Y, H:i') ?? '—' }}</td>
              <td class="num">
                @if($doc->inspection)
                  <a class="btn btn-ghost btn-sm" href="{{ route('inspection.show', $doc->inspection) }}">Open</a>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @else
    {{-- Inspections. --}}
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr><th>Premises</th><th>Location</th><th>Date</th>
              <th class="num">Compliance</th><th></th></tr>
        </thead>
        <tbody>
          @foreach($records as $inspection)
            <tr>
              <td>
                <strong>{{ $inspection->entity?->name ?? 'Unnamed premises' }}</strong>
                @if($inspection->entity?->upi)
                  <div class="mw-sub mw-mono">{{ $inspection->entity->upi }}</div>
                @endif
              </td>
              <td style="font-size:12.5px">
                {{ $inspection->entity?->district ?? '—' }}
                @if($inspection->entity?->sector)
                  <div class="mw-sub">{{ $inspection->entity->sector }}</div>
                @endif
              </td>
              <td style="font-size:12.5px">
                {{ $inspection->inspection_date?->format('j M Y') ?? '—' }}
                @if($set === 'drafts')
                  <div class="mw-sub">started {{ $inspection->created_at?->diffForHumans() }}</div>
                @endif
              </td>
              <td class="num">
                @if($inspection->status === 'completed' && $inspection->compliance !== null)
                  {{ round((float) $inspection->compliance, 1) }}%
                @else
                  —
                @endif
              </td>
              <td class="num">
                <a class="btn btn-ghost btn-sm" href="{{ route('inspection.show', $inspection) }}">
                  {{ $set === 'drafts' ? 'Continue' : 'Open' }}
                </a>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif

  @if($records->hasPages())
    <div style="margin-top:18px">{{ $records->links() }}</div>
  @endif
</section>

<footer>City of Kigali &mdash; IDMS (Inspection Data Management System) &middot; {{ $meta['label'] }}</footer>

@endsection

@push('styles')
<style>
  .mw-sub{font-size:11px;color:var(--tertiary);margin-top:2px}
  .mw-mono{font-family:Consolas,monospace}
  .tabs-sm{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:18px}
  .tsm{padding:7px 13px;border:1px solid var(--border);border-radius:999px;font-size:12.5px;
       color:var(--ink);text-decoration:none;background:var(--white)}
  .tsm:hover{border-color:var(--primary);color:var(--primary)}
  .tsm.on{background:var(--primary);color:#fff;border-color:var(--primary)}
</style>
@endpush
