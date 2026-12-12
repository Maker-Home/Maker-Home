<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Contracts\NamedLock;
use App\Contracts\Settings\ReencryptableStore;
use App\Models\People\Person;
use App\Services\Settings\KeyReplacementAdmins;
use App\Services\Settings\ProcessMasterKeys;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\ProcessMasterKey;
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
 * (a service restarted rather than made again, so it still reads the old environment) runs on a lower
 * version than the one given: the run is refused, nothing is listed and nothing is said about a retired
 * key leaving. A version given below the one this process runs on is not the environment's current one,
 * and is refused as that. Only one run goes at a time: a second is refused while the first holds its
 * lock.
 *
 * It then walks every store and lists what it would encrypt again with the keys that made it, one value
 * a row while they are few and a count for each store and set of keys past that, and changes nothing in a
 * dry run. A value that names a master key this process does not hold is counted by its version: nothing
 * here can read it. A value not in the encrypted form is named by its store and id, and the walk goes on.
 * The walk reads each store a chunk at a time and keeps counts, so a store of any size is never held in
 * memory.
 *
 * A write run encrypts them again through the audit path, as the command line acting for the person
 * named, who must hold the global admin permission. It commits a batch of values at a time ({@see BATCH}),
 * since a store holds a lock for each value until its transaction ends and the database's table of locks,
 * shared by every connection, holds a few thousand; a batch takes its locks in the order of their names.
 * Each value is read again under its store's lock, so one changed meanwhile is encrypted as it is now, and
 * each is encrypted inside a savepoint of its own: a value that no key this process holds can decrypt is
 * rolled back alone, listed with its store and id, and the run goes on to every value and store after it.
 * Any other failure, a lock not taken in time or the database's, stops the run and is shown in its own
 * words; the batches committed before it are kept, and a run again goes on from what is left. The token
 * signing pair is a file, sealed again in its own batch. A write run then walks every store again, and
 * only that walk says whether anything is left under an old key.
 *
 * This process runs in the server's own container, whose web server it shares; every worker and scheduler
 * says which master key it encrypts under as it runs ({@see ProcessMasterKeys}), and they are read after
 * the last walk, so one that started or first spoke during a long write run is seen. Every one heard
 * from is listed with its key, for the operator to compare with the containers running. The run fails
 * while one is on another version, since what it writes after the last walk is lost once that key
 * leaves; while no scheduler or no worker was heard from on the version given, since silence proves
 * nothing; and while the table they say it in is missing.
 *
 * Every store of values kept under the master key is registered and encrypts its values again: the
 * settings, plugin settings and stores, authenticator secrets, webhook signing secrets, the token signing
 * pair, the audit trail's kept-apart values, the kept idempotent answers, the stored files' own keys, the
 * kept incoming calls and the saved payment methods' tokens. A store whose part could only count its
 * values would have them listed as not covered, and the run, dry or not, would end in failure, because
 * the retired key still decrypts them. A run, dry or not, ends in failure while the processes do not let
 * a key leave, a value names a master key this process does not hold, a value is not in the encrypted
 * form, or a value did not decrypt. Only a run on the expected version, holding a retired key, that ends
 * with none of those and nothing left under any key but the current ones says that the retired versions
 * can leave the environment; a process that holds no retired key says it can say nothing about one. The
 * steps of a replacement are in the header of config/app.php: this dry run, after the retired key has
 * left and every process has been made again, is the last act before its sealed copy may be destroyed.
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

    /** The lock one run holds from start to end, so a second waits for nothing and is refused. */
    public const string RUN_LOCK = 'settings.reencryptSecrets';

    /** How many values this run has encrypted again in batches already committed. */
    private int $committed = 0;

    /** @var list<list<string>> The values this run could not decrypt, as store, value and why; the first {@see LISTED}. */
    private array $unreadable = [];

    /** How many values this run could not decrypt. */
    private int $unreadableCount = 0;

    /**
     * @param  ReencryptableStores  $stores  Every place values are kept encrypted.
     * @param  ConnectionResolverInterface  $connections  The database, for the run's transactions.
     * @param  Keyring  $keyring  The master keys this process holds; made at the first use, so listing the commands needs no key.
     * @param  KeyReplacementAdmins  $admins  Whom a write may be made for: a system admin.
     * @param  ProcessMasterKeys  $processes  The master key each worker and scheduler says it encrypts under.
     * @param  NamedLock  $locks  The run's own lock.
     */
    public function __construct(
        private readonly ReencryptableStores $stores,
        private readonly ConnectionResolverInterface $connections,
        private readonly Keyring $keyring,
        private readonly KeyReplacementAdmins $admins,
        private readonly ProcessMasterKeys $processes,
        private readonly NamedLock $locks,
    ) {
        parent::__construct();
    }

    /**
     * Walk every store for what it keeps under old keys. A value not in the encrypted form is counted as
     * under an old key and noted by its store and id, since nothing can read it.
     */
    private function survey(): ReencryptionSurvey
    {
        $survey = new ReencryptionSurvey(self::LISTED);
        foreach ($this->stores->all() as $store) {
            $covered = $store->canReencrypt();
            foreach ($store->listUnderOldKeys() as $secret) {
                $survey->add($store->name(), $covered, $secret);
                try {
                    if (! $this->keyring->holdsMasterKeyOf($secret->keys)) {
                        $survey->addNotHeld($this->keyring->masterVersionOf($secret->keys));
                    }
                } catch (UnreadableSecret $damaged) {
                    $survey->addDamaged($store->name(), $secret->id, $damaged->getMessage());
                }
            }
        }

        return $survey;
    }

    /**
     * Encrypt again every value one store keeps under old keys, a batch to a transaction, as its walk
     * gives them, counting each batch once it is committed.
     *
     * @param  ReencryptableStore  $store  A store that can encrypt again.
     */
    private function reencryptStore(ReencryptableStore $store): void
    {
        $batch = [];
        foreach ($store->listUnderOldKeys() as $secret) {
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
     * Encrypt one batch again in one transaction, its locks taken in the order of their names and each
     * value in a savepoint of its own, and count what it changed once it is committed: a value gone
     * meanwhile, or encrypted again already, is not counted. A value that does not decrypt is rolled back
     * alone and noted, and the batch goes on.
     *
     * @param  ReencryptableStore  $store  The store.
     * @param  list<StoredSecret>  $batch  Its values.
     */
    private function commitBatch(ReencryptableStore $store, array $batch): void
    {
        usort($batch, static fn (StoredSecret $first, StoredSecret $second): int => strcmp($first->lockName, $second->lockName));
        $connection = $this->connections->connection();
        $unreadable = [];
        $changed = $connection->transaction(static function () use ($store, $batch, $connection, &$unreadable): int {
            $changed = 0;
            foreach ($batch as $secret) {
                try {
                    $changed += $connection->transaction(static fn (): bool => $store->reencrypt($secret)) ? 1 : 0;
                } catch (UnreadableSecret $notRead) {
                    $unreadable[] = [$store->name(), $secret->id, $notRead->getMessage()];
                }
            }

            return $changed;
        });
        $this->committed += $changed;
        foreach ($unreadable as $row) {
            $this->unreadableCount++;
            if (count($this->unreadable) < self::LISTED) {
                $this->unreadable[] = $row;
            }
        }
    }

    /**
     * Refuse to write for a person who is not a system admin: replacing the master key is theirs (SEC-29).
     *
     * @param  Person  $person  The person named with `--for`.
     */
    #[\Override]
    protected function refuseFor(Person $person): ?string
    {
        return $this->admins->refusalFor($person);
    }

    /**
     * Say which keys this process holds, list the values under old keys and, when told to, encrypt again
     * those it covers, holding the run's lock throughout.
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
            if (preg_match('/^[1-9][0-9]*$/', $expected) === 1 && (int) $expected < $current) {
                $this->error("Version {$expected} is not the master key the environment now carries: this process runs on version {$current}, the one in MH_ENCRYPTION_KEY. "
                    .'Give the version of that key, the number before its colon, and run this again. Nothing was done.');

                return self::FAILURE;
            }
            $this->error("This process runs on master key version {$current}, not {$expected}: it was made before the environment was changed. "
                .'Make every server process again from the environment (docker compose up -d --force-recreate, config/app.php step 2) and run this again. Nothing was done.');

            return self::FAILURE;
        }
        if (! $this->locks->acquireForSession(self::RUN_LOCK, 0)) {
            $this->error('Another run of this command is at work. Nothing was done; run this again once it has ended.');

            return self::FAILURE;
        }
        try {
            return $this->walk($run, $current, $retired);
        } finally {
            $this->locks->releaseForSession(self::RUN_LOCK);
        }
    }

    /**
     * The run itself, under its lock.
     *
     * @param  OneOffRun  $run  The run.
     * @param  int  $current  The master key's version this process runs on, the one expected.
     * @param  list<int>  $retired  The retired versions it holds.
     */
    private function walk(OneOffRun $run, int $current, array $retired): int
    {
        $survey = $this->survey();
        [$headers, $rows] = $survey->coveredTable();
        if ($survey->coveredCounted()) {
            $this->line("Under an old key: {$survey->coveredCount()} values, too many to name one by one.");
        }
        $written = $this->confirmChanges($run, $headers, $rows);
        if ($written) {
            $this->committed = 0;
            $this->unreadable = [];
            $this->unreadableCount = 0;
            foreach ($this->stores->all() as $store) {
                if ($store->canReencrypt()) {
                    $this->reencryptStore($store);
                }
            }
            $this->info("Encrypted again: {$this->committed}.");
            if ($this->unreadableCount > 0) {
                $this->error("Not read: {$this->unreadableCount} values do not decrypt with the keys this process holds. Each was left as it was, and every other value went on. "
                    .'Put back the key a value names and run this again. Only where that key is lost for good, remove a kept-apart value or a kept answer with mh oneoff remove-unreadable-value, which refuses a value under a key this process does not hold unless it is told with --key-lost=<version> that the key is lost. Keep every retired key in the environment.');
                $this->table(['Store', 'Value', 'Why'], $this->unreadable);
            }
            $survey = $this->survey();
        }
        $damaged = $survey->damagedCount();
        if ($damaged > 0) {
            $this->error("Not in the encrypted form: {$damaged} values. Nothing can read them, and each stops a retired key from leaving. Each is named by its store and id below; the store's own records say where it came from.");
            $this->table(['Store', 'Value', 'Why'], $survey->damaged());
        }
        $notHeld = $survey->notHeld();
        if ($notHeld !== []) {
            $named = implode(', ', array_map(static fn (int $version, int $count): string => "{$count} under version {$version}", array_keys($notHeld), $notHeld));
            $this->error('Under a master key this process does not hold: '.array_sum($notHeld)." values ({$named}). Nothing here can read them: a process still on that key wrote them after the last walk, or the key left too soon. "
                .'Put the key back in MH_ENCRYPTION_KEY_PREVIOUS, make every server process again, run the write run, and keep the sealed copy of the key.');
        }
        // Read after the last walk, so a worker that started or first spoke during a long run is seen.
        $processesHold = ! $this->processesChecked($current);
        $failed = $processesHold || $damaged > 0 || $notHeld !== [] || $this->unreadableCount > 0;
        if ($survey->uncoveredCount() > 0) {
            $this->error('Not covered: '.$survey->uncoveredCount().' values are still encrypted under an old key, and this command cannot encrypt them again yet. Keep the retired key in the environment.');
            [$uncoveredHeaders, $uncoveredRows] = $survey->uncoveredTable();
            $this->table($uncoveredHeaders, $uncoveredRows);

            return self::FAILURE;
        }
        if ($survey->coveredCount() > 0) {
            if (! $written) {
                return $failed ? self::FAILURE : self::SUCCESS;
            }
            $this->error("Still under an old key when the stores were read again: {$survey->coveredCount()} values. Keep the retired key in the environment and run again.");

            return self::FAILURE;
        }
        if ($failed) {
            return self::FAILURE;
        }
        if ($retired === []) {
            $this->info('Nothing the stores keep is under a key but the current ones. This process holds no retired master key, so it can say nothing about one leaving the environment.');

            return self::SUCCESS;
        }
        $this->info('Nothing the stores keep is under a retired key now, and no worker or scheduler heard from lately is on one. Retired master key version '.implode(', ', $retired).' can leave MH_ENCRYPTION_KEY_PREVIOUS once every server process has been made again from the environment on version '.$current.' (config/app.php, step 4). Compare the processes listed above with the containers running (docker compose ps): one running and not listed has not said its key.');

        return self::SUCCESS;
    }

    /**
     * Read which master key every worker and scheduler says it holds, list each one heard from, and say
     * whether they let a retired key leave: they do not while the table is missing, while one is on
     * another version than the one expected, or while no scheduler or no worker was heard from on it.
     *
     * @param  int  $current  The version every process should be on.
     * @return bool Whether they let it leave.
     */
    private function processesChecked(int $current): bool
    {
        $heard = $this->processes->heard();
        if ($heard === null) {
            $this->error('The table in which every worker and scheduler says its master key is missing, so nothing says which key any of them holds. Apply the pending migrations (mh db upgrade) and run this again; until then keep every retired key in the environment.');

            return false;
        }
        $this->line('Workers and schedulers heard from: '.count($heard).'.');
        $this->table(['Process', 'Job queue connection', 'Master key', 'Last heard from'], array_map(static fn (ProcessMasterKey $process): array => [
            $process->process, $process->connection ?? '', 'version '.$process->masterVersion, $process->seenAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ], $heard));
        $elsewhere = array_values(array_filter($heard, static fn (ProcessMasterKey $process): bool => $process->masterVersion !== $current));
        $checked = true;
        if ($elsewhere !== []) {
            $this->error('On another master key: '.count($elsewhere).' processes heard from lately. Each still encrypts under its own key, and what it writes is lost once that key leaves. '
                .'Make each again from the environment (config/app.php step 2) and run this again: every retired key stays in the environment while one is listed, and a row stays until it ages out, whether its process stopped or not.');
            $checked = false;
        }
        foreach (['scheduler', 'worker'] as $type) {
            if (array_filter($heard, static fn (ProcessMasterKey $process): bool => $process->type === $type && $process->masterVersion === $current) === []) {
                $this->error("No {$type} was heard from on master key version {$current}. A {$type} says its key as it runs: start every server service from the environment (config/app.php step 2), wait a minute, and run this again.");
                $checked = false;
            }
        }

        return $checked;
    }
}
