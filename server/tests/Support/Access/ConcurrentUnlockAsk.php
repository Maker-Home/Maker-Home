<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\NamedLock;
use App\Support\Api\PlainHttp;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

/**
 * A process of its own that reads a key's own state, for the test of two state reads at once
 * (EVT-39, HW-7): it boots the application afresh against the run's database, says `ready` on a line of its
 * own and waits at the gate, a session lock the test holds, then sends `readCurrentIntegrationKey` through
 * the HTTP kernel with the key, and prints the status it was answered with, a space, and the answer's body.
 */
final class ConcurrentUnlockAsk
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{key: string, address: string, gate: string}  $call  The call, and the gate.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and ask by the access check's unlock.
     *
     * @param  string  $call  The call, as JSON.
     *
     * @throws \RuntimeException When the call is not given, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['key'] ?? null) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').'/api/v1/access/check',
            'POST',
            [],
            [],
            [],
            ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_MH_INTEGRATION_KEY' => $given['key']],
            '{"action":"unlock"}',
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
