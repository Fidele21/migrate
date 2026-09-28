@extends('layouts.app')
@section('title', 'Premises to be Removed')

@section('content')

<div class="page-head">
  <div>
    <div class="crumb">Fines</div>
    <h2>Premises to be Removed</h2>
    <p>Every enforcement record whose remedy is demolition rather than payment. Most carry no
       fine at all — the building itself is the finding.</p>
  </div>
  <div class="head-actions">
    <a href="{{ route('fine.index') }}" class="btn btn-ghost">Fines</a>
    <a href="{{ route('fine.import.index') }}" class="btn btn-ghost">Load a register</a>
  </div>
</div>

@if($fines->isEmpty())
  <div class="empty" style="padding:40px">
    <b>Nothing on this list</b>
    <span>No record yet orders a premises removed.</span>
  </div>
@else
  <div class="stats">
    <div class="stat r"><b>{{ number_format($fines->total()) }}</b><span>Premises</span></div>
  </div>

  <section>
    <h3>Ordered removed</h3>
    <div class="desc">Drawn from the recorded action, not from a search of free text, so this
      list is exact.</div>

    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th>Premises</th><th>Owner</th><th>UPI</th><th>District</th>
            <th>Category</th><th>Letter</th><th class="num">Fine</th><th>Inspected</th>
          </tr>
        </thead>
        <tbody>
          @foreach($fines as $fine)
            <tr>
              <td><strong>{{ $fine->entity?->name ?? '—' }}</strong></td>
              <td style="font-size:12.5px">{{ $fine->entity?->owner ?? '—' }}</td>
              <td style="font-size:12px;font-family:Consolas,monospace">{{ $fine->entity?->upi ?? '—' }}</td>
              <td style="font-size:12.5px">{{ $fine->entity?->district ?? '—' }}</td>
              <td style="font-size:12.5px">{{ $fine->inspection?->building_category ?? '—' }}</td>
              <td style="font-size:12px;font-family:Consolas,monospace">{{ $fine->case_reference ?? '—' }}</td>
              <td class="num">
                @if((float) $fine->amount > 0)
                  {{ number_format((float) $fine->amount) }}
                @else
                  <span class="pill na">None</span>
                @endif
              </td>
              <td style="font-size:12.5px">
                {{ $fine->inspection?->inspection_date?->format('j M Y') ?? '—' }}
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>

    <div style="margin-top:18px">{{ $fines->links() }}</div>
  </section>
@endif

<footer>City of Kigali &mdash; Digital Inspection Platform &middot; Premises to be removed</footer>

@endsection
