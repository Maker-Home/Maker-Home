<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Test;

use App\Console\Commands\Test\BuiltInServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\E2e\ServedApp;

final class BuiltInServerTest extends TestCase
{
    /** @var list<ServedApp> */
    private array $served = [];

    private string $folder;

    /**
     * Each app the stage serves, by its folder in the checkout.
     *
     * @return array<string, array{string}>
     */
    public static function apps(): array
    {
        return ['the server' => ['server'], 'the reference frontend' => ['referenceFrontend']];
    }

    #[DataProvider('apps')]
    public function test_an_app_served_as_the_stage_serves_it_takes_the_storage_path_it_is_given(string $app): void
    {
        $root = $this->checkout().'/'.$app;

        $this->assertSame([200, $this->folder.'/storage'], $this->served($root, BuiltInServer::command(...)));
    }

    public function test_without_its_options_the_built_in_server_leaves_an_app_on_its_own_storage_in_the_checkout(): void
    {
        $root = $this->checkout().'/referenceFrontend';
        $plain = static fn (string $listenOn, string $router): array => [PHP_BINARY, '-d', 'xdebug.mode=off', '-S', $listenOn, $router];

        $this->assertSame([200, $root.'/storage'], $this->served($root, $plain));
    }

    public function test_the_command_serves_from_laravels_router_with_the_environment_in_env(): void
    {
        $command = BuiltInServer::command('127.0.0.1:41001', BuiltInServer::router('/app'));

        $this->assertSame([PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:41001',
            '/app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], $command);
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/builtInServer'.bin2hex(random_bytes(4));
        mkdir($this->folder.'/storage', 0700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->served as $app) {
            $app->stop();
        }
    }

    /**
     * What an app's own storage path is when it is served with a command and given the test's storage
     * folder in an environment of nothing else: a router of the test's own boots the app and answers it.
     *
     * @param  string  $root  The app's root folder.
     * @param  \Closure(string, string): list<string>  $command  The server's command, for an address and a router.
     * @return array{int, string} The status and the path.
     */
    private function served(string $root, \Closure $command): array
    {
        $router = $this->folder.'/router.php';
        file_put_contents($router, "<?php\n\ndeclare(strict_types=1);\n\nrequire ".var_export($root.'/vendor/autoload.php', true).";\n"
            .'echo (require '.var_export($root.'/bootstrap/app.php', true).")->storagePath();\n");
        $app = ServedApp::start(fn (string $listenOn): array => [
            'env', '-i', 'PATH=/usr/local/bin:/usr/bin:/bin', 'LARAVEL_STORAGE_PATH='.$this->folder.'/storage', ...$command($listenOn, $router),
        ], $root.'/public', $this->folder.'/server.out');
        $this->served[] = $app;

        return $app->get('localhost', '/');
    }

    /**
     * The checkout's root, from this file's place in it.
     */
    private function checkout(): string
    {
        return dirname(__DIR__, 6);
    }
}
