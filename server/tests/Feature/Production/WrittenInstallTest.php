<?php

declare(strict_types=1);

namespace Tests\Feature\Production;

use App\Console\Front\CommandCatalogue;
use App\Support\SignIn\FrontendReturnAddresses;
use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

/**
 * What the written install (production/README.md) and the web server's site files say, held to the
 * server they set up (docs/design.md W-113, OPS-31, LOG-3): every `mh` command the install names exists,
 * with every option it gives; the frontend registered there comes back to the frontend's own routes; and
 * every request log of either site file records the path and never the query string, where a link's
 * secret travels (R191, LOG-1).
 */
final class WrittenInstallTest extends TestCase
{
    /** The commands the front runs itself and artisan does not know. */
    private const array FRONT_COMMANDS = ['update', 'test'];

    /** The web server's site files, development's and production's. */
    private const array SITE_FILES = ['dev/site.conf', 'production/site.conf.template'];

    /** What in a log format would record the query string, or the whole request line that carries it. */
    private const string WHOLE_REQUEST = '/\$(?:request(?![_a-z])|request_uri|args|query_string|is_args|arg_)/';

    public function test_every_mh_command_the_install_names_exists_with_every_option_it_gives(): void
    {
        $commands = $this->app->make(Kernel::class)->all();
        $named = self::mhCommands();
        $this->assertGreaterThan(20, count($named), 'The install names its commands.');

        foreach ($named as $line) {
            $words = self::words($line);
            if (in_array($words[0] ?? '', self::FRONT_COMMANDS, true)) {
                continue;
            }
            $plain = array_values(array_filter($words, static fn (string $word): bool => ! str_starts_with($word, '-')));
            $name = null;
            for ($count = min(2, count($plain)); $count > 0 && $name === null; $count--) {
                $candidate = 'mh:'.implode(':', array_slice($plain, 0, $count));
                if (isset($commands[$candidate])) {
                    $name = $candidate;
                    $arguments = array_slice($plain, $count);
                }
            }
            if (($plain[0] ?? '') === 'cron' && isset(CommandCatalogue::CRON[$plain[1] ?? ''])) {
                $name = CommandCatalogue::CRON[$plain[1]][0];
                $arguments = array_slice($plain, 2);
            }
            $this->assertNotNull($name, "The install names `mh {$line}`, and there is no such command.");
            $definition = $commands[$name]->getDefinition();
            foreach ($words as $word) {
                if (str_starts_with($word, '--')) {
                    $option = explode('=', substr($word, 2), 2)[0];
                    $this->assertTrue($definition->hasOption($option), "`mh {$line}`: {$name} has no option --{$option}.");
                }
            }
            $this->assertLessThanOrEqual(count($definition->getArguments()), count($arguments ?? []), "`mh {$line}` gives {$name} more arguments than it takes.");
        }
    }

    public function test_the_frontend_the_install_registers_comes_back_to_the_frontends_own_routes(): void
    {
        $readme = self::readme();
        $routes = (string) file_get_contents(dirname(base_path()).'/referenceFrontend/routes/web/signIn.php')
            .(string) file_get_contents(dirname(base_path()).'/referenceFrontend/routes/web/freshProof.php');

        preg_match_all('#mh client add [^\n`]*--return-address=https://<the frontend\'s host name>(\S+)#', $readme, $given);
        $this->assertCount(2, $given[1], 'The install and the lost server each register the frontend.');
        foreach ($given[1] as $path) {
            $this->assertStringContainsString("Route::get('{$path}', ", $routes);
            $this->assertMatchesRegularExpression("#Route::get\\('".preg_quote($path, '#')."', [^\n]*->name\\('signIn\\.return'\\)#", $routes);
        }
        $this->assertMatchesRegularExpression("#Route::get\\('".preg_quote(FrontendReturnAddresses::FRESH_PROOF_PATH, '#')."', [^\n]*->name\\('freshProof\\.return'\\)#", $routes);
        $this->assertStringContainsString('https://<the frontend\'s host name>'.FrontendReturnAddresses::FRESH_PROOF_PATH, $readme, 'The install says the fresh proof\'s address is registered too.');
        foreach (self::mhCommands() as $line) {
            if (str_starts_with($line, 'client add ')) {
                $this->assertStringContainsString('--frontend-key', $line, 'A frontend is registered with its key and its fresh proof\'s address.');
            }
        }
    }

