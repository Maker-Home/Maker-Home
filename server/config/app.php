<?php

/*
 * The application's own wiring, from the environment (docs/design.md SEC-4). Nothing about the
 * organization is here: its name, time zone and the rest are settings (OPS-9).
 *
 * MH_ENVIRONMENT takes Laravel's names: local, testing or production; anything unset is production, so
 * reaching real systems never depends on remembering to say so. The keyring block is the master key and
 * the retired ones, read here and nowhere else; Laravel's own key is derived from it
 * (App\Support\Secrets\FrameworkKeys), and key:generate is never used.
 */

declare(strict_types=1);

use App\Support\Secrets\FrameworkKeys;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

$masterKey = env('MH_ENCRYPTION_KEY');
$masterKey = is_string($masterKey) ? $masterKey : null;
$retiredMasterKeys = env('MH_ENCRYPTION_KEY_PREVIOUS');
$retiredMasterKeys = is_string($retiredMasterKeys) ? $retiredMasterKeys : null;

return [
    'name' => 'MakerHome',
    'env' => env('MH_ENVIRONMENT', 'production'),
    'debug' => env('MH_ENVIRONMENT') === 'local',
    'url' => env('MH_SERVER_URL', 'http://localhost'),
    'asset_url' => null,
    // Stored and computed in UTC; shown in the organization's time zone, which is a setting.
    'timezone' => 'UTC',
    'locale' => 'en',
    'fallback_locale' => 'en',
    'faker_locale' => 'en_US',
    'cipher' => 'AES-256-CBC',
    'keyring' => [
        'master_key' => $masterKey,
        'retired_master_keys' => $retiredMasterKeys,
    ],
    'key' => FrameworkKeys::current($masterKey),
    'previous_keys' => FrameworkKeys::previous($masterKey, $retiredMasterKeys),
    'maintenance' => [
        'driver' => 'file',
    ],
    'providers' => ServiceProvider::defaultProviders()->toArray(),
    'aliases' => Facade::defaultAliases()->toArray(),
];
