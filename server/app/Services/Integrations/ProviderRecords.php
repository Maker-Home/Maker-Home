<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\NamedLock;
use App\Enums\Integrations\ProviderState;
use App\Models\Integrations\ProviderRecord;
use App\Support\Integrations\InstalledProvider;
use App\Support\PublicId;
use Illuminate\Database\QueryException;

/**
 * The providers' records (docs/design.md INT-15, SEC-25): the one place they are made, read and changed.
 * A record is made the first time an admin changes its provider, inside that operation's transaction,
 * under the id the provider was listed under. While the table's migration is pending no provider has a
 * record, so the folders are still listed.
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
     * The provider's record, made off if it has none. The caller is inside the operation's transaction,
     * with its actor set.
     *
     * @param  InstalledProvider  $provider  The provider.
     *
     * @throws \RuntimeException When another first change of it holds it past the wait.
     */
    public function ensure(InstalledProvider $provider): ProviderRecord
    {
        if ($provider->recordId !== null) {
            return ProviderRecord::query()->findOrFail($provider->recordId);
        }
        if (! $this->locks->takeForTransaction('providers.record:'.$provider->name(), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException("Another change of the provider {$provider->name()} is still being made.");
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
     * Give a provider's record a state. The caller is inside the operation's transaction, with its actor set.
     *
     * @param  ProviderRecord  $record  The record.
     * @param  ProviderState  $state  The state.
     */
    public function changeState(ProviderRecord $record, ProviderState $state): void
    {
        if ($record->state === $state) {
            return;
        }
        $record->state = $state;
        $record->save();
    }
}
