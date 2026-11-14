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
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\ReencryptionSurvey;
use App\Support\Settings\StoredSecret;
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
 * then walks every store and lists what it would encrypt again with the keys that made it, one value a
 * row while they are few and a count for each store and set of keys past that, and changes nothing in a
 * dry run. The walk reads each store a chunk at a time and keeps counts, so a store of any size is never
 * held in memory.
 *
 * A write run encrypts them again through the audit path, as the command line acting for the person
 * named, who must hold the global admin permission, committing a batch of values at a time
 * ({@see BATCH}): a store holds a lock for each value until its transaction ends, and the database's
 * table of locks, shared by every connection, holds a few thousand. Each value is read again under its
 * store's lock, so one changed meanwhile is encrypted as it is now. A value that no key this process
 * holds can decrypt stops the run: its batch is rolled back, the batches before it stay committed under
 * the current keys, which read them, and the run fails; a run once the value is mended carries on where
 * this one stopped. Any other failure, a lock not taken in time or the database's, stops the run the same
 * way and is shown in its own words. The token signing pair is a file, sealed again in its own batch. A
 * write run then walks every store again, and only that walk says whether anything is left under an old
 * key.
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
    /** How many values one transaction encrypts again. */
    public const int BATCH = 200;

    /** How many values are named one by one in a table; past it they are counted. */
    public const int LISTED = 100;

    /** How many values this run has encrypted again in batches already committed. */
    private int $committed = 0;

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
     * Walk every store for what it keeps under old keys.
     *
     * @throws UnreadableSecret When a stored value is not in the encrypted form.
     */
    private function survey(): ReencryptionSurvey
    {
        $survey = new ReencryptionSurvey(self::LISTED);
        foreach ($this->stores->all() as $store) {
            $covered = $store->canReencrypt();
            foreach ($store->underOldKeys() as $secret) {
                $survey->add($store->name(), $covered, $secret);
            }
        }

        return $survey;
    }

    /**
     * Encrypt again every value one store keeps under old keys, a batch to a transaction, as its walk
     * gives them, counting each batch once it is committed.
     *
     * @param  ReencryptableStore  $store  A store that can encrypt again.
     *
     * @throws UnreadableSecret When a value does not decrypt; the batches before it stay committed.
     */
    private function reencryptStore(ReencryptableStore $store): void
    {
        $batch = [];
        foreach ($store->underOldKeys() as $secret) {
            $batch[] = $secret;
            if (count($batch) === self::BATCH) {
                $this->commitBatch($store, $batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->commitBatch($store, $batch);
        }
    }

    /**
     * Encrypt one batch again in one transaction, and count what it changed once it is committed: a
     * value gone meanwhile, or encrypted again already, is not counted.
     *
     * @param  ReencryptableStore  $store  The store.
     * @param  list<StoredSecret>  $batch  Its values.
     *
     * @throws UnreadableSecret When a value does not decrypt; the batch is rolled back.
     */
    private function commitBatch(ReencryptableStore $store, array $batch): void
    {
        $this->committed += $this->connections->connection()->transaction(static function () use ($store, $batch): int {
            $changed = 0;
            foreach ($batch as $secret) {
                $changed += $store->reencrypt($secret) ? 1 : 0;
            }

            return $changed;
        });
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

        $survey = $this->survey();
        [$headers, $rows] = $survey->coveredTable();
        if ($survey->coveredCounted()) {
            $this->line("Under an old key: {$survey->coveredCount()} values, too many to name one by one.");
        }
        $written = $this->confirmChanges($run, $headers, $rows);
        if ($written) {
            $this->committed = 0;
            try {
                foreach ($this->stores->all() as $store) {
                    if ($store->canReencrypt()) {
                        $this->reencryptStore($store);
                    }
                }
            } catch (UnreadableSecret $unreadable) {
                $this->error("A value does not decrypt with the keys this process holds ({$unreadable->getMessage()}). The run stopped there: "
                    ."{$this->committed} values were encrypted again before it and are kept, and its batch was rolled back. Keep every retired key in the environment.");

                return self::FAILURE;
            }
            $this->info("Encrypted again: {$this->committed}.");
            $survey = $this->survey();
        }
        if ($survey->uncoveredCount() > 0) {
            $this->error('Not covered: '.$survey->uncoveredCount().' values are still encrypted under an old key, and this command cannot encrypt them again yet. Keep the retired key in the environment.');
            [$uncoveredHeaders, $uncoveredRows] = $survey->uncoveredTable();
            $this->table($uncoveredHeaders, $uncoveredRows);

            return self::FAILURE;
        }
        if ($survey->coveredCount() > 0) {
            if (! $written) {
                return self::SUCCESS;
            }
            $this->error("Still under an old key when the stores were read again: {$survey->coveredCount()} values. Keep the retired key in the environment and run again.");

            return self::FAILURE;
        }
        if ($retired === []) {
            $this->info('Nothing the stores keep is under a key but the current ones. This process holds no retired master key, so it can say nothing about one leaving the environment.');

            return self::SUCCESS;
        }
        $this->info('Nothing the stores keep is under a retired key now. Retired master key version '.implode(', ', $retired).' can leave MH_ENCRYPTION_KEY_PREVIOUS once every server process has been made again from the environment on version '.$current.' (config/app.php, step 4).');

        return self::SUCCESS;
    }
}
