<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PluginStore;
use App\Models\Integrations\PluginStoreEntry;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The plugins' own stores (docs/design.md INT-6): the one place their entries are read and written. A
 * plugin is handed {@see for()} its own record, and reaches no other's. A write is a change to a record,
 * made inside the caller's transaction with its actor set, or in a transaction of its own inside the
 * caller's. Where no transaction is open, as when a payment plugin is called (PAY-16), a write is made in a
 * short transaction of its own under the actor set, so it stands at once. A secret is kept encrypted through the keyring under a purpose of its own, and is read back
 * only by {@see getSecret()} (SEC-4, AUD-9).
 */
final readonly class PluginStores
{
    /** The purpose of the key the store's secrets are encrypted under. */
    public const string PURPOSE_NAME = 'pluginStoreSecrets';

    /**
     * @param  Keyring  $keyring  Encrypts and decrypts the secrets.
     * @param  ConnectionResolverInterface  $connections  The transaction a write outside any is made in. Its default connection is asked at each call.
     */
    public function __construct(
        private Keyring $keyring,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The purpose the secrets are encrypted for.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }

    /**
     * The store of one plugin.
     *
     * @param  int  $pluginRecordId  Its record's row key.
     */
    public function for(int $pluginRecordId): PluginStore
    {
        return new OwnPluginStore($this, $pluginRecordId);
    }

    /**
     * The value under a key in one plugin's store.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $key  The key.
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    public function get(int $pluginRecordId, string $key): string|int|float|bool|array|null
    {
        $entry = PluginStoreEntry::query()->where('plugin_id', $pluginRecordId)->where('key', $key)->first();
        if ($entry === null || $entry->value === null) {
            return null;
        }
        $value = json_decode($entry->value, true, 512, JSON_THROW_ON_ERROR);

        return is_string($value) || is_int($value) || is_float($value) || is_bool($value) || is_array($value) ? $value : null;
    }

    /**
     * Keep a value under a key in one plugin's store.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $key  The key.
     * @param  string|int|float|bool|array<array-key, mixed>  $value  The value.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    public function put(int $pluginRecordId, string $key, string|int|float|bool|array $value): void
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $this->inTransaction(function () use ($pluginRecordId, $key, $value, $json): void {
            $entry = $this->entry($pluginRecordId, $key);
            if ($entry->value !== null && json_decode($entry->value, true) === $value) {
                return;
            }
            $entry->value = $json;
            $entry->encrypted_value = null;
            $entry->save();
        });
    }

    /**
     * The secret under a key in one plugin's store; null when the key holds none.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $key  The key.
     *
     * @throws \RuntimeException When the secret does not decrypt.
     */
    public function getSecret(int $pluginRecordId, string $key): ?string
    {
        $stored = PluginStoreEntry::query()->where('plugin_id', $pluginRecordId)->where('key', $key)->value('encrypted_value');

        return is_string($stored) ? $this->keyring->decrypt(self::purpose(), $stored) : null;
    }

    /**
     * Keep a secret under a key in one plugin's store, encrypted.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $key  The key.
     * @param  string  $secret  The secret.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    public function putSecret(int $pluginRecordId, string $key, #[\SensitiveParameter] string $secret): void
    {
        $this->inTransaction(function () use ($pluginRecordId, $key, $secret): void {
            $entry = $this->entry($pluginRecordId, $key);
            if ($entry->encrypted_value !== null && $this->keyring->decrypt(self::purpose(), $entry->encrypted_value) === $secret) {
                return;
            }
            $entry->value = null;
            $entry->encrypted_value = $this->keyring->encrypt(self::purpose(), $secret);
            $entry->save();
        });
    }

    /**
     * The secrets stored under keys other than the current ones (SEC-64).
     *
     * @return list<PluginStoreEntry>
     */
    public function secretsUnderOldKeys(): array
    {
        $found = [];
        foreach (PluginStoreEntry::query()->whereNotNull('encrypted_value')->orderBy('id')->get() as $entry) {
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
        $entry = PluginStoreEntry::query()->where('public_id', $publicId)->lockForUpdate()->first();
        if ($entry === null || $entry->encrypted_value === null || ! $this->keyring->needsReencryption(self::purpose(), $entry->encrypted_value)) {
            return false;
        }
        $entry->encrypted_value = $this->keyring->encrypt(self::purpose(), $this->keyring->decrypt(self::purpose(), $entry->encrypted_value));
        $entry->save();

        return true;
    }

    /**
     * Keep nothing under a key in one plugin's store.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $key  The key.
     */
    public function forget(int $pluginRecordId, string $key): void
    {
        $this->inTransaction(static function () use ($pluginRecordId, $key): void {
            PluginStoreEntry::query()->where('plugin_id', $pluginRecordId)->where('key', $key)->first()?->delete();
        });
    }

    /**
     * Run a write in the caller's transaction, or in one of its own where none is open.
     *
     * @param  \Closure(): void  $write  The write.
     */
    private function inTransaction(\Closure $write): void
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            $write();

            return;
        }
        $this->connections->connection()->transaction($write);
    }

    /**
     * The entry under a key, locked for the write, or a new one that is not yet saved.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $key  The key.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    private function entry(int $pluginRecordId, string $key): PluginStoreEntry
    {
        if ($key === '' || mb_strlen($key) > PluginStore::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException('A store key has 1 to '.PluginStore::KEY_MAX_LENGTH.' characters.');
        }

        return PluginStoreEntry::query()->where('plugin_id', $pluginRecordId)->where('key', $key)->lockForUpdate()->first()
            ?? new PluginStoreEntry(['plugin_id' => $pluginRecordId, 'key' => $key]);
    }
}
