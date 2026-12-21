{{--
  One attached file, as the owner sees it.

  A link and a name, never a thumbnail. The file is served as an
  attachment with nosniff - see OwnerEvidenceController, which has no
  inline case at all - so there is nothing to render in the page, and an
  <img> pointing at it would simply fail. That is the intended trade: a
  page that cannot display a file from outside the building is a page that
  cannot be made to execute one.

  The name shown is the owner's own, stripped to plain filename characters
  when it was stored and escaped again here. Filenames are text from
  outside and Blade's escaping should not be the only thing standing
  between that and an officer's screen.
--}}
<div style="display:flex;gap:10px;align-items:center;justify-content:space-between;
            padding:9px 12px;border:1px solid var(--line);border-radius:7px;
            background:#fcfdfd;margin-bottom:8px;flex-wrap:wrap">

  <div style="min-width:0;flex:1 1 200px">
    <a href="{{ route('owner.portal.evidence.show', ['token' => $token, 'evidence' => $file->id]) }}"
       style="color:var(--blue);font-size:14px;font-weight:600;text-decoration:none;
              word-break:break-all">
      {{ $file->original_name ?: 'attachment' }}
    </a>
    <div class="muted" style="font-size:12.5px">
      {{ $file->isImage() ? 'Photograph' : 'Document' }} &middot; {{ $file->sizeLabel() }}
      &middot; attached
      {{ $file->created_at->timezone(\App\Support\Kigali::ZONE)->format('j M Y, H:i') }}
    </div>
  </div>

  @if($invitation->mayAcceptWork())
    <form method="POST"
          action="{{ route('owner.portal.evidence.remove', ['token' => $token, 'evidence' => $file->id]) }}"
          onsubmit="return confirm('Remove this attachment?')">
      @csrf
      @method('DELETE')
      <button type="submit" class="btn danger sm">Remove</button>
    </form>
  @endif
</div>
