<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Services\Integrations\PluginFolders;
use App\Support\Payments\PaymentsQueue;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Tests\Support\StaticSettings;

/**
 * A process of its own that sends one write of a registration through the whole HTTP kernel at the same moment
 * as others, for the tests of presses sent together (docs/design.md API-26, API-4): it boots the application
 * afresh against the run's database, under the settings' defaults with the test's currency and waiver, and
 * reads the test's own plugin folders and queue of calls to a payment company. It says `ready` on a line of its
 * own and waits at the gate, a session lock the test holds, then sends the call with the caller's real token,
 * the tag and the idempotency key it is given, and prints the status it was answered with, a space, and the
 * answer's body.
 */
final class ConcurrentRegistrationCall
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{method: string, path: string, body: ?array<string, string>, headers: array<string, string>, currency: string, waiver: string, folders: string, queue: string, gate: string}  $call  The call, the test's settings and the gate.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and send the call.
     *
     * @param  string  $call  The call, as JSON.
     *
     * @throws \RuntimeException When the call is not given whole, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['method'] ?? null) || ! is_string($given['path'] ?? null) || ! is_array($given['headers'] ?? null)
            || ! is_string($given['currency'] ?? null) || ! is_string($given['waiver'] ?? null) || ! is_string($given['folders'] ?? null) || ! is_string($given['queue'] ?? null) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $values = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $values[SystemSettings::ORGANIZATION_CURRENCY] = $given['currency'];
        $values[RegistrationSettings::WAIVER_AGREEMENT] = $given['waiver'];
        $app->instance(SettingsReader::class, new StaticSettings($values));
        $app->instance(PluginFolders::class, new PluginFolders([$given['folders'], dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $app->instance(PaymentsQueue::class, new PaymentsQueue($given['queue']));
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($given['headers'] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = (string) $value;
        }
        $body = $given['body'] ?? null;
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').$given['path'],
            $given['method'],
            [],
            [],
            [],
            $server,
            is_array($body) ? json_encode((object) $body, JSON_THROW_ON_ERROR) : '',
        );
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($given['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($given['gate']);
        $response = $app->make(HttpKernel::class)->handle($request);
        fwrite(STDOUT, $response->getStatusCode().' '.(string) $response->getContent());
    }
}
