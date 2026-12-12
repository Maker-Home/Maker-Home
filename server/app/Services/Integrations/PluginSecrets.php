<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\Integrations\PluginSetting;
use App\Models\Integrations\PluginStoreEntry;
use App\Support\Settings\StoredSecret;

/**
 * The plugins' secrets as a re-encryptable store (docs/design.md SEC-64): their secret settings and the
 * secrets they keep in their own stores. Each is named by its row's public id and encrypted again, under
 * its row's lock, through {@see PluginSettingValues} or {@see PluginStores}, whichever holds it.
 */
final readonly class PluginSecrets implements ReencryptableStore
{
    /**
     * @param  PluginSettingValues  $values  The stored settings.
     * @param  PluginStores  $stores  The plugins' own stores.
     */
    public function __construct(
        private PluginSettingValues $values,
        private PluginStores $stores,
    ) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Plugin secrets';
    }

    /**
     * The secrets under old keys.
     *
     * @return list<StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): array
    {
        return [
            ...array_map(
                static fn (PluginSetting $row): StoredSecret => new StoredSecret($row->public_id, StoredSecret::keysOf((string) $row->encrypted_value)),
                $this->values->secretsUnderOldKeys(),
            ),
            ...array_map(
                static fn (PluginStoreEntry $entry): StoredSecret => new StoredSecret($entry->public_id, StoredSecret::keysOf((string) $entry->encrypted_value)),
                $this->stores->secretsUnderOldKeys(),
            ),
        ];
    }

    /**
     * The plugins' settings and their stores' encrypted columns.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return ['plugin_settings.encrypted_value', 'plugin_store_entries.encrypted_value'];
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
     * @param  StoredSecret  $secret  A secret {@see listUnderOldKeys()} named.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        return $this->values->reencrypt($secret->id) || $this->stores->reencrypt($secret->id);
    }
}
