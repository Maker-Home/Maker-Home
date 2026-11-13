<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ProviderStore;
use App\Models\Integrations\ProviderStoreEntry;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * The providers' own stores (docs/design.md INT-6): the one place their entries are read and written. A
 * provider is handed {@see for()} its own record, and reaches no other's. A write is a change to a record,
 * made inside the caller's transaction with its actor set, or in a transaction of its own inside the
 * caller's. A secret is kept encrypted through the keyring under a purpose of its own, and is read back
 * only by {@see getSecret()} (SEC-4, AUD-9).
 */
final readonly class ProviderStores
{
    /** The purpose of the key the store's secrets are encrypted under. */
    public const string PURPOSE_NAME = 'providerStoreSecrets';

    /**
     * @param  Keyring  $keyring  Encrypts and decrypts the secrets.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The purpose the secrets are encrypted for.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }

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
        if ($entry === null || $entry->value === null) {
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
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $entry = $this->entry($providerRecordId, $key);
        if ($entry->value !== null && json_decode($entry->value, true) === $value) {
            return;
        }
        $entry->value = $json;
        $entry->encrypted_value = null;
        $entry->save();
    }

    /**
     * The secret under a key in one provider's store; null when the key holds none.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $key  The key.
     *
     * @throws \RuntimeException When the secret does not decrypt.
     */
    public function getSecret(int $providerRecordId, string $key): ?string
    {
        $stored = ProviderStoreEntry::query()->where('provider_id', $providerRecordId)->where('key', $key)->value('encrypted_value');

        return is_string($stored) ? $this->keyring->decrypt(self::purpose(), $stored) : null;
    }

    /**
     * Keep a secret under a key in one provider's store, encrypted.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $key  The key.
     * @param  string  $secret  The secret.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    public function putSecret(int $providerRecordId, string $key, #[\SensitiveParameter] string $secret): void
    {
        $entry = $this->entry($providerRecordId, $key);
        if ($entry->encrypted_value !== null && $this->keyring->decrypt(self::purpose(), $entry->encrypted_value) === $secret) {
            return;
        }
        $entry->value = null;
        $entry->encrypted_value = $this->keyring->encrypt(self::purpose(), $secret);
        $entry->save();
    }

    /**
     * The secrets stored under keys other than the current ones (SEC-64).
     *
     * @return list<ProviderStoreEntry>
     */
    public function secretsUnderOldKeys(): array
    {
        $found = [];
        foreach (ProviderStoreEntry::query()->whereNotNull('encrypted_value')->orderBy('id')->get() as $entry) {
            if ($this->keyring->needsReencryption(self::purpose(), (string) $entry->encrypted_value)) {
                $found[] = $entry;
            }
        }

        return $found;
    }

    /**
     * Encrypt one stored secret again under the current keys. The caller is inside a transaction, with
     * its actor set.
     *
     * @param  string  $publicId  The entry's public id.
     * @return bool Whether it was a secret under old keys and is now under the current ones.
     *
     * @throws \RuntimeException When it does not decrypt.
     */
    public function reencrypt(string $publicId): bool
    {
        $entry = ProviderStoreEntry::query()->where('public_id', $publicId)->lockForUpdate()->first();
        if ($entry === null || $entry->encrypted_value === null || ! $this->keyring->needsReencryption(self::purpose(), $entry->encrypted_value)) {
            return false;
        }
        $entry->encrypted_value = $this->keyring->encrypt(self::purpose(), $this->keyring->decrypt(self::purpose(), $entry->encrypted_value));
        $entry->save();

        return true;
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

    /**
     * The entry under a key, locked for the write, or a new one that is not yet saved.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $key  The key.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    private function entry(int $providerRecordId, string $key): ProviderStoreEntry
    {
        if ($key === '' || mb_strlen($key) > ProviderStore::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException('A store key has 1 to '.ProviderStore::KEY_MAX_LENGTH.' characters.');
        }

        return ProviderStoreEntry::query()->where('provider_id', $providerRecordId)->where('key', $key)->lockForUpdate()->first()
            ?? new ProviderStoreEntry(['provider_id' => $providerRecordId, 'key' => $key]);
    }
}
