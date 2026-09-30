<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Every Blade template compiles, and no directive is glued to a word.
 *
 * This exists because one mistake has now shipped three times: a directive
 * written immediately after a character, as in `Yes@if($x)` or
 * `certificate@endif`. Blade does not recognise it as a directive, leaves it
 * in the output as literal text, and compiles the matching `@endif` on its
 * own - so the template dies with "unexpected token endif" the first time
 * somebody opens that page, which for the report meant at the moment an
 * officer tried to read what they were about to sign.
 *
 * Compiling every template catches the unbalanced ones. Scanning for the glue
 * catches the ones that would compile but print `@if(...)` on the page.
 */
class BladeTemplatesCompileTest extends TestCase
{
    /** Directives whose misuse breaks compilation or leaks into the output. */
    private const DIRECTIVES = [
        'if', 'else', 'elseif', 'endif', 'unless', 'endunless',
        'foreach', 'endforeach', 'forelse', 'empty', 'endforelse',
        'for', 'endfor', 'while', 'endwhile',
        'php', 'endphp', 'switch', 'case', 'break', 'endswitch',
        'isset', 'endisset', 'can', 'endcan', 'canany', 'endcanany',
        'section', 'endsection', 'push', 'endpush',
    ];

    /** @return array<int, string> every Blade template in the application */
    private function templates(): array
    {
        $found = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views'))
        );

        foreach ($files as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $found[] = $file->getPathname();
            }
        }

        sort($found);

        return $found;
    }

    public function test_there_are_templates_to_check(): void
    {
        $this->assertGreaterThan(20, count($this->templates()),
            'The template sweep found almost nothing, so it is not looking where it should.');
    }

    public function test_every_template_compiles(): void
    {
        $broken = [];

        foreach ($this->templates() as $path) {
            $php = Blade::compileString((string) file_get_contents($path));

            if (! is_array(@token_get_all($php, TOKEN_PARSE))) {
                $broken[] = str_replace(resource_path('views') . DIRECTORY_SEPARATOR, '', $path);
            }
        }

        $this->assertSame([], $broken,
            "These templates do not compile:\n  " . implode("\n  ", $broken));
    }

    /**
     * A directive must not follow a word character.
     *
     * Blade matches directives with a \B before the @, so the position must
     * not be a word boundary: `>@endif`, `}}@endif` and `"@endif` are all
     * fine, and only a letter, digit or underscore immediately before the @
     * breaks it. `Yes@if($x)` leaves the directive in the page as literal
     * text while its `@endif` compiles alone, and the template then dies with
     * "unexpected token endif" the first time somebody opens the page.
     *
     * A single space before the directive is the whole fix.
     */
    public function test_no_directive_is_glued_to_a_word(): void
    {
        $pattern = '/\w@(' . implode('|', self::DIRECTIVES) . ')\b/';

        $offences = [];

        foreach ($this->templates() as $path) {
            $lines = preg_split('/\r?\n/', (string) file_get_contents($path)) ?: [];

            foreach ($lines as $number => $line) {
                /* An email address is not a directive, and neither is the
                   escaped @@if that Blade prints literally on purpose. */
                if (str_contains($line, '@@')) {
                    continue;
                }

                if (preg_match($pattern, $line)) {
                    $offences[] = str_replace(resource_path('views') . DIRECTORY_SEPARATOR, '', $path)
                                . ':' . ($number + 1) . '  ' . trim($line);
                }
            }
        }

        $this->assertSame([], $offences,
            "A Blade directive is glued to the character before it, so it will not compile as a "
            . "directive:\n  " . implode("\n  ", $offences));
    }
}
