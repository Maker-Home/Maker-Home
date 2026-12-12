<?php

declare(strict_types=1);

namespace Tests\Support\Certifications;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Services\Certifications\CertificationMoments;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that runs the announcement of certifications' expiry once, for the test of two runs
 * at once: two of these run together against the run's database, each booting the application afresh, so
 * their claims truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on
 * a line of its own and waits at the gate, a session lock the test holds, then announces and prints how
 * many moments it announced.
 */
final class ConcurrentExpiryRun
{
    /**
     * The `php -r` code that starts one run.
     *
     * @param  string  $gate  The session lock to wait at before announcing.
     */
    public static function command(string $gate): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run('.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and announce.
     *
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $moments = $app->make(CertificationMoments::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, (string) $moments->announce());
    }
}
