<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\NamedLock;
use App\Contracts\Settings\ReencryptableStore;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\KeptValueReading;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The values the audit trail keeps apart from its entries, as a re-encryptable store (docs/design.md
 * SEC-64, AUD-6, AUD-9): each one is named by its public id, the id its entry holds, and is encrypted
 * again under the current keys so that a retired master key can leave the environment.
 *
 * A kept-apart value is only ever added or removed: the database refuses an UPDATE of its table. So a
 * value is encrypted again by removing its row and adding it back, in the one transaction, with the same
 * public id, entry, record and field and the same plain value under the new keys. Nothing the chain's
 * fingerprints cover changes, since they are taken without the kept-apart values (AUD-6), and the entry
 * still finds its value by the id it holds. Only the trail's own writing may do this: the write guard
 * lets the trail delete a kept-apart value and insert one, and nothing else. The lock on the record's
 * kept-apart values ({@see AuditPath::keptApartValuesLock()}) is taken first, and a removal of that
 * record's values takes it before it reads them: so a removal at the same moment either ran first, and
 * there is nothing to encrypt, or waits until the value is back, and removes it.
 *
 * The lock is held until the caller's transaction ends, one for each record whose value it encrypts
 * again, so the caller commits a bounded number at a time: the database's table of locks is shared by
 * every connection and holds a few thousand. Each value names its lock, and the caller takes a batch's
 * in the order of their names, as a removal of several records' values does, so neither holds a lock the
 * other waits for. It is first asked for without waiting, and waited for only when another holds it.
 */
