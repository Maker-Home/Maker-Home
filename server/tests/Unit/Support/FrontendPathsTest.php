<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\FrontendPaths;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The server names a page of the frontend in one place (docs/design.md POR-24; docs/codingStandards.md,
 * Pages): every path of the frontend the server puts in a message, a link or an answer is a constant of
 * {@see FrontendPaths}. So no string written under `app/` outside that class starts with `/` and the first
 * segment of one of its paths. The server's own sign-in pages are the server's, and their paths do not
 * begin with a segment of the frontend's.
 *
 * {@see SERVERS_OWN} names the classes that write a path of the server's own operations whose first segment
 * is one of the frontend's too, each with what it writes.
 *
 * It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs before every
 * change is landed.
 */
#[Group('rules')]
final class FrontendPathsTest extends TestCase
{
    /**
     * The classes that write a path of the server's own operations under a first segment the frontend has
     * too, by their file from the server's folder, each with what it writes.
     *
     * @var array<string, string>
     */
    private const array SERVERS_OWN = [
        'app/Support/Files/PictureUrls.php' => 'the addresses of the reads that give a picture, on the server\'s own address',
    ];

    public function test_no_string_under_app_names_a_path_of_the_frontend_outside_frontend_paths(): void
    {
        $segments = self::firstSegments();
        $this->assertContains('portal', $segments, 'The first segments are read from the paths there are.');

        $found = [];
        $read = 0;
        foreach (self::files(base_path('app')) as $file) {
            $relative = substr($file, strlen(base_path()) + 1);
            if ($relative === 'app/Support/FrontendPaths.php' || array_key_exists($relative, self::SERVERS_OWN)) {
                continue;
            }
            $read++;
            foreach (self::strings((string) file_get_contents($file)) as [$line, $text]) {
                if (self::names($text, $segments)) {
                    $found[] = $relative.':'.$line.': '.$text;
                }
            }
        }

        $this->assertGreaterThan(100, $read, 'The walk reads the files under app/.');
        $this->assertSame([], $found, 'Each of these names a path of the frontend. Make it a constant of App\Support\FrontendPaths and build the link from it.');
    }

    public function test_the_check_finds_a_path_of_the_frontend_and_passes_the_servers_own(): void
    {
        $segments = self::firstSegments();
        $strings = array_column(self::strings(<<<'PHP'
            <?php
            $a = '/portal/teaching/';
            $b = "/sign-in?returnTo=";
            $c = '/signIn/security';
            $d = '/api/v1/sessions';
            $e = 'portal';
            $f = '/portalish';
            $g = "/admin/people/{$id}";
            PHP), 1);

        $this->assertSame(['/portal/teaching/', '/sign-in?returnTo=', '/signIn/security', '/api/v1/sessions', 'portal', '/portalish', '/admin/people/'], $strings);
        $this->assertSame(['/portal/teaching/', '/sign-in?returnTo=', '/admin/people/'], array_values(array_filter($strings, static fn (string $text): bool => self::names($text, $segments))));
    }

    /**
     * The first segment of every path of {@see FrontendPaths}.
     *
     * @return list<string>
     */
    private static function firstSegments(): array
    {
        $segments = [];
        foreach ((new \ReflectionClass(FrontendPaths::class))->getConstants() as $path) {
            if (is_string($path) && preg_match('#^/([a-z0-9-]+)#', $path, $match) === 1) {
                $segments[$match[1]] = true;
            }
        }

        return array_keys($segments);
    }

    /**
     * Whether a string starts with `/` and one of the first segments, followed by nothing, `/`, `?` or `#`.
     *
     * @param  list<string>  $segments  The first segments.
     */
    private static function names(string $text, array $segments): bool
    {
        return preg_match('#^/([a-z0-9-]+)(?:[/?\#]|$)#', $text, $match) === 1 && in_array($match[1], $segments, true);
    }

    /**
     * Every string written in a file of PHP, with its line: each quoted string, and the first part of each
     * string with variables in it.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function strings(string $php): array
    {
        $strings = [];
        $inside = false;
        $first = false;
        foreach (\PhpToken::tokenize($php) as $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $strings[] = [$token->line, stripcslashes(substr($token->text, 1, -1))];
            } elseif ($token->text === '"') {
                $inside = ! $inside;
                $first = $inside;
            } elseif ($inside && $first) {
                if ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
                    $strings[] = [$token->line, $token->text];
                }
                $first = false;
            }
        }

        return $strings;
    }

    /**
     * Every file of PHP under a folder.
     *
     * @return list<string>
     */
    private static function files(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
