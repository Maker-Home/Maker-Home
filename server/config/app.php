<?php

/*
 * The application's own wiring, from the environment (SEC-4). Nothing about the organization is here:
 * its name, time zone and the rest are settings (OPS-9).
 *
 * MH_ENVIRONMENT takes Laravel's names: local, testing or production; anything unset or unknown is
 * production, so reaching real systems never depends on remembering to say so (App\Enums\EnvironmentName,
 * the one reader of the value). The keyring block is the master key and the retired ones, read here and
 * nowhere else; Laravel's own key is derived from it (App\Support\Secrets\FrameworkKeys), and key:generate
 * is never used. Replacing the master key (SEC-64, SEC-29, OPS-30) is the procedure of
 * production/replacingTheMasterKey.md; every store of values kept under the master key is registered with
 * the command that encrypts them again, mh oneoff reencrypt-secrets, so that the procedure covers all of
 * them. What a replacement ends, by design, and nothing brings back: every refresh token and one-time code
 * of the OAuth server, whose own encryption names no key version (SEC-64), so each client signs its people
 * in again; the id derived from the master key of a plugin with no record, which no record keeps; the
 * fingerprint of every sign-in address, made under a key derived from the master key, so every count kept
 * by address starts again and every browser is a stranger to the addresses it signed in with; the browser
 * sessions of the sign-in pages, which Laravel's key protects; and every cursor of a list handed out
 * before. A task about a stored log line or a security event is named by an id stored with the line or
 * the count, so it stays with it; a passkey made after the replacement carries a handle made under the
 * new key, and every passkey still verifies; access tokens are signed by the token pair, not the master
 * key, and go on until they run out. Replacing one derived key alone raises that purpose's version in the
 * code that declares it (App\Support\Secrets\KeyPurpose) and runs the same command with the master key's
 * version as it is. The token signing pair is replaced by mh signIn make-signing-key --replace, and the
 * backup key as config/backups.php says.
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use App\Support\Search\SearchEngineConfiguration;
use App\Support\Secrets\FrameworkKeys;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

$environmentVariable = env('MH_ENVIRONMENT');
$environmentVariable = is_string($environmentVariable) ? $environmentVariable : null;
$environment = EnvironmentName::fromVariable($environmentVariable);
$masterKey = env('MH_ENCRYPTION_KEY');
$masterKey = is_string($masterKey) ? $masterKey : null;
$retiredMasterKeys = env('MH_ENCRYPTION_KEY_PREVIOUS');
$retiredMasterKeys = is_string($retiredMasterKeys) ? $retiredMasterKeys : null;
$operatorHost = env('MH_OPERATOR_HOST');
$operatorAccount = env('MH_OPERATOR_ACCOUNT');
$secondDevelopmentAddress = env('MH_DEV_SECOND_ADDRESS');
$serverCertificate = env('MH_SERVER_CERTIFICATE');
$searchEngine = SearchEngineConfiguration::fromValues(env('MH_SEARCH_HOSTNAME'), env('MH_SEARCH_PORT'), env('MH_SEARCH_KEY'));

return [
    'name' => 'MakerHome',
    'env' => $environment->value,
    // The variable exactly as set, null when unset: a write to an outside system's own records is made only where it is exactly production (OPS-6, MIG-42).
    'environment_variable' => $environmentVariable,
    'debug' => $environment === EnvironmentName::Local,
    'url' => env('MH_SERVER_URL', 'http://localhost'),
    'asset_url' => null,
    // The file of the server's own certificate (PEM), as the web server shows it, or null where it is not
    // set. A key just made carries its fingerprint where it is self-signed, for a device to pin
    // (HW-4, App\Services\IntegrationKeys\ServerCertificate).
    'server_certificate' => is_string($serverCertificate) && $serverCertificate !== '' ? $serverCertificate : null,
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
    // container the stated ones are ignored (App\Services\Audit\SystemOperatorDetails).
    'operator' => [
        'in_server_container' => is_file('/etc/makerhome/serverContainer'),
        'host' => is_string($operatorHost) ? $operatorHost : null,
        'account' => is_string($operatorAccount) ? $operatorAccount : null,
    ],
    // A development site's second address (dev/README.md), which compose.override.yml gives the server's
    // container alone; the first is the host of the server's own address. Never set in production
    // (App\Support\Dev\DevelopmentSite).
    'development' => [
        'second_address' => is_string($secondDevelopmentAddress) ? $secondDevelopmentAddress : null,
    ],
    // The services of the system's own arrangement that the server may reach (SEC-65): its
    // search engine, as host:port from the same variables as config/search.php, or nothing where search
    // is not set up (App\Services\Integrations\CheckedOwnServiceHttp).
    'own_services' => $searchEngine === null ? [] : [$searchEngine->ownService()],
    'key' => FrameworkKeys::current($masterKey),
    'previous_keys' => FrameworkKeys::previous($masterKey, $retiredMasterKeys),
    'maintenance' => [
        'driver' => 'file',
    ],
    'providers' => ServiceProvider::defaultProviders()->toArray(),
    'aliases' => Facade::defaultAliases()->toArray(),
];
