<?php

namespace App\Services;

use App\Models\OwnerEvidence;
use App\Models\OwnerInvitation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Taking a file from a premises owner.
 *
 * This is the one place on the platform where a file arrives from outside
 * the building, from somebody with no account, over an invitation link
 * that may have been forwarded to anyone. Every other upload here comes
 * from a signed-in officer. So the checks are not the usual
 * `mimes:jpg,pdf` and a size limit; four questions are asked, and a file
 * has to pass all four.
 *
 *   THE NAME. The extension has to be on the allowlist in
 *   config/owner_portal.php, and the stored filename is never the one the
 *   owner sent. The original is kept in a column, for display and for the
 *   officer who wants to know what the business called it, and the bytes
 *   go to a name this application generated. A filename is attacker-
 *   controlled text: it has been a path, it has been a shell argument, it
 *   has been HTML, and it should never be a path on our disk.
 *
 *   THE DECLARED TYPE. The browser's Content-Type, checked against the
 *   same allowlist. Worth nothing on its own - the client says it - but a
 *   mismatch against the extension is a signal in its own right.
 *
 *   THE ACTUAL CONTENT. finfo over the bytes on disk, and for an image, a
 *   decode. A file is a JPEG when it decodes as a JPEG, not when it is
 *   called one. This is the check that catches the uploads the first two
 *   are for show against.
 *
 *   THE SIZE, before anything else touches it, because a decode is the
 *   expensive step and a refusal should not cost more than an acceptance.
 *
 * And then, for images, the bytes are not kept as they arrived: PhotoStore
 * re-encodes them, which is the same compression every inspection
 * photograph gets and incidentally the strongest thing here. A polyglot
 * file - a valid image with a payload after the image data, or in a
 * comment segment, or in EXIF - does not survive being decoded to pixels
 * and written out again. What is stored is a new JPEG of the same
 * picture, carrying none of the original's structure.
 *
 * A PDF cannot be re-encoded that way and is stored as it arrived, after
 * its content is confirmed. That is a deliberate, stated limit: a PDF is
 * accepted because owners answer with service contracts and laboratory
 * results, and it is never served inline - see OwnerEvidenceController,
 * which sends every document as an attachment with a nosniff header, so a
 * malformed one is the reader's PDF viewer's problem and never the
 * browser's scripting context on a City domain.
 */
class OwnerEvidenceStore
{
    public function __construct(private PhotoStore $photos)
    {
    }

    /** Where an invitation's files live. One directory per invitation. */
    public const DIRECTORY = 'owner-evidence';

    /** Written to the private disk. There is no public path to any of this. */
    public const DISK = 'local';

    /**
     * Accept one file, or refuse it with a reason the owner can act on.
     *
     * @throws RuntimeException  with a message written to be shown
     */
    public function store(
        OwnerInvitation $invitation,
        UploadedFile $file,
        ?string $caption = null,
    ): OwnerEvidence {
        /* An upload that failed in transit - a truncated POST, a
           temporary directory that filled - arrives looking like a file
           and is not one. Asked first, because everything below assumes
           there are bytes to read. */
        if (! $file->isValid()) {
            throw new RuntimeException(
                'That file did not finish uploading. Please try it again.'
            );
        }

        $this->refuseIfTooLarge($file);
        $this->refuseIfTooMany($invitation);

        $kind = $this->kindOf($file);

        /* Which finding the file belongs to is not decided here. The
           controller attaches it once the file is accepted, because a
           refused upload must not have created a row to hang it off -
           see OwnerEvidenceController::attachToFinding(). */
        return $kind === 'image'
            ? $this->storeImage($invitation, $file, $caption)
            : $this->storeDocument($invitation, $file, $caption);
    }

    /* ==============================================================
       The four questions
       ============================================================== */

