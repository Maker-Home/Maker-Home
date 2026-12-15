<?php

declare(strict_types=1);

namespace Tests\Support\Sessions;

use App\Contracts\NamedLock;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;

/**
 * A process of its own that runs one built-in job at the same moment as another process sends a call, for
 * the tests of things done together (docs/design.md API-28): it boots the application afresh against the
 * run's database, says `ready` on a line of its own and waits at the gate, a session lock the test holds,
 * then runs the job by its key as `mh cron run-job` does, with its run row, and prints the command's exit
 * code.
 */
final class ConcurrentJob
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $job  The job's key.
     * @param  string  $gate  The gate's name.
     */
    public static function command(string $job, string $gate): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export($job, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and run the job.
     *
     * @param  string  $job  The job's key.
     * @param  string  $gate  The gate's name.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(string $job, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $kernel = $app->make(ConsoleKernel::class);
        $kernel->bootstrap();
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, (string) $kernel->call('mh:scheduling:run-job', ['job' => $job]));
    }
}
