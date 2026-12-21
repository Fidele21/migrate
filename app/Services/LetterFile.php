<?php

namespace App\Services;

use App\Http\Controllers\LetterTemplateController;
use App\Models\Document;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The letter as a file that is kept.
 *
 * Until now a letter was data and the file was a by-product: built on
 * every download from the body and the facts, served, and deleted. That is
 * fine for printing and no use for anything else. There was nothing on
 * disk to open, nothing to edit in place, and no way at all to accept a
 * letter the unit had already written in Word - which the unit does, for
 * the cases the approved forms do not cover.
 *
 * So the file is held, under storage/app/private/letters/{id}/, and it is
 * the thing that downloads. It comes into being one of three ways:
 *
 *   TEMPLATE  the approved .docx for this inspection type and letter type,
 *             filled with this letter's body and facts
 *
 *   RENDERED  written out by the platform from the clauses in
 *             config/letters.php, for an inspection type that has no
 *             approved form yet
 *
 *   IMPORTED  a file the officer supplied, which is the letter as it
 *             stands
 *
 * The first two are derived. They are rebuilt whenever the letter changes
 * or the approved form behind them is replaced, so a held file can never
 * be a stale copy of a letter that has since been edited - which is the
 * one bug this whole arrangement would otherwise introduce. The third is
 * derived from nothing, which is the point of it, and is never rebuilt.
 *
 * Nothing here writes to storage/app/templates/. The approved forms are
 * read, never written: they are the record of what the unit approved.
 */
final class LetterFile
{
    /** Filled from the approved .docx for this inspection and letter type. */
    public const TEMPLATE = 'template';

    /** Written out from the clauses, where no approved form exists. */
    public const RENDERED = 'rendered';

    /** Supplied by the officer. The letter as it stands. */
    public const IMPORTED = 'imported';

    /** Under the local disk, whose root is storage/app/private. */
    public const DIR = 'letters';

    /** What an import may arrive as. */
    public const ACCEPTS = ['docx', 'doc'];

    /* ==============================================================
       Which of the three this letter is
       ============================================================== */

    /**
     * How this letter's file should be made, as things stand.
     *
     * An import is a decision already taken and is not revisited: a letter
     * the officer supplied does not quietly revert to the approved form
     * because one has since been provided. The other two follow from
     * whether an approved form exists, so a letter rendered from the
     * clauses today moves onto City stationery the day the unit supplies
     * the file - which is the behaviour the platform already had, kept.
     */
    public static function originFor(Document $letter): string
    {
        if ($letter->letter_origin === self::IMPORTED) {
            return self::IMPORTED;
        }

        return LetterTemplates::hasFor($letter) ? self::TEMPLATE : self::RENDERED;
    }

    public static function isImported(Document $letter): bool
    {
        return $letter->letter_origin === self::IMPORTED;
    }

    /* ==============================================================
       The file
       ============================================================== */

    /** The held file, or null if there is nothing on disk. */
    public static function path(Document $letter): ?string
    {
        if (blank($letter->letter_file_path)) {
            return null;
        }

        $path = Storage::disk('local')->path($letter->letter_file_path);

        return is_file($path) ? $path : null;
    }

    /**
     * Must the file be made again before it is served?
     *
     * An imported letter never must: it is not derived from anything. A
     * derived one must whenever anything it derives from has changed -
     * the wording, a fact, the signatory, who is copied, or the approved
     * form itself, which an administrator may replace at any time.
     *
     * Asked of the content rather than of the clock. Comparing the file's
     * write time against the letter's updated_at looks like the obvious
     * way to do this and is wrong twice over: an edit landing in the same
     * second as the last write would not be noticed, and widening the
     * comparison to catch it would rebuild the file on every download for
     * ever after. A digest of what the file is made from has neither
     * problem, and it also catches a replaced approved form, which no
     * timestamp on the letter ever could.
     */
    public static function isStale(Document $letter): bool
    {
        if (self::isImported($letter)) {
            return false;
        }

        if (self::path($letter) === null) {
            return true;
        }

        if (self::originFor($letter) !== $letter->letter_origin) {
            return true;
        }

        return self::digestOf(self::prepare($letter)) !== $letter->letter_source_hash;
    }