final readonly class AuditSensitiveValueSecrets implements ReencryptableStore
{
    /** How many rows are read at a time. */
    private const int CHUNK = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  Keyring  $keyring  Says which keys made a value, and encrypts it again.
     * @param  NamedLock  $locks  The lock on a record's kept-apart values.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Keyring $keyring,
        private NamedLock $locks,
    ) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Audit trail kept-apart values';
    }

    /**
     * The kept-apart values under keys other than the current ones, by public id, read a chunk of rows at
     * a time, each naming the lock on its record's kept-apart values.
     *
     * @return \Generator<int, StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): \Generator
    {
        $rows = $this->connections->connection()->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->select(['public_id', 'record_type', 'record_public_id', 'encrypted_values'])->lazyById(self::CHUNK, 'public_id');
        foreach ($rows as $row) {
            /** @var object{public_id: string, record_type: string, record_public_id: string, encrypted_values: string} $row */
            if ($this->keyring->needsReencryption(AuditChainWriter::sensitiveValuePurpose(), $row->encrypted_values)) {
                yield new StoredSecret($row->public_id, StoredSecret::keysOf($row->encrypted_values), AuditPath::keptApartValuesLock($row->record_type, $row->record_public_id));
            }
        }
    }

    /**
     * The kept-apart values' encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return [WriteGuard::AUDIT_SENSITIVE_VALUES.'.encrypted_values'];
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
     * How one kept-apart value reads with the keys this process holds, and what it belongs to. Read
     * locked, it is read under the lock on its record's kept-apart values, taken as {@see reencrypt()}
     * takes it, so what it says holds until the caller's transaction ends.
     *
     * @param  string  $valueId  The value's public id.
     * @param  bool  $locked  Whether to read it under the lock, inside the caller's transaction.
     * @return ?KeptValueReading Null when there is no such value.
     *
     * @throws \LogicException Read locked outside a transaction.
     * @throws \RuntimeException When the lock is not taken in the time it is waited for.
     */
    public function read(string $valueId, bool $locked = false): ?KeptValueReading
    {
        $connection = $this->connections->connection();
        if ($locked) {
            if ($connection->transactionLevel() === 0) {
                throw new \LogicException('A kept-apart value is read under its lock only inside a transaction.');
            }
            /** @var ?object{record_type: string, record_public_id: string} $named */
            $named = $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->where('public_id', $valueId)->first(['record_type', 'record_public_id']);
            if ($named === null) {
                return null;
            }
            $lock = AuditPath::keptApartValuesLock($named->record_type, $named->record_public_id);
            if (! $this->locks->acquireForTransaction($lock, 0, $connection) && ! $this->locks->acquireForTransaction($lock, AuditPath::KEPT_APART_LOCK_WAIT_SECONDS, $connection)) {
                throw new \RuntimeException('The kept-apart values of a record are being removed or encrypted again for longer than the wait.');
            }
        }
        $query = $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->where('public_id', $valueId);
        /** @var ?object{record_type: string, record_public_id: string, field: string, encrypted_values: string} $row */
        $row = ($locked ? $query->lockForUpdate() : $query)->first(['record_type', 'record_public_id', 'field', 'encrypted_values']);
        if ($row === null) {
            return null;
        }
        try {
            $this->keyring->decrypt(AuditChainWriter::sensitiveValuePurpose(), $row->encrypted_values);
            $notRead = null;
        } catch (UnreadableSecret $unreadable) {
            $notRead = $unreadable->getMessage();
        }
        $encrypted = $this->keyring->isEncrypted($row->encrypted_values);

        return new KeptValueReading(
            $notRead,
            $encrypted ? $this->keyring->masterVersionOf($row->encrypted_values) : null,
            $encrypted && $this->keyring->holdsMasterKeyOf($row->encrypted_values),
            $row->record_type.' '.$row->record_public_id,
            $row->field,
        );
    }

    /**
     * Encrypt one kept-apart value again, read under the lock on its record's kept-apart values.
     *
     * @param  StoredSecret  $secret  A value {@see listUnderOldKeys()} named.
     * @return bool False when it was removed meanwhile or is already under the current keys.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     * @throws \LogicException Outside a transaction, or off the guarded connection.
     * @throws \RuntimeException When the lock is not taken in the time it is waited for.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof AuditedConnection) {
            throw new \LogicException('The audit trail is kept only on the guarded connection.');
        }
        if ($connection->transactionLevel() === 0) {
            throw new \LogicException('A kept-apart value is encrypted again only inside a transaction, so its removal and its return are one change.');
        }
        $purpose = AuditChainWriter::sensitiveValuePurpose();
        /** @var ?object{record_type: string, record_public_id: string} $named */
        $named = $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->where('public_id', $secret->id)->first(['record_type', 'record_public_id']);
        if ($named === null) {
            return false;
        }
        $lock = AuditPath::keptApartValuesLock($named->record_type, $named->record_public_id);
        if (! $this->locks->acquireForTransaction($lock, 0, $connection) && ! $this->locks->acquireForTransaction($lock, AuditPath::KEPT_APART_LOCK_WAIT_SECONDS, $connection)) {
            throw new \RuntimeException('The kept-apart values of a record are being removed for longer than the wait.');
        }
        /** @var ?object{public_id: string, audit_entry_id: int|string, record_type: string, record_public_id: string, field: string, encrypted_values: string} $row */
        $row = $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->where('public_id', $secret->id)->lockForUpdate()
            ->first(['public_id', 'audit_entry_id', 'record_type', 'record_public_id', 'field', 'encrypted_values']);
        if ($row === null || ! $this->keyring->needsReencryption($purpose, $row->encrypted_values)) {
            return false;
        }
        $again = $this->keyring->encrypt($purpose, $this->keyring->decrypt($purpose, $row->encrypted_values));

        $connection->writeGuard()->asAuditTrail(static function () use ($connection, $row, $again): void {
            $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->where('public_id', $row->public_id)->delete();
            $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->insert([
                'public_id' => $row->public_id,
                'audit_entry_id' => (int) $row->audit_entry_id,
                'record_type' => $row->record_type,
                'record_public_id' => $row->record_public_id,
                'field' => $row->field,
                'encrypted_values' => $again,
            ]);
        });

        return true;
    }
}
