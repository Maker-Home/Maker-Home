<?php

declare(strict_types=1);

namespace Tests\Support\Queues;

use App\Contracts\NamedLock;
use App\Support\Api\PlainHttp;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

/**
 * A process of its own that assigns one queue item through the whole of the API, for the test of two
 * assignments at once: two of these run together against the run's database, each booting the application
 * afresh, so their calls truly meet. Started as `php -r` with the run's environment; once booted it says
 * `ready` on a line of its own and waits at the gate, a session lock the test holds, then makes the call and
 * prints its status and its refusal's code, apart by a space.
 */
final class ConcurrentQueueAssignment
{
    /**
     * The `php -r` code that starts one call.
     *
     * @param  string  $uri  The path of the item's assignee.
     * @param  array<string, string>  $headers  The headers: the caller's and the `If-Match` the caller read.
     * @param  array<string, mixed>  $body  The JSON body.
     * @param  string  $gate  The session lock to wait at before calling.
     */
    public static function command(string $uri, array $headers, array $body, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\Tests\Support\Queues\ConcurrentQueueAssignment::run('.var_export($uri, true).', '.var_export($headers, true).', '.var_export($body, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and make the call.
     *
     * @param  string  $uri  The path of the item's assignee.
     * @param  array<string, string>  $headers  The headers.
     * @param  array<string, mixed>  $body  The JSON body.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(string $uri, array $headers, array $body, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $kernel = $app->make(HttpKernel::class);
        $kernel->bootstrap();
        $server = ['MH_LISTENER' => PlainHttp::DIRECT_LISTENER, 'CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $gatekeeper = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $gatekeeper->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $gatekeeper->releaseSession($gate);
        $request = Request::create('http://localhost'.$uri, 'PUT', [], [], [], $server, json_encode((object) $body, JSON_THROW_ON_ERROR));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $answer = json_decode((string) $response->getContent(), true);
        $code = is_array($answer) && is_array($answer['error'] ?? null) && is_string($answer['error']['code'] ?? null) ? $answer['error']['code'] : '';
        fwrite(STDOUT, trim($response->getStatusCode().' '.$code));
    }
}
