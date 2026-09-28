<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Turns PHP's silent rejection of an oversized upload into a plain sentence.
 *
 * When a request body exceeds post_max_size, PHP discards the whole thing
 * before the application sees it: no files, no fields, and no CSRF token.
 * Laravel then reports a token mismatch, so an inspector whose photographs
 * were too large is told the page expired and loses a completed form
 * looking for a session problem that was never there.
 *
 * Detected by the one thing PHP does leave behind - a content length that
 * exceeds the limit, with nothing parsed out of it.
 */
class ExplainOversizedUpload
{
    /**
     * Hooked to the token mismatch rather than run as middleware.
     *
     * The detection needs a session to send the message back through, and
     * the session starts after any middleware early enough to pre-empt the
     * CSRF check. The mismatch is the symptom anyway, so it is the honest
     * place to intercept: this only speaks up when the token is missing
     * *because* the body was discarded, and otherwise stays silent.
     */
    public static function explains(Request $request): ?string
    {
        $instance = new self();

        if (! $instance->bodyWasDiscarded($request)) {
            return null;
        }

        $limit = $instance->limitInMegabytes();

        return 'Those files were too large to send in one go'
             . ($limit ? ' — this server accepts up to ' . $limit . ' MB at a time' : '')
             . '. Attach fewer photographs and save again.';
    }

    public function handle(Request $request, Closure $next)
    {
        $message = self::explains($request);

        if ($message !== null) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 413);
            }

            return back()->withErrors(['photos' => $message]);
        }

        return $next($request);
    }

    /**
     * Did PHP throw the body away for being too big?
     *
     * A POST that declares a length but parsed to nothing is the signature.
     * The check is deliberately narrow: an ordinary empty POST has no
     * content length to speak of, so it is not mistaken for this.
     */
    private function bodyWasDiscarded(Request $request): bool
    {
        if (! $request->isMethod('POST')) {
            return false;
        }

        $declared = (int) $request->server('CONTENT_LENGTH', 0);
        $limit    = $this->limitInBytes();

        if ($limit <= 0 || $declared <= $limit) {
            return false;
        }

        return empty($_POST) && empty($_FILES);
    }

    private function limitInBytes(): int
    {
        $value = trim((string) ini_get('post_max_size'));

        if ($value === '' || $value === '-1' || $value === '0') {
            return 0;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function limitInMegabytes(): ?int
    {
        $bytes = $this->limitInBytes();

        return $bytes > 0 ? (int) floor($bytes / 1048576) : null;
    }
}
