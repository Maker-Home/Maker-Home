<?php

declare(strict_types=1);

namespace Tests\Support\IncomingWebhooks;

use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\PlainHttp;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * A process of its own that sends one call to the door of the webhook queue while the test holds another
 * call about the same record, for the tests of calls that arrive together (docs/design.md R205): it boots
 * the application afresh against the run's database, reads the test's plugin folders, says `ready` on
 * a line of its own, sends the call through the HTTP kernel as its outside system would, and prints the
 * status it was answered with.
 */
final class ConcurrentDoor
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{pluginId: string, body: string, headers: array<string, string>, address: string, folders: string}  $call  The call and where the test's plugin folders are.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, say it is ready and send the call.
     *
     * @param  string  $call  The call, as JSON.
     *
     * @throws \RuntimeException When the call is not given.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['pluginId'] ?? null) || ! is_string($given['body'] ?? null) || ! is_array($given['headers'] ?? null) || ! is_string($given['folders'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(PluginFolders::class, new PluginFolders([$given['folders']], $app->make(LoggerInterface::class)));
        $app->forgetInstance(PluginRegistry::class);
        $server = ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($given['headers'] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = (string) $value;
        }
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').'/api/v1/plugins/'.$given['pluginId'].'/incomingWebhooks',
            'POST',
            [],
            [],
            [],
            $server,
            $given['body'],
        );
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        fwrite(STDOUT, (string) $app->make(HttpKernel::class)->handle($request)->getStatusCode());
    }
}
