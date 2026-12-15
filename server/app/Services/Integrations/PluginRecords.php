<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Integrations\PluginState;
use App\Models\Integrations\PluginRecord;
use App\Services\Ledger\Ledger;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Audit\Actor;
use App\Support\Integrations\FoundPlugin;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginManifest;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;

/**
 * The plugins' records (docs/design.md INT-15, SEC-25): the one place they are made, read and changed.
 * A record is made the first time an admin changes its plugin, inside that operation's transaction,
 * under the id the plugin was listed under. While the table's migration is pending no plugin has a
 * record, so the folders are still listed.
 *
 * A record keeps the manifest its plugin runs with (SEC-25): its version, its fingerprint, and the keys of
 * the abilities and the services it names. It keeps them from the first time an admin gives the plugin a
 * state it is handed in, and from then on, each time the registry meets another manifest in the folder, it
 * keeps that one, by the system ({@see keepManifest()}), so the audit trail holds each change once, with
 * the version and the keys before and after. Nothing waits for an admin to accept it.
 */
final readonly class PluginRecords
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** How long making a plugin's record waits for another to finish making it, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** What the audit trail names as the cause of keeping a plugin's changed manifest. */
    public const string MANIFEST_CHANGED_CAUSE = 'plugins.manifestChanged';

    /**
     * @param  NamedLock  $locks  Keeps two first changes of one plugin from making two records.
     * @param  AfterTransactions  $after  Keeps a changed manifest once the caller's transaction has ended.
     * @param  ActorContext  $actors  Sets the system as the actor that keeps it.
     * @param  ConnectionResolverInterface  $connections  The database it is kept in.
     */
    public function __construct(
        private NamedLock $locks,
        private AfterTransactions $after,
        private ActorContext $actors,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Every record, by plugin name.
     *
     * @return array<string, PluginRecord>
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function byName(): array
    {
        try {
            $records = PluginRecord::query()->get();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return [];
            }

            throw $exception;
        }
        $byName = [];
        foreach ($records as $record) {
            $byName[$record->name] = $record;
        }

        return $byName;
    }

    /**
     * The records of the plugins named by their row keys, read in one statement, by row key; a key with no
     * record is left out.
     *
     * @param  list<int>  $recordIds  The records' row keys.
     * @return array<int, PluginRecord>
     */
    public function byId(array $recordIds): array
    {
        $byId = [];
        foreach (PluginRecord::query()->whereIn('id', array_values(array_unique($recordIds)))->get() as $record) {
            $byId[$record->id] = $record;
        }

        return $byId;
    }

    /**
     * Every record's public id, by its row key.
     *
     * @return array<int, PublicId>
     */
    public function publicIds(): array
    {
        $ids = [];
        foreach ($this->byName() as $record) {
            $ids[$record->id] = $record->publicId();
        }

        return $ids;
    }

    /**
     * The state a plugin's record holds now, read from the table, not from what a caller read before.
     *
     * @param  int  $recordId  The record's row key.
     * @return ?PluginState Null when there is no such record.
     */
    public function stateNow(int $recordId): ?PluginState
    {
        return PluginRecord::query()->whereKey($recordId)->first()?->state;
    }

    /**
     * Whether a plugin is on, read under a shared lock of its record's row that the caller's transaction
     * holds until it ends (docs/design.md INT-15): the one call a write makes before it records something
     * that depends on the plugin, such as a refund, a charge, a stored file or a saved method under way. A
     * change of the plugin's state locks the same row for update before its checks
     * ({@see lockForStateChange()}), so the two never cross: a write that comes second waits for the change
     * and then reads the plugin off, and a change that comes second waits for the write and then finds what
     * it recorded. Two writes that hold the row at once do not wait on each other. The row stands outside
     * the order of the money locks ({@see Ledger}): nothing that holds it for update
     * asks for another lock or row, so a write takes it first in its own transaction, before the rows it
     * writes, and calls no outside service while it holds it. PostgreSQL's row locks do the holding.
     *
     * @param  int  $pluginRecordId  The record's row key.
     * @return bool False for a plugin that is off, or a record that is not there.
     *
     * @throws \LogicException Outside a transaction, where the lock would end with the read.
     */
    public function isOnForTransaction(int $pluginRecordId): bool
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A plugin is held on inside the transaction of the write that depends on it.');
        }

        return PluginRecord::query()->whereKey($pluginRecordId)->sharedLock()->first()?->state === PluginState::InUse;
    }

    /**
     * Lock a plugin's record for update until the caller's transaction ends, before a change of its state
     * asks what depends on it, so no write that holds it on ({@see isOnForTransaction()}) is between its
     * check and its commit.
     *
     * @param  int  $recordId  The record's row key.
     */
    public function lockForStateChange(int $recordId): void
    {
        PluginRecord::query()->whereKey($recordId)->lockForUpdate()->first();
    }

    /**
     * The moment a plugin's record last changed, which each change of its state, its settings or the
     * manifest it keeps moves, read from the table.
     *
     * @param  int  $recordId  The record's row key.
     * @return ?string The moment in ISO 8601, UTC; null when there is no such record.
     */
    public function changedAt(int $recordId): ?string
    {
        return PluginRecord::query()->whereKey($recordId)->first()?->updated_at->utc()->toIso8601ZuluString('microsecond');
    }

    /**
     * The plugin's record, made off if it has none. The caller is inside the operation's transaction,
     * with its actor set.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return PluginRecord|Refusal A refusal with code `unavailable` when another first change of it
     *                              holds it past the wait.
     */
    public function ensure(InstalledPlugin $plugin): PluginRecord|Refusal
    {
        if ($plugin->recordId !== null) {
            return PluginRecord::query()->findOrFail($plugin->recordId);
        }
        if (! $this->locks->acquireForTransaction('plugins.record:'.$plugin->name(), self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, "Another change of the {$plugin->name()} plugin is still being made. Try again shortly.", 'Another first change of the plugin held its record past the wait.');
        }
        $record = PluginRecord::query()->where('name', $plugin->name())->first();
        if ($record !== null) {
            return $record;
        }
        $record = new PluginRecord(['public_id' => $plugin->id->value, 'name' => $plugin->name(), 'state' => PluginState::Off]);
        $record->save();

        return $record;
    }

    /**
     * Give a plugin's record a state, and, the first time it is given one it is handed in, the manifest
     * in its folder now to keep. The caller is inside the operation's transaction, with its actor set.
     *
     * @param  PluginRecord  $record  The record.
     * @param  PluginState  $state  The state.
     * @param  InstalledPlugin  $plugin  The plugin, with its folder as it is now.
     * @return bool Whether the record changed: false for the state it had.
     */
    public function changeState(PluginRecord $record, PluginState $state, InstalledPlugin $plugin): bool
    {
        $record->state = $state;
        if ($state === PluginState::InUse && $record->manifest_hash === null) {
            self::keep($record, $plugin->manifest, $plugin->manifestHash);
        }
        if (! $record->isDirty()) {
            return false;
        }
        $record->save();

        return true;
    }

    /**
     * Keep the manifest found in a plugin's folder on its record, where the record keeps another: the
     * change is written by the system, once the caller's transaction has ended, in a transaction of its
     * own, so it is in the audit trail by itself and stands whatever becomes of the caller's work. The
     * record is read again under its lock first, so where two processes meet the same change at once, or
     * one meets it again, it is kept and recorded once.
     *
     * @param  PluginRecord  $record  The record, as the caller read it, which keeps a manifest.
     * @param  FoundPlugin  $found  The plugin's folder as it is now.
     */
    public function keepManifest(PluginRecord $record, FoundPlugin $found): void
    {
        $recordId = $record->id;
        $this->after->run(function () use ($recordId, $found): void {
            $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::MANIFEST_CHANGED_CAUSE);
            $this->actors->actingAs($system, fn (): bool => $this->connections->connection()->transaction(static function () use ($recordId, $found): bool {
                $kept = PluginRecord::query()->whereKey($recordId)->lockForUpdate()->first();
                if ($kept === null || $kept->manifest_hash === null || $kept->manifest_hash === $found->manifestHash) {
                    return false;
                }
                self::keep($kept, $found->manifest, $found->manifestHash);

                return $kept->save();
            }));
        });
    }

    /**
     * Set the manifest a record keeps: its version, its fingerprint and the keys of what it names.
     *
     * @param  PluginRecord  $record  The record.
     * @param  PluginManifest  $manifest  The manifest.
     * @param  string  $hash  The SHA-256 of its text, in hex.
     */
    private static function keep(PluginRecord $record, PluginManifest $manifest, string $hash): void
    {
        $record->manifest_version = $manifest->version;
        $record->manifest_hash = $hash;
        $record->manifest_abilities = self::keys(array_map(static fn (\BackedEnum $ability): string => (string) $ability->value, $manifest->abilities));
        $record->manifest_services = self::keys($manifest->services);
    }

    /**
     * Keys as a record keeps them: in order, each once, apart by a comma and a space, so a change is read
     * by its keys before and after. None is the empty text.
     *
     * @param  list<string>  $keys  The keys.
     */
    private static function keys(array $keys): string
    {
        $keys = array_unique($keys);
        sort($keys, SORT_STRING);

        return implode(', ', $keys);
    }
}
