<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\Settings\ReencryptableStore;
use App\Support\Secrets\Keyring;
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
 * lets the trail delete a kept-apart value and insert one, and nothing else. The row is locked first, so
 * a removal of a person's details at the same moment waits for it, or has already taken it.
 */
final readonly class AuditSensitiveValueSecrets implements ReencryptableStore
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  Keyring  $keyring  Says which keys made a value, and encrypts it again.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Keyring $keyring,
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
     * The kept-apart values under keys other than the current ones, by public id.
     *
     * @return list<StoredSecret>
     *
     * @throws \RuntimeException When a value is not in the encrypted form.
     */
    #[\Override]
    public function underOldKeys(): array
    {
        $found = [];
        $rows = $this->connections->connection()->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->orderBy('public_id')->get(['public_id', 'encrypted_values']);
        foreach ($rows as $row) {
            /** @var object{public_id: string, encrypted_values: string} $row */
            if ($this->keyring->needsReencryption(AuditChainWriter::sensitiveValuePurpose(), $row->encrypted_values)) {
                $found[] = new StoredSecret($row->public_id, StoredSecret::keysOf($row->encrypted_values));
            }
        }

        return $found;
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
     * Encrypt one kept-apart value again, read under its row's lock.
     *
     * @param  StoredSecret  $secret  A value {@see underOldKeys()} named.
     * @return bool False when it was removed meanwhile or is already under the current keys.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     * @throws \LogicException Outside a transaction, or off the guarded connection.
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
        /** @var ?object{public_id: string, audit_entry_id: int|string, record_kind: string, record_public_id: string, field: string, encrypted_values: string} $row */
        $row = $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->where('public_id', $secret->id)->lockForUpdate()
            ->first(['public_id', 'audit_entry_id', 'record_kind', 'record_public_id', 'field', 'encrypted_values']);
        if ($row === null || ! $this->keyring->needsReencryption($purpose, $row->encrypted_values)) {
            return false;
        }
        $again = $this->keyring->encrypt($purpose, $this->keyring->decrypt($purpose, $row->encrypted_values));

        $connection->writeGuard()->asAuditTrail(static function () use ($connection, $row, $again): void {
            $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->where('public_id', $row->public_id)->delete();
            $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->insert([
                'public_id' => $row->public_id,
                'audit_entry_id' => (int) $row->audit_entry_id,
                'record_kind' => $row->record_kind,
                'record_public_id' => $row->record_public_id,
                'field' => $row->field,
                'encrypted_values' => $again,
            ]);
        });

        return true;
    }
}
