<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Contracts\NamedLock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/**
 * A process of its own that runs `mh client add --frontend-key` once, off a terminal, for the test of two
 * runs at once: two of these run together against the run's database, each booting the application
 * afresh, so their checks of the name and their locks truly meet. Started as `php -r` with the run's
 * environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds, then runs the command and prints its exit code.
 */
final class ConcurrentClientAdder
{
    /**
     * The `php -r` code that starts one run.
     *
     * @param  string  $gate  The session lock to wait at before running.
     * @param  array<string, string|bool|list<string>>  $options  The command's options.
     */
    public static function command(string $gate, array $options): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\IntegrationKeys\ConcurrentClientAdder::run('.var_export($gate, true).', '.var_export($options, true).');';
    }

    /**
     * Boot the application, wait at the gate and run the command.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  array<string, string|bool|list<string>>  $options  The command's options.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(string $gate, array $options): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $console = $app->make(Kernel::class);
        $console->bootstrap();
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, (string) $console->call('mh:client:add', [...$options, '--no-interaction' => true]));
    }
}
