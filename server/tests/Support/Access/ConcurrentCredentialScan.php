<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\NamedLock;
use App\Services\Access\CredentialScan;
use App\Support\Access\ScannedCredential;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Clock\ClockInterface;

/**
 * A process of its own that scans one credential at the same moment as another, for the test of two scans
 * at once (docs/design.md ACC-5, R228): it boots the application afresh against the run's database, in
 * which the code it scans was made, says `ready` on a line of its own and waits at the gate, a session
 * lock the test holds, then scans the code in a transaction of its own, as a caller of the scan must, and
 * prints what it found as JSON: the type, the reason and the notice, each by its value or null.
 */
final class ConcurrentCredentialScan
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  array{code: string, gate: string}  $call  The code, and the gate.
     */
    public static function command(array $call): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export(json_encode($call, JSON_THROW_ON_ERROR), true).');';
    }

    /**
     * Boot the application, wait at the gate and scan the code.
     *
     * @param  string  $call  The call, as JSON.
     *
     * @throws \RuntimeException When the call is not given, or the gate did not open within a minute.
     */
    public static function run(string $call): void
    {
        $given = json_decode($call, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($given) || ! is_string($given['code'] ?? null) || ! is_string($given['gate'] ?? null)) {
            throw new \RuntimeException('No call.');
        }
        $code = $given['code'];
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $scan = $app->make(CredentialScan::class);
        $clock = $app->make(ClockInterface::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($given['gate'], 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($given['gate']);
        $scanned = $app->make(ConnectionInterface::class)->transaction(
            static fn (): ScannedCredential => $scan->scan($code, \DateTimeImmutable::createFromInterface($clock->now())),
        );
        fwrite(STDOUT, json_encode([
            'type' => $scanned->type?->value,
            'refusal' => $scanned->refusal?->value,
            'notice' => $scanned->notice?->value,
        ], JSON_THROW_ON_ERROR));
    }
}
