<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

/**
 * A process of its own that encrypts one kept-apart value again through the store itself, for the test
 * of a removal at the same moment: it boots the application afresh against the run's database, encrypts
 * the value again inside a transaction, says `done` on a line of its own, and then waits at the
 * gate, a session lock the test holds, before it commits. So the store's own locks are held while the
 * test's removal starts.
 *
 * Started as `php -r` with the run's environment, which names the run's database and the master key
 * that becomes the retired one.
 */
final class ConcurrentReencryption
{
    /**
     * The `php -r` code that starts it.
     *
     * @param  string  $currentKey  The new master key, as `<version>:<hex>`; the environment's becomes the retired one.
     * @param  string  $valueId  The kept-apart value's public id.
     * @param  string  $gate  The session lock to wait at before committing.
     */
    public static function command(string $currentKey, string $valueId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\Tests\Support\Audit\ConcurrentReencryption::run('.var_export($currentKey, true).', '.var_export($valueId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application and encrypt the value again, committing once the gate opens.
     *
     * @param  string  $currentKey  The new master key.
     * @param  string  $valueId  The value's public id.
     * @param  string  $gate  The gate.
     *
     * @throws \RuntimeException When the value was not encrypted again, or the gate did not open within a minute.
     */
    public static function run(string $currentKey, string $valueId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $retired = config('app.keyring.master_key');
        if (! is_string($retired)) {
            throw new \RuntimeException('The run gives no master key.');
        }
        $keyring = new Keyring(MasterKey::fromText($currentKey), [MasterKey::fromText($retired)], $app->make(RandomSource::class));
        $locks = $app->make(NamedLock::class);
        $store = new AuditSensitiveValueSecrets($app->make(ConnectionResolverInterface::class), $keyring, $locks);
        DB::transaction(static function () use ($store, $valueId, $gate, $locks): void {
            if (! $store->reencrypt(new StoredSecret($valueId, ''))) {
                throw new \RuntimeException('The value was not encrypted again.');
            }
            fwrite(STDOUT, "done\n");
            fflush(STDOUT);
            if (! $locks->acquireForSession($gate, 60.0)) {
                throw new \RuntimeException('The gate did not open.');
            }
            $locks->releaseForSession($gate);
        });
    }
}
