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
 *
 * Replacing the master key (docs/design.md SEC-64, SEC-29, OPS-30), one step after another. On a
 * production host the same steps are written as exact commands in production/README.md, under Replacing
 * the master key; the compose commands below are given for that arrangement.
 *
 * 1. mh config generate-key prints a new key with the next version. Keep a sealed copy of it where the
 *    sealed copy of the old one is kept, off the premises (OPS-30), before it is used.
 * 2. In the environment every server process shares (the server, the workers and the scheduler; on a
 *    production host /etc/makerhome/makerhome.env), put the new key in MH_ENCRYPTION_KEY and move the old
 *    one into MH_ENCRYPTION_KEY_PREVIOUS (comma-separated after any already there). Then make every one
 *    of those processes again, so that each reads the changed environment: docker compose up -d
 *    --force-recreate for the server's services. A restart is not enough, since a container keeps the
 *    environment it was made with. From then on every new value is made under the new key, and every
 *    old one still reads.
 * 3. mh oneoff reencrypt-secrets <new version> first says which master key the process it runs in holds
 *    and refuses to go on when that is not the new version (a process step 2 did not make again). It
 *    lists every worker and scheduler heard from, each with the master key it says as it runs, and fails
 *    while one is on another key, while no scheduler or no worker was heard from on the new version, and
 *    while the table they say it in is missing. A worker's row stays until it ages out, whether its
 *    process stopped or not: for its queue connection's time to hand a job on and a minute (an hour and
 *    two minutes for the long worker), so one made again is listed once more under its new container
 *    until the old row ages out. Compare the list with the containers running (docker compose ps): a
 *    container running and not listed has not said its key. It lists what is still under the old key;
 *    with --dry-run=no and --for=<a system admin's person id> it encrypts all of it again through the
 *    audit path, committing a batch at a time, and reads the processes again after its last walk. A
 *    failed run keeps the batches it committed and is simply run again; a value no key decrypts, or one
 *    not in the encrypted form, is listed with its store and id, left as it was, and the run goes on past
 *    it and fails (put back the key it names; only where that key is lost for good, remove it with mh
 *    oneoff remove-unreadable-value, given --key-lost=<its version>). Every store of values kept under
 *    the master key is registered with it: settings, the plugins' settings and stores, authenticator
 *    secrets, webhook signing secrets, the token signing pair, the audit trail's kept-apart values, the
 *    kept idempotent answers, the stored files' own keys, the kept incoming calls, the key their records
 *    are digested under and the saved payment methods' tokens. Run the dry run once more: it must list
 *    nothing and say that the retired version can leave. Only a run that ends saying so counts.
 * 4. Take the old key out of MH_ENCRYPTION_KEY_PREVIOUS and make every server process again, as at step
 *    2 (docker compose up -d --force-recreate). Then run the dry run, mh oneoff reencrypt-secrets <new
 *    version>, as the last act of this step: it fails, naming the version, when a value names a master key
 *    the process no longer holds (written by a process still on the old key after the last walk), and
 *    while a worker or scheduler still says another key. Until it ends with nothing listed, put the old
 *    key back and go to step 3. A process that still holds a retired key it no longer needs is harmless;
 *    a process that lacks one a stored value names fails loudly on reading that value, and nothing falls
 *    back.
 * 5. Keep the sealed copy of the old key until no kept backup was made before the moment step 4's last
 *    dry run passed, since a backup made before then may hold values under the old key, from a write run
 *    that failed and was run again among them (after the setting backupKeepCount's worth of nights from
 *    that moment, or when the destination lists none made before it). Then destroy it. A server restored
 *    from a backup made before that moment is given the old key's sealed copy in
 *    MH_ENCRYPTION_KEY_PREVIOUS, and step 3 is run again after the restore. The off-server copy of the
 *    audit trail holds no kept-apart value and needs no master key.
 *
 * What a replacement ends, by design, and nothing brings back: every refresh token and one-time code of
 * the OAuth server, whose own encryption names no key version (SEC-64), so each client signs its people
 * in again; the id derived from the master key of a plugin not yet recorded, which no record keeps;
 * from step 2, the fingerprint of every sign-in address, made under a key derived from the master key, so every count
 * kept by address (wrong passwords, emailed links) starts again and every browser is a stranger to the
 * addresses it signed in with;
 * and at step 4, the browser sessions of the sign-in pages, which Laravel's key protects, and every
 * cursor of a list handed out before step 2. A task about a stored log line or a security event
 * is named by an id stored with the line or the count, so its assignment and notes stay with it. A passkey
 * made after the replacement carries a handle made under the new key, and every passkey still verifies.
 * Access tokens are signed by the token pair, not the master key, and go on until they run out.
 *
 * Replacing one derived key alone, where only one purpose is in question: raise that purpose's version
 * in the code that declares it (App\Support\Secrets\KeyPurpose), deploy, and run step 3 with the
 * master key's version as it is. The master key and every other purpose stay as they are, and nothing
 * leaves the environment.
 *
 * Replacing the token signing pair is a step of its own (mh signIn make-signing-key --replace). The
 * backup key is replaced as config/backups.php says.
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
    // (docs/design.md HW-4, App\Services\IntegrationKeys\ServerCertificate).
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
    // The services of the system's own arrangement that the server may reach (docs/design.md SEC-65): its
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
