<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\Permissions\RoleHoldings;
use App\Support\Permissions\PermissionHolding;
use App\Support\Secrets\Keyring;
use App\Support\Settings\ReencryptableStores;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Encrypts again under the current keys what is kept under the master key (docs/design.md SEC-64), for
 * when the master key or a part's derived key is replaced: every value of every re-encryptable store the
 * parts registered ({@see ReencryptableStores}) made under a retired master key (one given in
 * `MH_ENCRYPTION_KEY_PREVIOUS`) or an older version of its purpose.
 *
 * It is given the version of the master key the environment now carries, and first says which master key
 * this process runs on and which retired ones it holds. A process made before the environment changed
 * (a service restarted rather than made again, so it still reads the old environment) runs on another
 * version: the run is refused, nothing is listed and nothing is said about a retired key leaving. It
 * then lists each value it would encrypt again with the keys that made it, and changes nothing in a dry
 * run. A write run changes them all in one transaction, through the audit path, as the command line
 * acting for the person named, who must hold the global admin permission; each value is read again
 * under its store's lock, so one changed meanwhile is encrypted as it is now. A value that no key this
 * process holds can decrypt stops the run: the transaction is rolled back, so no value is changed and no
 * entry written, and the run fails. The token signing pair is a file, sealed again outside the
 * transaction; a run stopped after it leaves the pair under the current key, which reads it.
 *
 * Every store of values kept under the master key is registered and encrypts its values again: the
 * settings, provider settings and stores, authenticator secrets, webhook signing secrets, the token
 * signing pair, the audit trail's kept-apart values and the kept idempotent answers. A store whose part
 * could only count its values would have them listed as not covered, and the run, dry or not, would end
 * in failure, because the retired key still decrypts them. Only a run on the expected version, holding a
 * retired key, that ends with nothing left under any key but the current ones says that the retired
 * versions can leave the environment, and then only once every server process has been made again from
 * it; a process that holds no retired key says it can say nothing about one. The steps of a replacement
 * are in the header of config/app.php.
 *
 *     mh oneoff reencrypt-secrets 8                                  What would be encrypted again, on master key version 8
 *     mh oneoff reencrypt-secrets 8 --dry-run=no --for=<person id>   Encrypt them again
 */
#[Signature('mh:oneoff:reencrypt-secrets {masterVersion : The version of the master key the environment now gives MH_ENCRYPTION_KEY, the number before its colon}')]
#[Description('Encrypt every stored secret again under the current keys')]
final class ReencryptSecretsCommand extends OneOffCommand
{
    /**
     * @param  ReencryptableStores  $stores  Every place values are kept encrypted.
     * @param  ConnectionResolverInterface  $connections  The database, for the run's one transaction.
     * @param  Keyring  $keyring  The master keys this process holds; made at the first use, so listing the commands needs no key.
     * @param  RoleHoldings  $holdings  Who holds the global admin permission, whom a write is made for.
     */
    public function __construct(
        private readonly ReencryptableStores $stores,
        private readonly ConnectionResolverInterface $connections,
        private readonly Keyring $keyring,
        private readonly RoleHoldings $holdings,
    ) {
        parent::__construct();
    }

    /**
     * Refuse to write for a person who is not a system admin: replacing the master key is theirs (SEC-29).
     *
     * @param  Person  $person  The person named with `--for`.
     */
    #[\Override]
    protected function refuseFor(Person $person): ?string
    {
        $admins = array_map(static fn (PermissionHolding $holding): int => $holding->person->id, $this->holdings->holders(Permission::SystemGlobalAdmin));

        return in_array($person->id, $admins, true) ? null : 'the person named holds no role with the global admin permission, and the master key is replaced for a system admin.';
    }

    /**
     * Say which keys this process holds, list the values under old keys and, when told to, encrypt again
     * those it covers.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $current = $this->keyring->currentMasterVersion();
        $retired = $this->keyring->retiredMasterVersions();
        $this->line("Master key in use: version {$current}. Retired master keys held: ".($retired === [] ? 'none' : 'version '.implode(', ', $retired)).'.');
        $expected = (string) $this->argument('masterVersion');
        if ($expected !== (string) $current) {
            $this->error("This process runs on master key version {$current}, not {$expected}: it was made before the environment was changed. "
                .'Make every server process again from the environment (docker compose up -d --force-recreate, config/app.php step 2) and run this again. Nothing was done.');

            return self::FAILURE;
        }

        $rows = [];
        $work = [];
        $uncovered = [];
        foreach ($this->stores->all() as $store) {
            foreach ($store->underOldKeys() as $secret) {
                if ($store->canReencrypt()) {
                    $rows[] = [$store->name(), $secret->id, $secret->keys];
                    $work[] = [$store, $secret];
                } else {
                    $uncovered[] = [$store->name(), $secret->id, $secret->keys];
                }
            }
        }
        $written = $this->confirmChanges($run, ['Store', 'Value', 'Encrypted under'], $rows);
        if ($written) {
            try {
                $changed = $this->connections->connection()->transaction(static function () use ($work): int {
                    $changed = 0;
                    foreach ($work as [$store, $secret]) {
                        /** @var ReencryptableStore $store */
                        $changed += $store->reencrypt($secret) ? 1 : 0;
                    }

                    return $changed;
                });
            } catch (\RuntimeException $failure) {
                $this->error('A value does not decrypt with the keys this process holds ('.$failure->getMessage().'). Nothing was changed: keep every retired key in the environment.');

                return self::FAILURE;
            }
            $this->info("Encrypted again: {$changed}.");
        }
        if ($uncovered !== []) {
            $this->error('Not covered: '.count($uncovered).' values are still encrypted under an old key, and this command cannot encrypt them again yet. Keep the retired key in the environment.');
            $this->table(['Store', 'Value', 'Encrypted under'], $uncovered);

            return self::FAILURE;
        }
        if ($rows !== [] && ! $written) {
            return self::SUCCESS;
        }
        if ($retired === []) {
            $this->info('Nothing the stores keep is under a key but the current ones. This process holds no retired master key, so it can say nothing about one leaving the environment.');

            return self::SUCCESS;
        }
        $this->info('Nothing the stores keep is under a retired key now. Retired master key version '.implode(', ', $retired).' can leave MH_ENCRYPTION_KEY_PREVIOUS once every server process has been made again from the environment on version '.$current.' (config/app.php, step 4).');

        return self::SUCCESS;
    }
}
