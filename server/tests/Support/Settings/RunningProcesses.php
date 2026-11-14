<?php

declare(strict_types=1);

namespace Tests\Support\Settings;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Settings\ProcessMasterKeys;
use App\Support\Secrets\Keyring;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The workers and schedulers a test of `mh oneoff reencrypt-secrets` says are running, each saying its
 * master key as a real one does (docs/design.md SEC-64, R214). A test run's own processes say nothing,
 * and a row stays until it ages out, so a test that runs the one-off first clears what other tests said
 * and then says which processes run: the table holds nothing but what these tests write.
 */
final readonly class RunningProcesses
{
    /**
     * Forget every process another test said was running.
     *
     * @param  Application  $app  The test's application.
     */
    public static function none(Application $app): void
    {
        $app->make(WorkingStore::class)->write(WorkingTable::ProcessMasterKeys, static fn (Builder $table): int => $table->delete());
    }

    /**
     * Forget every other process, and have a worker and a scheduler say they encrypt under the keyring's
     * current master key.
     *
     * @param  Application  $app  The test's application.
     * @param  Keyring  $keyring  The keyring they hold.
     */
    public static function onKeyOf(Application $app, Keyring $keyring): void
    {
        self::none($app);
        self::process($app, $keyring, 'running-'.bin2hex(random_bytes(6)))->report('worker', 'database');
        self::process($app, $keyring, 'running-'.bin2hex(random_bytes(6)))->report('scheduler');
    }

    /**
     * A process on another machine, counted as the settings part counts one, holding a keyring.
     *
     * @param  Application  $app  The test's application.
     * @param  Keyring  $keyring  The keyring it holds.
     * @param  string  $machine  Its machine's name.
     */
    public static function process(Application $app, Keyring $keyring, string $machine): ProcessMasterKeys
    {
        $handOn = [];
        $connections = config('queue.connections');
        foreach (is_array($connections) ? $connections : [] as $name => $connection) {
            if (is_array($connection) && is_int($connection['retry_after'] ?? null)) {
                $handOn[(string) $name] = $connection['retry_after'];
            }
        }
        $default = config('queue.default');

        return new ProcessMasterKeys($app->make(WorkingStore::class), $keyring, $app->make(ClockInterface::class), $machine, $handOn, is_string($default) ? $default : 'database');
    }
}
