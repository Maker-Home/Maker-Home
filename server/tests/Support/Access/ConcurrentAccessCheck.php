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
 * A process of its own that sends one access check at the same moment as another, for the test of two
 * checks at once (docs/design.md ACC-8, R228): it boots the application afresh against the run's
 * database, in which the person whose code it sends is on record, says `ready` on a line of its own and
 * waits at the gate, a session lock the test holds, then sends the check through the HTTP kernel with the
 * key, and prints the status it was answered with, a space, and the answer's body. Given a path, it sends
 * a PUT of an empty body there instead, as a reader's end of a tool session (ACC-9).
 */
final class ConcurrentAccessCheck
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{code: string, key: string, address: string, gate: string, path?: string}  $call  The call, and the gate.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and send the check.
     *
     * @param  string  $call  The call, as JSON.
     *
     * @throws \RuntimeException When the call is not given, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['code'] ?? null) || ! is_string($given['key'] ?? null) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $path = is_string($given['path'] ?? null) ? $given['path'] : null;
        $request = Request::create(
            rtrim((string) $app->make('config')->get('app.url'), '/').($path ?? '/api/v1/access/check'),
            'POST',
            [],
            [],
            [],
            ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_MH_INTEGRATION_KEY' => $given['key']],
            $path === null ? json_encode(['credential' => $given['code'], 'action' => 'start'], JSON_THROW_ON_ERROR) : '{}',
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
