<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\Integrations\ProviderSetting;
use App\Support\Settings\StoredSecret;

/**
 * The providers' secret settings as a re-encryptable store (docs/design.md SEC-64): each one is named by
 * its stored value's public id and encrypted again through {@see ProviderSettingValues}, under its row's
 * lock.
 */
final readonly class ProviderSecrets implements ReencryptableStore
{
    /**
     * @param  ProviderSettingValues  $values  The stored values.
     */
    public function __construct(private ProviderSettingValues $values) {}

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
        return array_map(
            static fn (ProviderSetting $row): StoredSecret => new StoredSecret($row->public_id, StoredSecret::keysOf((string) $row->encrypted_value)),
            $this->values->secretsUnderOldKeys(),
        );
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
        return $this->values->reencrypt($secret->id);
    }
}
