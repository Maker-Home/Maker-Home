<?php

declare(strict_types=1);

namespace Tests\Feature\Production;

use App\Console\Front\CommandCatalogue;
use App\Support\SignIn\FrontendReturnAddresses;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Tests\TestCase;

/**
 * What the written install (production/README.md) and the web server's site files say, held to the
 * server they set up (docs/design.md W-113, OPS-31, LOG-3): every `mh` command the install names exists,
 * with every option it gives; the frontend registered there comes back to the frontend's own routes; and
 * no path that carries a secret reaches the request log of either site file.
 */
final class WrittenInstallTest extends TestCase
{
    /** The commands the front runs itself and artisan does not know. */
    private const array FRONT_COMMANDS = ['update', 'test'];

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
            if (str_starts_with($line, 'client add')) {
                $this->assertStringContainsString('--frontend-key', $line, 'A frontend is registered with its key and its fresh proof\'s address.');
            }
        }
    }

    public function test_no_path_that_carries_a_secret_reaches_the_request_log_of_either_site_file(): void
    {
        $secretPaths = [];
        foreach (Routes::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (preg_match('#^(.*?)\{secret\}#', $route->uri(), $prefix) === 1) {
                $secretPaths[] = '/'.$prefix[1].'aSecretOfFortyThreeCharactersInTheLinkItself';
            }
        }
        $this->assertNotSame([], $secretPaths, 'The sign-in pages have links that carry a secret.');

        foreach (['dev/site.conf', 'production/site.conf.template'] as $file) {
            $site = (string) file_get_contents(dirname(base_path()).'/'.$file);
            $this->assertSame(1, preg_match("/^log_format makerHome '[^']*\"\\\$request_method \\\$makerHomeLoggedPath\"[^']*';$/m", $site), "{$file} logs the path as its map gives it.");
            $this->assertSame(1, preg_match('/^map \$uri \$makerHomeLoggedPath \{\n((?:    .*\n)+?)\}/m', $site, $map), "{$file} has the map.");
            preg_match_all('/^    ~(\S+) (\S+);$/m', $map[1] ?? '', $masks, PREG_SET_ORDER);
            foreach ($secretPaths as $path) {
                $logged = $path;
                foreach ($masks as $mask) {
                    if (preg_match('#'.$mask[1].'#', $path) === 1) {
                        $logged = $mask[2];
                        break;
                    }
                }
                $this->assertStringNotContainsString('aSecretOfFortyThreeCharactersInTheLinkItself', $logged, "{$file} logs {$path} with its secret.");
            }
        }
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