    /**
     * Everything the file is made from, in one digest.
     *
     * The whole assembly, because the whole assembly is what goes into the
     * file: the paragraphs, the reference, the addressee, the subject, the
     * signatory, the distribution list and the annex. Naming the parts
     * individually would mean forgetting one eventually, and a forgotten
     * part is a letter that prints the old wording after an edit.
     *
     * The approved form's own digest goes in with it, so replacing the
     * form invalidates every letter not yet issued that was filled from
     * it.
     */
    private static function digestOf(Document $letter): string
    {
        $template = LetterTemplates::pathForLetter($letter);

        return hash('sha256', implode('|', [
            $template === null ? '' : md5_file($template),
            json_encode(self::wordsOf(LetterBody::for($letter))),
        ]));
    }

    /**
     * The assembly reduced to the text in it.
     *
     * The assembly also carries the inspection itself, for the views to
     * read, and an Eloquent model serialises its loaded relations along
     * with its columns. Which relations happen to be loaded differs
     * between one caller and the next - the letter page loads the answers,
     * this service does not - so digesting the assembly whole would make
     * every letter look permanently stale and rewrite its file on every
     * single download.
     *
     * What goes into the file is text, so text is what is digested. Dates
     * are kept, in a fixed format; everything else that is not a scalar is
     * dropped, including the models, whose words have already reached this
     * through the assembled fields.
     */
    private static function wordsOf(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => self::wordsOf($v), $value);
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DATE_ATOM);
        }

        return is_scalar($value) || $value === null ? $value : null;
    }

    /**
     * The held file, made or made again if it has to be.
     *
     * The one way anything gets the letter's file. Callers that have to
     * refuse the export for a reason an officer can act on - no approved
     * form, a defining fact missing - have done so before reaching here.
     */
    public static function ensure(Document $letter): string
    {
        self::prepare($letter);

        /* An imported letter is answered first and on its own terms. It is
           never stale, because it derives from nothing - so asking about
           staleness would say "fresh" about a file that is not there, and
           hand the caller a path of null. There is nothing to rebuild it
           from either: the officer has to import it again. */
        if (self::isImported($letter)) {
            $path = self::path($letter);

            if ($path === null) {
                throw new \RuntimeException(
                    'The imported file for this letter is no longer on the '
                    . 'server. Please import it again.'
                );
            }

            return $path;
        }

        if (! self::isStale($letter)) {
            return self::path($letter);
        }

        $origin = self::originFor($letter);

        [$bytes, $extension] = $origin === self::TEMPLATE
            ? self::fromTemplate($letter)
            : self::fromClauses($letter);

        return self::put($letter, $bytes, $extension, [
            'letter_origin'          => $origin,
            'letter_source_template' => LetterTemplates::fileForLetter($letter),
            'letter_source_hash'     => self::digestOf($letter),
        ]);
    }

    /**
     * The relations the assembly reads, loaded once.
     *
     * Both the staleness check and the writing itself assemble the letter,
     * and an assembly over unloaded relations is an assembly of a letter
     * with no premises and no signatures - which would differ from the one
     * that was written and so look permanently stale.
     */
    private static function prepare(Document $letter): Document
    {
        $letter->loadMissing([
            'inspection.entity.upis', 'inspection.answers.item', 'signatures',
        ]);

        return $letter;
    }

    /* ==============================================================
       Making it
       ============================================================== */

    /**
     * The approved form, filled.
     *
     * The form supplies the stationery - the reference block, the address,
     * the subject, the closing, the signature block, who is copied, the
     * annex - and the letter supplies what it says. One assembly, the same
     * one the screen shows and a reviewer approves.
     *
     * @return array{0: string, 1: string}  the bytes, and the extension
     */
    private static function fromTemplate(Document $letter): array
    {
        $body   = LetterBody::for($letter);
        $fields = LetterTemplateController::fields($letter);

        /* The inspector's list is handed over as its lines, for fill() to
           break as Word breaks them. Breaking it here instead would have
           it escaped a second time on the way in, and the letter would
           print the run break as visible text. */
        $paragraphs = array_map(
            fn ($p) => isset($p['list']) ? $p['list'] : (string) $p['text'],
            $body['paragraphs']
        );

        $values = $fields;
        unset($values['recommendations']);

        /* The post signs, and whoever holds it signs for it. The forms
           carry a name typed above the signatory marker, which would
           otherwise print regardless of who had actually signed. */
        $values['signatory']      = $body['signatory']['title'];
        $values['signatory_name'] = $body['signatory']['name'];

        /* And the same facts again under the spellings this form happens
           to use, so a form fills as its author intended rather than
           printing ${inspectiondate} because another form spelled the
           same fact ${insp_date}. */
        $values = LetterText::withAliases($values);

        $tmp = LetterDocx::fill(
            LetterTemplates::pathForLetter($letter),
            $values,
            $paragraphs,
            $fields['recommendations']
        );

        try {
            return [(string) file_get_contents($tmp), 'docx'];
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * The letter written out by the platform, for a type with no form.
     *
     * The same view the download has always served, kept rather than
     * streamed: Word's own HTML, which Word opens as a document and which
     * carries the letterhead and the signature image a .docx assembled
     * here would lose. An officer is never left with nothing because the
     * unit has not supplied a form yet.
     *
     * @return array{0: string, 1: string}
     */
    private static function fromClauses(Document $letter): array
    {
        $html = view('letter.word', [
            'letter' => $letter,
            'body'   => LetterBody::for($letter),
        ])->render();

        return [$html, 'doc'];
    }

    /* ==============================================================
       Importing
       ============================================================== */

    /**
     * Take the officer's own file as the letter.
     *
     * For what the approved forms do not cover. The wording is then the
     * officer's rather than the unit's, so the record says who imported it
     * and why, and the reviewers are shown that before they sign. The
     * import does not shorten the approval chain; it only changes where
     * the wording came from.
     */
    public static function import(
        Document $letter, UploadedFile $file, ?string $reason, ?int $by = null
    ): string {
        self::discardFile($letter);

        $extension = strtolower($file->getClientOriginalExtension() ?: 'docx');

        $path = self::put(
            $letter,
            (string) file_get_contents($file->getRealPath()),
            $extension,
            [
                'letter_origin'          => self::IMPORTED,
                'letter_import_name'     => $file->getClientOriginalName(),
                'letter_import_reason'   => filled($reason) ? trim((string) $reason) : null,
                'letter_imported_by'     => $by ?? auth()->id(),
                'letter_source_template' => null,
                'letter_source_hash'     => null,
            ],
            touch: true
        );

        /* Start converting it for the screen now, rather than when the
           first reviewer opens it: LibreOffice takes the better part of
           half a minute to start, and the officer importing is the one
           person who is not waiting to read it. Through LetterRender, which
           is where the questions of whether there is a converter at all and
           whether one is already queued are answered. */
        LetterRender::queueFor($letter);

        return $path;
    }

    /**
     * Give up the imported file and go back to the letter the platform
     * makes - the approved form where one exists, the clauses otherwise.
     */
    public static function discard(Document $letter): void
    {
        self::discardFile($letter);

        $letter->forceFill([
            'letter_origin'          => null,
            'letter_file_path'       => null,
            'letter_file_hash'       => null,
            'letter_file_at'         => null,
            'letter_source_template' => null,
            'letter_source_hash'     => null,
            'letter_import_name'     => null,
            'letter_import_reason'   => null,
            'letter_imported_by'     => null,
        ])->save();
    }

    /* ==============================================================
       Disk
       ============================================================== */

    /**
     * Write the file and record it against the letter.
     *
     * A derived file is written without touching updated_at: the letter
     * has not changed, only the copy of it on disk, and bumping the
     * timestamp would make the file just written immediately stale again.
     * An import is a change to the letter, so it does touch.
     */
    private static function put(
        Document $letter, string $bytes, string $extension, array $columns, bool $touch = false
    ): string {
        $relative = self::DIR . '/' . $letter->id . '/letter.' . $extension;

        /* A letter that moves between origins changes extension with them -
           a type rendered as .doc gains a .docx the day the unit supplies
           its form - and the file it is leaving behind would otherwise sit
           there for ever, a second letter on disk under the same id. */
        if (filled($letter->letter_file_path) && $letter->letter_file_path !== $relative) {
            Storage::disk('local')->delete($letter->letter_file_path);
        }

        Storage::disk('local')->put($relative, $bytes);

        $columns += [
            'letter_file_path' => $relative,
            'letter_file_hash' => hash('sha256', $bytes),
            'letter_file_at'   => now(),
        ];

        $write = fn () => $letter->forceFill($columns)->save();

        $touch ? $write() : Model::withoutTimestamps($write);

        return Storage::disk('local')->path($relative);
    }

    /** Remove whatever is held, leaving the columns to the caller. */
    private static function discardFile(Document $letter): void
    {
        if (filled($letter->letter_file_path)) {
            Storage::disk('local')->delete($letter->letter_file_path);
        }

        /* And the screen's rendering of it. A rendering is named for the
           digest of the file it was made from, so one left behind is
           already unreachable - this is what stops it sitting on disk for
           the life of the letter. */
        LetterRender::forget($letter);
    }

    /* ==============================================================
       Serving it
       ============================================================== */

    /**
     * An imported letter's own wording, for the screen that approves it.
     *
     * The platform did not write this letter, so it cannot assemble it for
     * display - and showing the clauses instead would put a letter on the
     * screen that is not the letter in the file. That is the exact drift
     * this codebase spent its history removing, and an import would
     * reintroduce it.
     *
     * So the wording is read back out of the file. A .docx can be read. A
     * .doc cannot - it is a binary format, or in the platform's own case
     * Word's HTML - and the caller says so rather than guessing, and sends
     * the reviewer to the file itself.
     *
     * @return array<int, string>|null  null when the file cannot be read
     */
    public static function wording(Document $letter): ?array
    {
        if (! self::isImported($letter)) {
            return null;
        }

        $path = self::path($letter);

        if ($path === null
            || strtolower((string) pathinfo($path, PATHINFO_EXTENSION)) !== 'docx') {
            return null;
        }

        try {
            return LetterDocx::paragraphsOf($path);
        } catch (\Throwable) {
            return null;
        }
    }

    /** The name the officer's browser should save it under. */
    public static function downloadName(Document $letter): string
    {
        $letter->loadMissing('inspection.entity');

        $extension = pathinfo((string) $letter->letter_file_path, PATHINFO_EXTENSION) ?: 'docx';

        /* The registry writes a reference as "435/07.01.14/26" - right
           for a letterhead, fatal in a download filename: Symfony refuses
           any filename carrying a "/" or "\", so a letter once referenced
           could not be downloaded at all. Slugged the same way the
           premises name already was, for the same reason. */
        return 'Ibaruwa-'
            . preg_replace('/[^A-Za-z0-9]+/', '-',
                $letter->inspection?->entity?->name ?: 'letter')
            . '-' . preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($letter->reference_number ?: $letter->id))
            . '.' . $extension;
    }

    /** What to serve it as. Word opens both. */
    public static function mimeFor(Document $letter): string
    {
        return pathinfo((string) $letter->letter_file_path, PATHINFO_EXTENSION) === 'doc'
            ? 'application/msword'
            : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    }
}
