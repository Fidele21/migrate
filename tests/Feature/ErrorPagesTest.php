<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * What an officer sees when something goes wrong.
 *
 * Laravel's own page says "Server Error" on a white background - or, with
 * debug left on, prints the stack trace, the environment and the database
 * credentials to whoever is looking. The first tells an inspector nothing
 * they can act on; the second tells a stranger a great deal they should not
 * have.
 *
 * The rule these tests hold: a message written for the officer is shown, and
 * anything that is the inside of the application talking is not.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    /** Render an error view as the handler would, with debug off. */
    private function render(int $status, string $message = ''): string
    {
        return view("errors.{$status}", [
            'exception' => new HttpException($status, $message),
        ])->render();
    }

    public function test_every_status_has_a_page(): void
    {
        foreach ([401, 403, 404, 405, 419, 422, 429, 500, 503] as $status) {
            $html = $this->render($status);

            $this->assertStringContainsString('City of Kigali', $html);
            $this->assertStringContainsString((string) $status, $html);
        }
    }

    public function test_a_page_says_what_to_do_next(): void
    {
        $html = $this->render(403);

        $this->assertStringContainsString('ask the Inspection Unit', $html);
        $this->assertStringContainsString('Go to the dashboard', $html);
    }

    /**
     * A message written for the officer is shown.
     *
     * These are the most useful words on the page - they name the actual
     * rule that stopped them, which no generic wording can.
     */
    public function test_a_message_meant_for_the_officer_is_shown(): void
    {
        $html = $this->render(422,
            'The Director signs last. Still to sign: NDAYISENGA Jean Bosco.');

        $this->assertStringContainsString('The Director signs last', $html);
        $this->assertStringContainsString('NDAYISENGA Jean Bosco', $html);
    }

    /* ==============================================================
       What must never reach the screen
       ============================================================== */

    /**
     * @dataProvider internalMessages
     */
    public function test_the_inside_of_the_application_is_not_shown(string $internal): void
    {
        $html = $this->render(500, $internal);

        $this->assertStringNotContainsString($internal, $html,
            'An internal message reached the page: ' . $internal);

        /* And the officer still gets something to act on. */
        $this->assertStringContainsString('went wrong at our end', $html);
    }

    public static function internalMessages(): array
    {
        return [
            'a SQL error' => [
                'SQLSTATE[23000]: Integrity constraint violation: 1048 Column cannot be null',
            ],
            'a missing method' => [
                'Call to a member function format() on null',
            ],
            'a class path' => [
                'Target class [App\Services\Nothing] does not exist.',
            ],
            'an undefined variable' => [
                'Undefined variable $inspection',
            ],
            'a static call' => [
                'App\Models\Document::computeHash(): Argument #1 must be of type string',
            ],
        ];
    }

    /** A very long message is somebody's stack trace, not a sentence. */
    public function test_an_overlong_message_is_replaced(): void
    {
        $html = $this->render(500, str_repeat('deep internal detail ', 40));

        $this->assertStringNotContainsString('deep internal detail', $html);
        $this->assertStringContainsString('went wrong at our end', $html);
    }

    /** No message at all still produces a page that reads properly. */
    public function test_an_empty_message_falls_back(): void
    {
        $html = $this->render(404);

        $this->assertStringContainsString('That page does not exist', $html);
        $this->assertStringContainsString('Check the link', $html);
    }

    /* ==============================================================
       Through the application
       ============================================================== */

    public function test_an_unknown_address_is_handled(): void
    {
        $this->get('/no-such-page-exists')->assertNotFound();
    }
}
