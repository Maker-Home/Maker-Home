<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ProviderStore;
use App\Models\Integrations\ProviderStoreEntry;

/**
 * The providers' own stores (docs/design.md INT-6): the one place their entries are read and written. A
 * provider is handed {@see for()} its own record, and reaches no other's. A write is a change to a record,
 * made inside the caller's transaction with its actor set, or in a transaction of its own inside the
 * caller's.
 */
final readonly class ProviderStores
{
    /**
     * The store of one provider.
     *
     * @param  int  $providerRecordId  Its record's row key.
     */
    public function for(int $providerRecordId): ProviderStore
    {
        return new OwnProviderStore($this, $providerRecordId);
    }

    /**
     * The value under a key in one provider's store.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $key  The key.
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    public function get(int $providerRecordId, string $key): string|int|float|bool|array|null
    {
        $entry = ProviderStoreEntry::query()->where('provider_id', $providerRecordId)->where('key', $key)->first();
        if ($entry === null) {
            return null;
        }
        $value = json_decode($entry->value, true, 512, JSON_THROW_ON_ERROR);

        return is_string($value) || is_int($value) || is_float($value) || is_bool($value) || is_array($value) ? $value : null;
    }

    /**
     * Keep a value under a key in one provider's store.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $key  The key.
     * @param  string|int|float|bool|array<array-key, mixed>  $value  The value.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    public function put(int $providerRecordId, string $key, string|int|float|bool|array $value): void
    {
        if ($key === '' || mb_strlen($key) > ProviderStore::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException('A store key has 1 to '.ProviderStore::KEY_MAX_LENGTH.' characters.');
        }
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $entry = ProviderStoreEntry::query()->where('provider_id', $providerRecordId)->where('key', $key)->lockForUpdate()->first();
        if ($entry === null) {
            $entry = new ProviderStoreEntry(['provider_id' => $providerRecordId, 'key' => $key, 'value' => $json]);
        } elseif (json_decode($entry->value, true) === $value) {
            return;
        }
        $entry->value = $json;
        $entry->save();
    }

    /**
     * Keep nothing under a key in one provider's store.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $key  The key.
     */
    public function forget(int $providerRecordId, string $key): void
    {
        ProviderStoreEntry::query()->where('provider_id', $providerRecordId)->where('key', $key)->first()?->delete();
    }
}
