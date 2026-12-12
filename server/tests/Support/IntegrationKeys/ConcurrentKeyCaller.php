<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Contracts\NamedLock;
use App\Enums\IntegrationKeys\KeyAddressSeen;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/**
 * A process of its own that counts one call of a key from an address, for the test of two calls at once:
 * two of these run together against the run's database, each booting the application afresh, so their
 * transactions truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on
 * a line of its own and waits at the gate, a session lock the test holds, then counts the call and prints
 * 1 where it raised the event of a new address and 0 where it did not.
 */
final class ConcurrentKeyCaller
{
    /**
     * The `php -r` code that starts one call.
     *
     * @param  string  $gate  The session lock to wait at before calling.
     * @param  string  $keyId  The key's public id.
     * @param  string  $address  The address it calls from.
     */
    public static function command(string $gate, string $keyId, string $address): string
    {
        return 'require "vendor/autoload.php"; \Tests\Support\IntegrationKeys\ConcurrentKeyCaller::run('.var_export($gate, true).', '.var_export($keyId, true).', '.var_export($address, true).');';
    }

    /**
     * Boot the application, wait at the gate and count the call.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $keyId  The key's public id.
     * @param  string  $address  The address it calls from.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the key is not on file.
     */
    public static function run(string $gate, string $keyId, string $address): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $key = $app->make(IntegrationKeyService::class)->find($keyId);
        if (! $key instanceof IntegrationKey) {
            throw new \RuntimeException('The key is not on file.');
        }
        $addresses = $app->make(KeyAddresses::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, $addresses->count($key, $address) === KeyAddressSeen::New ? '1' : '0');
    }
}
