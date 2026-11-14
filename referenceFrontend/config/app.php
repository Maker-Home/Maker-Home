<?php

/*
 * The frontend's own wiring, from the environment (docs/design.md SEC-4, OPS-21). Nothing about the
 * organization is here, and nothing of the server's: no database and no master key.
 *
 * MH_ENVIRONMENT takes Laravel's names: local, testing or production; anything unset or unknown is
 * production (App\Enums\EnvironmentName). Laravel's own key, which encrypts the session store and the
 * cookie (SEC-19), is MH_SESSION_STORE_KEY: 64 hexadecimal characters, the frontend's own and no one
 * else's. Unset, the key is empty and Laravel stops at the first page that needs it; a value of
 * another shape stops the process here. key:generate is never used.
 *
 * The service providers are Laravel's own less the ones for what the frontend does not have: a database, a
 * queue, mail, notifications, broadcasting, Redis and password resets.
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use Illuminate\Auth\Passwords\PasswordResetServiceProvider;
use Illuminate\Broadcasting\BroadcastServiceProvider;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Mail\MailServiceProvider;
use Illuminate\Notifications\NotificationServiceProvider;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Redis\RedisServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

$environment = env('MH_ENVIRONMENT');
$environment = EnvironmentName::fromVariable(is_string($environment) ? $environment : null);
$sessionStoreKey = env('MH_SESSION_STORE_KEY');
if (is_string($sessionStoreKey) && $sessionStoreKey !== '' && preg_match('/^[0-9a-f]{64}$/', $sessionStoreKey) !== 1) {
    throw new InvalidArgumentException('MH_SESSION_STORE_KEY is 64 hexadecimal characters, in lower case.');
}
$key = is_string($sessionStoreKey) && $sessionStoreKey !== '' ? 'base64:'.base64_encode((string) hex2bin($sessionStoreKey)) : '';

return [
    'name' => 'MakerHome',
    'env' => $environment->value,
    'debug' => $environment === EnvironmentName::Local,
    // The frontend's own links are made from the address each request came to.
    'url' => 'http://localhost',
    'asset_url' => null,
    'timezone' => 'UTC',
    'locale' => 'en',
    'fallback_locale' => 'en',
    'cipher' => 'AES-256-CBC',
    'key' => $key,
    'previous_keys' => [],
    'maintenance' => [
        'driver' => 'file',
    ],
    'providers' => ServiceProvider::defaultProviders()->except([
        BroadcastServiceProvider::class,
        DatabaseServiceProvider::class,
        MailServiceProvider::class,
        NotificationServiceProvider::class,
        PasswordResetServiceProvider::class,
        QueueServiceProvider::class,
        RedisServiceProvider::class,
    ])->toArray(),
    'aliases' => Facade::defaultAliases()->toArray(),
];
