<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The words a person reads on the frontend's pages say the usual word: "type", never "kind". Every
 * template is compiled as Blade compiles it, so a template's comments fall away, and every class of the
 * frontend but the generated client is read as PHP reads it, so its comments fall away. What is left to
 * read is the text of the pages and every string a page can show. A string that is a name of code (a
 * field, a key, a route's part, such as `kind` or `place.kind`) is not a word a person reads, and nor is
 * a name read after `$`, `->`, `::`, `.` or `[`, or a query's name before `=`.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class WordsTest extends TestCase
{
    /** The word a person never reads, and its plural, on its own and in any case. */
    private const string KIND = '/(?<![$\w.\[:\/-])(?<!->)kinds?(?![\w\](=-])/i';

    /** A string that is a name of code: one word or dotted path, starting with a small letter. */
    private const string CODE_NAME = '/^[a-z][A-Za-z0-9_.\[\]]*$/';

    public function test_no_page_draws_the_word_kind_where_type_is_meant(): void
    {
        $found = [];
        foreach ($this->files() as $path => $php) {
            foreach ($this->readable($php) as [$line, $text]) {
                if (preg_match(self::KIND, $text) === 1) {
                    $found[] = $path.':'.$line.': '.trim($text);
                }
            }
        }

        $this->assertSame([], $found, 'Each of these draws the word kind, where a person reads type.');
    }

    public function test_the_check_finds_the_word_where_a_page_draws_it_and_passes_the_names_of_code(): void
    {
        $blade = $this->app->make(BladeCompiler::class);
        $drawn = $this->drawn($blade->compileString(<<<'BLADE'
            <legend>Kind</legend>
            @php($heading = 'Record kind')
            <x-table :headings="['Name', 'Kinds of task']" />
            BLADE));
        $code = $this->drawn($blade->compileString(<<<'BLADE'
            {{-- The kind of hardware. --}}
            <input name="kind" value="{{ $piece->kind }}" data-mh-shown-when="place[kind]:room" data-testid="hardwareKind">
            <a href="?kind=reader">Readers</a>
            @php($chosen = old('place.kind', HardwareWords::kind($kind) ?? SessionInput::KIND))
            BLADE));

        $this->assertSame(['<legend>Kind</legend>', 'Record kind', 'Kinds of task'], $drawn);
        $this->assertSame([], $code, 'A name of code and a template\'s comment are not words a person reads.');
        $this->assertArrayHasKey('app/Http/Controllers/Admin/Hardware/AddHardware.php', $this->files(), 'The walk finds the classes there are.');
        $this->assertArrayHasKey('resources/views/admin/hardware/index.blade.php', $this->files());
    }

    /**
     * The pieces of compiled PHP that draw the word, each trimmed, once each.
     *
     * @param  string  $php  The PHP.
     * @return list<string>
     */
    private function drawn(string $php): array
    {
        $texts = array_map(static fn (array $read): string => trim($read[1]), $this->readable($php));

        return array_values(array_unique(array_filter($texts, static fn (string $text): bool => preg_match(self::KIND, $text) === 1)));
    }

    /**
     * Every template, compiled, and every class of the frontend but the generated client, by its path
     * from the frontend's folder.
     *
     * @return array<string, string>
     */
    private function files(): array
    {
        $blade = $this->app->make(BladeCompiler::class);
        $files = [];
        foreach (['resources/views', 'app'] as $folder) {
            $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($folder), \FilesystemIterator::SKIP_DOTS));
            foreach ($walk as $file) {
                if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }
                $path = substr($file->getPathname(), strlen(base_path()) + 1);
                if (str_starts_with($path, 'app/ApiClient/')) {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $files[$path] = str_ends_with($path, '.blade.php') ? $blade->compileString($source) : $source;
            }
        }

        return $files;
    }

    /**
     * The pieces of PHP that a page can draw, each with its line: the text outside PHP, and each string
     * that is not a name of code.
     *
     * @param  string  $php  The PHP, a compiled template or a class.
     * @return list<array{int, string}>
     */
    private function readable(string $php): array
    {
        $read = [];
        foreach (\PhpToken::tokenize($php) as $token) {
            if ($token->is(T_INLINE_HTML)) {
                $read[] = [$token->line, (string) preg_replace('/(["\'])kinds?\1/i', '', $token->text)];
            } elseif ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $text = $token->is(T_CONSTANT_ENCAPSED_STRING) ? substr($token->text, 1, -1) : $token->text;
                if (preg_match(self::CODE_NAME, $text) !== 1) {
                    $read[] = [$token->line, $text];
                }
            }
        }

        return $read;
    }
}
