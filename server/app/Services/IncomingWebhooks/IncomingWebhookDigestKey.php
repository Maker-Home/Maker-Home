<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Settings\ReencryptableStore;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\Query\Builder;

/**
 * The secret the record an incoming call is about is digested under (docs/design.md INT-9, R352,
 * SEC-64), and the store it is kept in, which is re-encryptable: a key of its own, random to anyone who
 * reads the table or a queued job, kept encrypted under the master key in one row of a working table, so
 * a replacement of the master key encrypts it again and leaves it as it was. The calls about one record
 * keep one digest across the replacement, a failed one still holds the later ones, and no two jobs work
 * one record at once. Its first value, written by the migration that made the table, is the key the
 * digests were made under before ({@see FIRST_KEY_PURPOSE_NAME}), so no stored digest changed.
 *
 * A process reads it once and keeps it: encrypting it again changes how it is stored and never the key.
 */
final class IncomingWebhookDigestKey implements ReencryptableStore
{
    /** The name of its one row. */
    public const string NAME = 'recordKeys';

    /** The purpose of the key it is encrypted under. */
    public const string PURPOSE_NAME = 'incomingWebhookDigestKey';

    /** The purpose of the key derived from the master key that the digests were first made under, and that became its first value. */
    public const string FIRST_KEY_PURPOSE_NAME = 'incomingWebhookRecordKeys';

    /** The key, once this process has read it. */
    private ?string $key = null;

    /**
     * @param  WorkingStore  $working  The one way a working table is written.
     * @param  Keyring  $keyring  Opens the key, and encrypts it again.
     */
    public function __construct(
        private readonly WorkingStore $working,
        private readonly Keyring $keyring,
    ) {}

    /**
     * The purpose the key is encrypted for.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }

    /**
     * The key the digests are made under, 32 raw bytes, read once a process.
     *
     * @throws \LogicException When its row is missing, which the migration that made the table wrote.
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     */
    public function key(): string
    {
        if ($this->key === null) {
            $stored = $this->working->table(WorkingTable::IncomingWebhookDigestKeys)->where('name', self::NAME)->value('encrypted_key');
            if (! is_string($stored)) {
                throw new \LogicException('The key the incoming calls\' records are digested under is kept by the migration that made its table.');
            }
            $this->key = $this->keyring->decrypt(self::purpose(), $stored);
        }

        return $this->key;
    }

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Incoming call record digest key';
    }

    /**
     * The key, where it is under keys other than the current ones.
     *
     * @return list<StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): array
    {
        $stored = $this->working->table(WorkingTable::IncomingWebhookDigestKeys)->where('name', self::NAME)->value('encrypted_key');

        return is_string($stored) && $this->keyring->needsReencryption(self::purpose(), $stored) ? [new StoredSecret(self::NAME, StoredSecret::keysOf($stored))] : [];
    }

    /**
     * The column it is encrypted in.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return [WorkingTable::IncomingWebhookDigestKeys->value.'.encrypted_key'];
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
     * Encrypt the key again under the current keys, read under its row's lock.
     *
     * @param  StoredSecret  $secret  The key, as {@see listUnderOldKeys()} named it.
     * @return bool False when it is under the current keys already.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $stored = $this->working->table(WorkingTable::IncomingWebhookDigestKeys)->where('name', $secret->id)->lockForUpdate()->value('encrypted_key');
        if (! is_string($stored) || ! $this->keyring->needsReencryption(self::purpose(), $stored)) {
            return false;
        }
        $again = $this->keyring->encrypt(self::purpose(), $this->keyring->decrypt(self::purpose(), $stored));
        $this->working->write(WorkingTable::IncomingWebhookDigestKeys, static fn (Builder $table): int => $table->where('name', $secret->id)->update(['encrypted_key' => $again]));

        return true;
    }
}