    private function refuseIfTooLarge(UploadedFile $file): void
    {
        $maxKb = (int) config('owner_portal.uploads.max_file_kb', 8192);

        if ($file->getSize() > $maxKb * 1024) {
            throw new RuntimeException(
                'That file is larger than ' . round($maxKb / 1024, 1) . ' MB. '
                . 'Photographs taken on a phone are usually well under that; '
                . 'if it is a scan, try scanning it at a lower resolution.'
            );
        }
    }

    private function refuseIfTooMany(OwnerInvitation $invitation): void
    {
        $max = (int) config('owner_portal.uploads.max_files', 10);

        if ($invitation->evidence()->count() >= $max) {
            throw new RuntimeException(
                'You have already attached ' . $max . ' files, which is the most this '
                . 'form accepts. Remove one you no longer need before adding another.'
            );
        }
    }

    /**
     * Is this an image, a document, or something we will not take?
     *
     * The extension, the declared type and the bytes all have to agree on
     * the same answer. Where they do not, the file is refused rather than
     * resolved in anybody's favour: a disagreement about what a file is,
     * is the thing being guarded against.
     */
    private function kindOf(UploadedFile $file): string
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $declared  = strtolower((string) $file->getClientMimeType());

        /* The real type, read from the bytes by finfo rather than from
           anything the client said. getMimeType() is Symfony's guesser,
           which uses finfo where the extension is available. */
        $actual = strtolower((string) $file->getMimeType());

        foreach (['image', 'document'] as $kind) {
            $allowed = config('owner_portal.uploads.' . $kind . 's', []);

            $extensionFits = in_array($extension, $allowed['extensions'] ?? [], true);
            $actualFits    = in_array($actual, $allowed['mimes'] ?? [], true);

            /* The declared type is allowed to be missing or vague - some
               clients send application/octet-stream for everything - but
               where it is specific it must not contradict the content. */
            $declaredFits = $declared === ''
                || $declared === 'application/octet-stream'
                || in_array($declared, $allowed['mimes'] ?? [], true);

            if ($extensionFits && $actualFits && $declaredFits) {
                return $kind;
            }

            /* The extension says one thing and the bytes say another.
               Named separately from the general refusal because it is
               worth telling an honest owner that their file is mislabelled
               - a .jpg that is really a HEIC photograph from an iPhone is
               the overwhelmingly common case, and the advice is useful. */
            if ($extensionFits && ! $actualFits) {
                throw new RuntimeException(
                    'That file is named "' . $extension . '" but its contents are not. '
                    . 'If it came off an iPhone, open it and save or export it as a JPEG, '
                    . 'then attach that.'
                );
            }
        }

