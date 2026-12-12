<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\NamedLock;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Support\Api\PlainHttp;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\StaticSettings;

/**
 * A process of its own that sends one assignMembership at the same moment as another, for the tests of
 * things sent together (docs/design.md API-4, R228): it boots the application afresh against the run's
 * database, with a recent reauthentication given, says `ready` on a line of its own and waits at the gate, a
 * session lock the test holds, then sends the call through the HTTP kernel with the caller's real token
 * and the idempotency key, under the settings it is given where it is given some, and prints the status it was answered with, a space, and the answer's body.
 */
final class ConcurrentAssignment
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{body: array<string, string|bool>, headers: array<string, string>, address: string, gate: string, settings?: array<string, string>}  $call  The call, the gate, and the settings it is answered under beside their defaults.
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
     * @throws \RuntimeException When the call is not given, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_array($given['body'] ?? null) || ! is_array($given['headers'] ?? null) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $app->instance(ReauthenticationVerifier::class, $reauthentications);
        if (is_array($given['settings'] ?? null)) {
            $values = [];
            foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
                $values[$name] = $declaration->default;
            }
            $app->instance(SettingsReader::class, new StaticSettings([...$values, ...$given['settings']]));
        }
        $server = ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($given['headers'] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = (string) $value;
        }
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').'/api/v1/memberships',
            'POST',
            [],
            [],
            [],
            $server,
            json_encode($given['body'], JSON_THROW_ON_ERROR),
        );
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($given['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($given['gate']);
        $response = $app->make(HttpKernel::class)->handle($request);
        fwrite(STDOUT, $response->getStatusCode().' '.(string) $response->getContent());
    }
}