    public function test_every_request_log_of_either_site_file_records_the_path_and_never_the_whole_request(): void
    {
        foreach (self::SITE_FILES as $file) {
            $site = (string) file_get_contents(dirname(base_path()).'/'.$file);
            preg_match_all("/^log_format (\\S+) '([^']*)';$/m", $site, $formats, PREG_SET_ORDER);
            $this->assertNotSame([], $formats, "{$file} declares the format of its request log.");
            foreach ($formats as [, $name, $format]) {
                $this->assertDoesNotMatchRegularExpression(self::WHOLE_REQUEST, $format, "{$file}: the format {$name} names the query string or the whole request line, where a link's secret travels.");
                $this->assertStringContainsString('$uri', $format, "{$file}: the format {$name} records the path.");
            }
            $declared = array_column($formats, 1);
            $blocks = self::serverBlocks($site);
            $this->assertGreaterThanOrEqual(3, count($blocks), "{$file} has its server blocks.");
            foreach ($blocks as $index => $block) {
                preg_match_all('/^\s*access_log\s+([^;]+);/m', $block, $logs);
                $this->assertNotSame([], $logs[1], "{$file}: server block {$index} names no request log, so it would write the image's own, which names the whole request.");
                foreach ($logs[1] as $log) {
                    $words = preg_split('/\s+/', trim($log)) ?: [];
                    $this->assertTrue($words === ['off'] || in_array($words[1] ?? '', $declared, true), "{$file}: `access_log {$log}` writes in a format of nginx's own, which names the whole request.");
                }
            }
            $this->assertStringNotContainsString('map $uri', $site, "{$file}: no path is masked, since no path carries a secret.");
        }
    }

    public function test_a_block_with_no_request_log_of_its_own_is_found(): void
    {
        $blocks = self::serverBlocks("log_format makerHome '\$uri';\nserver {\n    listen 80;\n    access_log /dev/stdout makerHome;\n    location / {\n        return 404;\n    }\n}\nserver {\n    listen 8080;\n    location / {\n        return 404;\n    }\n}\n");

        $this->assertCount(2, $blocks);
        $this->assertStringContainsString('access_log', $blocks[0]);
        $this->assertStringNotContainsString('access_log', $blocks[1], 'The second block is read apart, so its missing log is seen.');
    }

    public function test_the_install_has_the_front_turn_plain_http_away_and_checks_that_it_does(): void
    {
        $readme = self::readme();

        $this->assertMatchesRegularExpression('/### 10\. The tunnel\n\n[^\n]*have the front itself turn every request over plain HTTP to both names into a redirect to HTTPS[^\n]*it is required/', $readme);
        $this->assertMatchesRegularExpression('/^\| Plain HTTP is turned away \| [^\n]*redirect[^\n]*308[^\n]*\|$/m', $readme, 'The checks see the redirect, from the front and from the apps.');
        $this->assertStringContainsString('`frontSchemeHeader`', $readme);
        $this->assertStringContainsString('`MH_FRONT_SCHEME_HEADER`', $readme);
    }

    /**
     * Each `server { ... }` block of a site file, its braces matched, in the file's order.
     *
     * @param  string  $site  The site file.
     * @return list<string>
     */
    private static function serverBlocks(string $site): array
    {
        $blocks = [];
        $offset = 0;
        while (preg_match('/^server\s*\{/m', $site, $found, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $found[0][1];
            $depth = 0;
            $end = strlen($site);
            for ($at = $start; $at < strlen($site); $at++) {
                if ($site[$at] === '{') {
                    $depth++;
                } elseif ($site[$at] === '}' && --$depth === 0) {
                    $end = $at + 1;
                    break;
                }
            }
            $blocks[] = substr($site, $start, $end - $start);
            $offset = $end;
        }

        return $blocks;
    }

    /**
     * Every `mh` command the install names, after `mh` and before any pipe or redirection: the lines of
     * its blocks that begin with `./mh`, and the commands it names in its text.
     *
     * @return list<string>
     */
    private static function mhCommands(): array
    {
        $readme = self::readme();
        preg_match_all('/^\s*\.\/mh ([^\n]+)$/m', $readme, $inBlocks);
        preg_match_all('/`(?:\.\/)?mh ([^`]+)`/', $readme, $inText);
        $commands = [];
        foreach ([...$inBlocks[1], ...$inText[1]] as $command) {
            $commands[] = trim((preg_split('/\s[|>]\s/', $command) ?: [$command])[0]);
        }

        return $commands;
    }

    /**
     * The words of a command line, a quoted value or a `<placeholder>` with spaces in it being one word
     * with what it is glued to.
     *
     * @param  string  $line  The words after `mh`.
     * @return list<string>
     */
    private static function words(string $line): array
    {
        preg_match_all('/(?:[^\s"<]+|"[^"]*"|<[^>]*>)+/', $line, $words);

        return $words[0];
    }

    /**
     * The written install.
     */
    private static function readme(): string
    {
        return (string) file_get_contents(dirname(base_path()).'/production/README.md');
    }
}
