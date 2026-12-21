{{--
  One file the owner attached, as an officer sees it.

  A link and nothing more. No thumbnail, no preview, no <img>: owner
  evidence is served as an attachment with X-Content-Type-Options nosniff
  and has no inline case at all - see OwnerEvidenceController - so there
  is nothing a page could render. A photograph from outside the building,
  displayed on a City domain, is exactly the risk that rule exists for.

  The digest is shown because it is the answer to "is this the file we
  were sent" two years from now, in front of somebody who trusts neither
  side. Opening a file is recorded against the invitation.
--}}
<div style="display:flex;gap:12px;align-items:center;justify-content:space-between;
            padding:10px 14px;border:1px solid var(--line);border-radius:7px;
            margin-bottom:8px;flex-wrap:wrap">

  <div style="min-width:0;flex:1 1 240px">
    <a href="{{ $file->officerUrl() }}" style="font-weight:600;word-break:break-all">
      {{ $file->original_name ?: 'attachment' }}
    </a>
    <div class="desc" style="margin:2px 0 0;font-size:12px">
      {{ $file->isImage() ? 'Photograph' : 'Document' }} &middot;
      {{ $file->sizeLabel() }} &middot;
      {{ $file->created_at->timezone(\App\Support\Kigali::ZONE)->format('j M Y, H:i') }}
      @if($file->scan_verdict)
        &middot; {{ $file->scan_verdict }}
      @endif
    </div>
    <div class="desc mono" style="margin:2px 0 0;font-size:11px;word-break:break-all;
                                  font-family:ui-monospace,Consolas,monospace">
      SHA-256 {{ $file->sha256 }}
    </div>
  </div>

  <a href="{{ $file->officerUrl() }}" class="btn btn-ghost btn-sm">Open</a>
</div>
