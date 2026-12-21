<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\LetterRender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Convert an imported letter for the screen, away from the screen.
 *
 * LetterRender hands its file to LibreOffice, which on the machines this
 * was measured on takes ten to twenty-five seconds to start - overwhelmingly
 * the start, not the conversion, so reusing its profile barely helps. That
 * is not a wait to put a reviewer through while a page loads, and it is not
 * a wait a request should be holding a worker open for either.
 *
 * So the conversion is queued: on import, and again from any screen that
 * finds no rendering for a letter that should have one. The screen falls
 * back to the paragraph text it has always shown and picks the rendering up
 * on the next view.
 *
 * The letter is carried by id rather than as a model, so a letter whose
 * file has since been replaced or given up is read fresh here and not
 * rendered from a copy taken when the job was queued.
 */
class RenderImportedLetter implements ShouldQueue
{
    use Queueable;

    /**
     * Twice, then leave it. A letter that cannot be converted is not a
     * letter that is lost: the screen still shows its paragraph text, and
     * the file itself is always downloadable.
     */
    public int $tries = 2;

    /**
     * Longer than LetterRender's own 90-second cap, so the converter is the
     * thing that gives up and the reason reaches the log, rather than the
     * worker killing it first and reporting only that the job timed out.
     */
    public int $timeout = 120;

    public function __construct(public int $letterId)
    {
    }

    public function handle(): void
    {
        $letter = Document::find($this->letterId);

        if ($letter === null) {
            return;
        }

        LetterRender::make($letter);
    }
}
