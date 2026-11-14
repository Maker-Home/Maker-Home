<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\Integrations\ProviderSetting;
use App\Models\Integrations\ProviderStoreEntry;
use App\Support\Settings\StoredSecret;

/**
 * The providers' secrets as a re-encryptable store (docs/design.md SEC-64): their secret settings and the
 * secrets they keep in their own stores. Each is named by its row's public id and encrypted again, under
 * its row's lock, through {@see ProviderSettingValues} or {@see ProviderStores}, whichever holds it.
 */
final readonly class ProviderSecrets implements ReencryptableStore
{
    /**
     * @param  ProviderSettingValues  $values  The stored settings.
     * @param  ProviderStores  $stores  The providers' own stores.
     */
    public function __construct(
        private ProviderSettingValues $values,
        private ProviderStores $stores,
    ) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Provider secrets';
    }

    /**
     * The secrets under old keys.
     *
     * @return list<StoredSecret>
     */
    #[\Override]
    public function underOldKeys(): array
    {
        return [
            ...array_map(
                static fn (ProviderSetting $row): StoredSecret => new StoredSecret($row->public_id, StoredSecret::keysOf((string) $row->encrypted_value)),
                $this->values->secretsUnderOldKeys(),
            ),
            ...array_map(
                static fn (ProviderStoreEntry $entry): StoredSecret => new StoredSecret($entry->public_id, StoredSecret::keysOf((string) $entry->encrypted_value)),
                $this->stores->secretsUnderOldKeys(),
            ),
        ];
    }

    /**
     * The providers' settings and their stores' encrypted columns.
     *
     * @return list<string>
     */
    #[\Override]
    public function reaches(): array
    {
        return ['provider_settings.encrypted_value', 'provider_store_entries.encrypted_value'];
    }

    /**
     * It can.
     */
    #[\Override]
    public function canReencrypt(): bool
    {
        return true;
    }

    /**
     * Encrypt one secret again. The caller is inside a transaction, with its actor set.
     *
     * @param  StoredSecret  $secret  A secret {@see underOldKeys()} named.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        return $this->values->reencrypt($secret->id) || $this->stores->reencrypt($secret->id);
    }
}
