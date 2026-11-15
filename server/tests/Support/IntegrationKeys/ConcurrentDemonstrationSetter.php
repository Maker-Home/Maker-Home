<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyDemonstrations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that puts a key in a demonstration or takes it out of one, for the test of the
 * two at once: two of these run together against the run's database, each booting the application
 * afresh, so their transactions truly meet. Started as `php -r` with the run's environment; once booted
 * it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then acts as
 * an admin and prints `done`.
 */
final class ConcurrentDemonstrationSetter
{
    /**
     * The `php -r` code that starts one act.
     *
     * @param  string  $gate  The session lock to wait at before acting.
     * @param  string  $keyId  The key's public id.
     * @param  ?string  $name  The demonstration to set; null to clear.
     */
    public static function command(string $gate, string $keyId, ?string $name): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\IntegrationKeys\ConcurrentDemonstrationSetter::run('.var_export($gate, true).', '.var_export($keyId, true).', '.var_export($name, true).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $keyId  The key's public id.
     * @param  ?string  $name  The demonstration to set; null to clear.
     *
     * @throws \RuntimeException When the gate did not open within a minute, the key is not on file, or
     *                           the act was refused.
     */
    public static function run(string $gate, string $keyId, ?string $name): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $key = $app->make(IntegrationKeyService::class)->find($keyId);
        if (! $key instanceof IntegrationKey) {
            throw new \RuntimeException('The key is not on file.');
        }
        $demonstrations = $app->make(KeyDemonstrations::class);
        $app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $done = $name === null ? $demonstrations->clear($key) : $demonstrations->set($key, $name, null);
        if (! $done instanceof IntegrationKey) {
            throw new \RuntimeException('The act was refused.');
        }
        fwrite(STDOUT, 'done');
    }
}
