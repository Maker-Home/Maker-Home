<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Models\Integrations\ProviderRecord;
use App\Support\Integrations\InstalledProvider;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\QueryException;

/**
 * The providers' records (docs/design.md INT-15, SEC-25): the one place they are made, read and changed.
 * A record is made the first time an admin changes its provider, inside that operation's transaction,
 * under the id the provider was listed under. While the table's migration is pending no provider has a
 * record, so the folders are still listed. Giving a provider a state it is handed in also records the
 * version and the fingerprint of its manifest as accepted (SEC-25).
 */
final readonly class ProviderRecords
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** How long making a provider's record waits for another to finish making it, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  NamedLock  $locks  Keeps two first changes of one provider from making two records.
     */
    public function __construct(private NamedLock $locks) {}

    /**
     * Every record, by provider name.
     *
     * @return array<string, ProviderRecord>
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function byName(): array
    {
        try {
            $records = ProviderRecord::query()->get();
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
     * The state a provider's record holds now, read from the table, not from what a caller read before.
     *
     * @param  int  $recordId  The record's row key.
     * @return ?ProviderState Null when there is no such record.
     */
    public function stateNow(int $recordId): ?ProviderState
    {
        return ProviderRecord::query()->whereKey($recordId)->first()?->state;
    }

    /**
     * The moment a provider's record last changed, which each acceptance of its folder and each change of
     * its state or settings moves, read from the table.
     *
     * @param  int  $recordId  The record's row key.
     * @return ?string The moment in ISO 8601, UTC; null when there is no such record.
     */
    public function changedAt(int $recordId): ?string
    {
        return ProviderRecord::query()->whereKey($recordId)->first()?->updated_at->utc()->toIso8601ZuluString('microsecond');
    }

    /**
     * The provider's record, made off if it has none. The caller is inside the operation's transaction,
     * with its actor set.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return ProviderRecord|Refusal A refusal with code `unavailable` when another first change of it
     *                                holds it past the wait.
     */
    public function ensure(InstalledProvider $provider): ProviderRecord|Refusal
    {
        if ($provider->recordId !== null) {
            return ProviderRecord::query()->findOrFail($provider->recordId);
        }
        if (! $this->locks->takeForTransaction('providers.record:'.$provider->name(), self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, "Another change of the {$provider->name()} provider is still being made. Try again shortly.", 'Another first change of the provider held its record past the wait.');
        }
        $record = ProviderRecord::query()->where('name', $provider->name())->first();
        if ($record !== null) {
            return $record;
        }
        $record = new ProviderRecord(['public_id' => $provider->id->value, 'name' => $provider->name(), 'state' => ProviderState::Off]);
        $record->save();

        return $record;
    }

    /**
     * Give a provider's record a state, and for a state it is handed in, accept its folder as it is now.
     * The caller is inside the operation's transaction, with its actor set.
     *
     * @param  ProviderRecord  $record  The record.
     * @param  ProviderState  $state  The state.
     * @param  InstalledProvider  $provider  The provider, with its folder as it is now.
     * @return bool Whether the record changed: false for the state it had, with its folder accepted already.
     */
    public function changeState(ProviderRecord $record, ProviderState $state, InstalledProvider $provider): bool
    {
        $record->state = $state;
        if ($state->isHanded()) {
            $record->manifest_version = $provider->manifest->version;
            $record->manifest_hash = $provider->manifestHash;
        }
        if (! $record->isDirty()) {
            return false;
        }
        $record->save();

        return true;
    }
}
