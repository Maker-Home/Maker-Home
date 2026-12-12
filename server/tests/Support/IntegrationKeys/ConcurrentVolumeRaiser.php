<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Contracts\NamedLock;
use App\Services\IntegrationKeys\KeyVolumes;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/**
 * A process of its own that judges the keys' volumes once, for the test of two judges at once: two of
 * these run together against the run's database, each booting the application afresh, so their claims
 * truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on a line of
 * its own and waits at the gate, a session lock the test holds, then judges with the declared history and
 * factor and prints how many keys and days it counted.
 */
final class ConcurrentVolumeRaiser
{
    /**
     * The `php -r` code that starts one judge.
     *
     * @param  string  $gate  The session lock to wait at before judging.
     */
    public static function command(string $gate): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\IntegrationKeys\ConcurrentVolumeRaiser::run('.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and judge.
     *
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $volumes = $app->make(KeyVolumes::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, (string) count($volumes->raise(IntegrationKeySettings::DEFAULT_VOLUME_HISTORY_DAYS, IntegrationKeySettings::DEFAULT_VOLUME_FACTOR)));
    }
}
