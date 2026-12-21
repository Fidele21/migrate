{{--
  The officer's decision on one of the owner's answers, or the form to
  make one.

  Pulled out of owner/review.blade.php because it now appears twice - once
  per checklist requirement and once per fault - and those two had started
  to drift apart in the first version of the screen.

  Nothing is offered where there is nothing to decide. An answer the owner
  never gave is not a judgement an officer owes: a seventy-item checklist
  would otherwise present seventy decision forms, which is how a reviewer
  learns to press Accept without reading.
--}}
@if(! $response || ($response->status === null && $response->compliance === null))

  <span class="desc" style="margin:0">&mdash;</span>

@elseif($response->isDecided())

  <span class="pill {{ $response->decisionTone() === 'good' ? 'good'
                      : ($response->decisionTone() === 'fair' ? 'fair' : 'weak') }}">
    {{ $response->decisionLabel() }}
  </span>
  @if($response->decision_note)
    <div class="desc" style="margin:4px 0 0;font-size:12.5px">{{ $response->decision_note }}</div>
  @endif
  <div class="desc" style="margin:3px 0 0;font-size:11.5px">
    {{ $response->decidedBy?->name }},
    {{ $response->decided_at->timezone(\App\Support\Kigali::ZONE)->format('j M Y') }}
  </div>

@elseif($invitation->isSubmitted())

  <form method="POST"
        action="{{ route('owner.response.decide', [$invitation->id, $response->id]) }}">
    @csrf
    <input type="text" name="note" maxlength="2000"
           placeholder="Why — required to reject or query"
           style="width:100%;min-width:150px;padding:6px 9px;border:1px solid var(--line);
                  border-radius:5px;font:inherit;font-size:12.5px;margin-bottom:6px">
    <div style="display:flex;gap:5px;flex-wrap:wrap">
      <button type="submit" name="decision" value="accepted" class="btn btn-success btn-sm">Accept</button>
      <button type="submit" name="decision" value="rejected" class="btn btn-secondary btn-sm">Reject</button>
      <button type="submit" name="decision" value="clarify" class="btn btn-ghost btn-sm">Query</button>
    </div>
  </form>

@else

  <span class="desc" style="margin:0">Draft</span>

@endif
