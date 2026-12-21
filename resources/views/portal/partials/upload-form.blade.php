{{--
  One attachment, posted on its own.

  A form of its own rather than a file input inside the response form, so
  that attaching a photograph does not re-post everything the owner has
  typed over a field connection - and does not lose it if that post fails.

  `responseKey` is the finding this file belongs to, in the same
  "answer:41" form the response fields use, or null for the response as a
  whole. It is a key and never a database id: the server resolves it
  against this invitation's own rows, so a key naming anything else simply
  resolves to nothing.
--}}
<form method="POST" action="{{ route('owner.portal.evidence', ['token' => $token]) }}"
      enctype="multipart/form-data"
      style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
  @csrf

  @if($responseKey)
    <input type="hidden" name="response_key" value="{{ $responseKey }}">
  @endif

  <div style="flex:1 1 220px;min-width:0">
    <label style="margin-bottom:4px">{{ $label }}</label>
    {{-- accept is a convenience for the file picker and nothing more. The
         real check reads the bytes - see OwnerEvidenceStore - because
         accept is a hint to a dialog that any client may ignore. --}}
    <input type="file" name="file" required
           accept="{{ collect(config('owner_portal.uploads.images.mimes'))
                        ->merge(config('owner_portal.uploads.documents.mimes'))
                        ->implode(',') }}"
           style="font-size:13.5px;padding:8px">
  </div>

  <button type="submit" class="btn sm">Attach</button>
</form>