        throw new RuntimeException($this->allowedTypesMessage());
    }

    private function allowedTypesMessage(): string
    {
        $images    = implode(', ', config('owner_portal.uploads.images.extensions', []));
        $documents = implode(', ', config('owner_portal.uploads.documents.extensions', []));

        return 'This form accepts photographs (' . $images . ') and documents ('
             . $documents . '). Nothing else can be attached. If you have a file of '
             . 'another kind, convert it or photograph it.';
    }

    /* ==============================================================
       Keeping it
       ============================================================== */

    /**
     * An image, re-encoded.
     *
     * PhotoStore does the work, which means owner evidence is compressed
     * and oriented exactly as an inspector's own photographs are - an
     * owner's phone produces the same twelve-megabyte portrait shots an
     * inspector's does, and a report that shows one of each should not
     * show one of them on its side.
     *
     * Where PhotoStore cannot re-encode - no GD, or an image too large to
     * decode within the memory limit - it keeps the original and says so.
     * For an inspector's own photograph that is the right trade: an
     * uncompressed photograph is worth more than no photograph. Here it is
     * not, because re-encoding is also the sanitising step, so a file that
     * could not be re-encoded is refused.
     */
    private function storeImage(
        OwnerInvitation $invitation,
        UploadedFile $file,
        ?string $caption,
    ): OwnerEvidence {
        /* The decode, before anything is written. getimagesize() returning
           dimensions is a weaker statement than a full decode but it is
           cheap, and PhotoStore does the full one immediately after. */
        $dimensions = @getimagesize($file->getRealPath());

        if ($dimensions === false || ($dimensions[0] ?? 0) < 1) {
            throw new RuntimeException(
                'That photograph could not be read. It may have been damaged in transit - '
                . 'please try attaching it again.'
            );
        }

        $stored = $this->photos->store($file, $this->directory($invitation));

        if (! $stored['compressed']) {
            /* Written, then removed: PhotoStore has already put the
               original on disk by the time it reports it could not
               re-encode, and an unsanitised file must not be left there. */
            Storage::disk(self::DISK)->delete($stored['path']);

            throw new RuntimeException(
                'That photograph could not be processed on our side. Please try a '
                . 'smaller version of it, or attach a different photograph.'
            );
        }

        return $this->record($invitation, [
            'path'          => $stored['path'],
            'original_name' => $this->safeName($file),
            'mime'          => 'image/jpeg',
            'size_bytes'    => $stored['bytes'],
            'sha256'        => hash_file('sha256', Storage::disk(self::DISK)->path($stored['path'])),
            'scan_verdict'  => 'image decoded and re-encoded as JPEG',
            'caption'       => $caption,
        ]);
    }

    /**
     * A document, kept as it arrived.
     *
     * The header is checked rather than trusted to finfo alone. finfo
     * calls a file a PDF on the strength of its first bytes, which is
     * exactly what is being asserted here, so this is belt and braces -
     * but the braces cost one read of five bytes and the belt is a
     * library's heuristic table.
     */
    private function storeDocument(
        OwnerInvitation $invitation,
        UploadedFile $file,
        ?string $caption,
    ): OwnerEvidence {
        $handle = @fopen($file->getRealPath(), 'rb');
        $header = $handle ? (string) fread($handle, 5) : '';

        if ($handle) {
            fclose($handle);
        }

        if ($header !== '%PDF-') {
            throw new RuntimeException(
                'That document is not a PDF, whatever it is named. Please attach a PDF.'
            );
        }

        /* A generated name on a generated path. Nothing the owner sent
           contributes to where this file goes. */
        $path = $this->directory($invitation) . '/' . bin2hex(random_bytes(16)) . '.pdf';

        Storage::disk(self::DISK)->put($path, $file->get());

        return $this->record($invitation, [
            'path'          => $path,
            'original_name' => $this->safeName($file),
            'mime'          => 'application/pdf',
            'size_bytes'    => (int) $file->getSize(),
            'sha256'        => hash_file('sha256', $file->getRealPath()),
            'scan_verdict'  => 'PDF header confirmed; stored unmodified, served as an attachment',
            'caption'       => $caption,
        ]);
    }

    private function record(OwnerInvitation $invitation, array $attributes): OwnerEvidence
    {
        return OwnerEvidence::create($attributes + [
            'owner_invitation_id' => $invitation->id,
            'disk'                => self::DISK,
        ]);
    }

    /** One directory per invitation, named by its id and nothing else. */
    private function directory(OwnerInvitation $invitation): string
    {
        return self::DIRECTORY . '/' . $invitation->id;
    }

    /**
     * The owner's own filename, made safe to store and to display.
     *
     * Kept because an officer reading "service-contract-2026.pdf" learns
     * something that "a1f3...c9.pdf" does not tell them. Reduced to its
     * basename, stripped of anything that is not plainly a filename
     * character, and cut to the column - it is text from outside, it is
     * rendered on an officer's screen, and Blade escaping should not be
     * the only thing standing between those two facts.
     */
    private function safeName(UploadedFile $file): string
    {
        $name = basename((string) $file->getClientOriginalName());
        $name = preg_replace('/[^\w .()\-]+/u', '', $name) ?: 'attachment';

        return mb_substr(trim($name), 0, 200);
    }
}
