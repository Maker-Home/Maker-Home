<?php

/*
 * The application's own wiring, from the environment (docs/design.md SEC-4). Nothing about the
 * organization is here: its name, time zone and the rest are settings (OPS-9).
 *
 * MH_ENVIRONMENT takes Laravel's names: local, testing or production; anything unset or unknown is
 * production, so reaching real systems never depends on remembering to say so (App\Enums\EnvironmentName,
 * the one reader of the value). The keyring block is the master key and the retired ones, read here and
 * nowhere else; Laravel's own key is derived from it (App\Support\Secrets\FrameworkKeys), and
 * key:generate is never used.
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use App\Support\Secrets\FrameworkKeys;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

$environment = env('MH_ENVIRONMENT');
$environment = EnvironmentName::fromVariable(is_string($environment) ? $environment : null);
$masterKey = env('MH_ENCRYPTION_KEY');
$masterKey = is_string($masterKey) ? $masterKey : null;
$retiredMasterKeys = env('MH_ENCRYPTION_KEY_PREVIOUS');
$retiredMasterKeys = is_string($retiredMasterKeys) ? $retiredMasterKeys : null;
$operatorHost = env('MH_OPERATOR_HOST');
$operatorAccount = env('MH_OPERATOR_ACCOUNT');

return [
    'name' => 'MakerHome',
    'env' => $environment->value,
    'debug' => $environment === EnvironmentName::Local,
    'url' => env('MH_SERVER_URL', 'http://localhost'),
    'asset_url' => null,
    // Stored and computed in UTC; shown in the organization's time zone, which is a setting.
    'timezone' => 'UTC',
    'locale' => 'en',
    'fallback_locale' => 'en',
    'cipher' => 'AES-256-CBC',
    'keyring' => [
        'master_key' => $masterKey,
        'retired_master_keys' => $retiredMasterKeys,
    ],
    // Where a command was run from, for a write from the command line (OPS-31): whether this process runs
    // in the server's container, which the image marks with a file (dev/Dockerfile) and no caller's exec
    // can supply, and the host and the account at the terminal that mh states there. Outside the
    // container the stated ones are ignored (App\Services\Audit\SystemOperatorFacts).
    'operator' => [
        'in_server_container' => is_file('/etc/makerhome/serverContainer'),
        'host' => is_string($operatorHost) ? $operatorHost : null,
        'account' => is_string($operatorAccount) ? $operatorAccount : null,
    ],
    'key' => FrameworkKeys::current($masterKey),
    'previous_keys' => FrameworkKeys::previous($masterKey, $retiredMasterKeys),
    'maintenance' => [
        'driver' => 'file',
    ],
    'providers' => ServiceProvider::defaultProviders()->toArray(),
    'aliases' => Facade::defaultAliases()->toArray(),
];
