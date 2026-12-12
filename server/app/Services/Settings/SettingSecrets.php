<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\Settings\Setting;
use App\Support\Settings\StoredSecret;

/**
 * The secret settings as a re-encryptable store (docs/design.md SEC-64): each one is named by its
 * setting's name and encrypted again through {@see SettingsStore}, under the setting's lock.
 */
final readonly class SettingSecrets implements ReencryptableStore
{
    /**
     * @param  SettingsStore  $settings  The stored settings.
     */
    public function __construct(
        private SettingsStore $settings,
    ) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Settings';
    }

    /**
     * The secret settings under old keys, by name.
     *
     * @return list<StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): array
    {
        return array_map(
            static fn (Setting $setting): StoredSecret => new StoredSecret($setting->name, StoredSecret::keysOf((string) $setting->encrypted_value)),
            $this->settings->secretsUnderOldKeys(),
        );
    }

    /**
     * The settings' encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return ['settings.encrypted_value'];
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
     * Encrypt one secret setting again.
     *
     * @param  StoredSecret  $secret  A setting {@see listUnderOldKeys()} named.
     *
     * @throws \RuntimeException When another writer holds it past the wait, or it does not decrypt.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        return $this->settings->reencrypt($secret->id);
    }
}
