<?php

declare(strict_types=1);

namespace Tests\Support\Sessions;

use App\Contracts\NamedLock;
use App\Support\Api\PlainHttp;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

/**
 * A process of its own that gives one session its times at the same moment as another process does for
 * another session, for the tests of things sent together (docs/design.md EVT-25, R228): it boots the
 * application afresh against the run's database, says `ready` on a line of its own and waits at the gate,
 * a session lock the test holds, then sends changeSession, or the call's own method to its own path such
 * as repeatSession's POST, through the HTTP kernel with the caller's real token, and prints the status it was
 * answered with, a space, and the answer's body.
 */
final class ConcurrentSessionChange
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{path: string, body: array<string, mixed>, headers: array<string, string>, address: string, gate: string, method?: string}  $call  The call and the gate; its method PATCH where none is given.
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
        if (! is_array($given) || ! is_array($given['body'] ?? null) || ! is_array($given['headers'] ?? null) || ! is_string($given['gate'] ?? null) || ! is_string($given['path'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $server = ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'REMOTE_ADDR' => (string) ($given['address'] ?? ''), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($given['headers'] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = (string) $value;
        }
        $request = Request::create(rtrim((string) $app->make('config')->get('app.url'), '/').$given['path'], is_string($given['method'] ?? null) ? $given['method'] : 'PATCH', [], [], [], $server, json_encode($given['body'], JSON_THROW_ON_ERROR));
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
