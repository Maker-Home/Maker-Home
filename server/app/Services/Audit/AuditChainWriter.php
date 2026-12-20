<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\NamedLock;
use App\Enums\AuditClass;
use App\Support\Audit\PendingEntry;
use App\Support\PublicIdGenerator;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * Writes a transaction's audit entries to the trail, inside that transaction, just before it commits
 * (docs/design.md AUD-6, AUD-9).
 *
 * It takes the chain's lock first, a PostgreSQL advisory lock held until the transaction ends, so the
 * chain is locked only for the commit, never for the work before it: two transactions committing at once
 * take turns here, and each finds the other's entries already committed. Under the lock it reads the
 * last entry's place and fingerprint, then inserts each entry in turn with the next place, the
 * fingerprint of the one before, and its own. `sequence` is unique, so a transaction that read a stale
 * head (one at REPEATABLE READ or above, whose snapshot is older than the lock) fails on the insert and
 * never forks the chain. Every entry of the one commit carries the transaction's id, which the connection
 * makes for it, so the trail reads one act that changed several records as one.
 *
 * What an entry holds of each field is decided here by its class: an ordinary field's values are in the
 * entry; a sensitive field's are encrypted through the keyring into a row of `audit_sensitive_values`,
 * and the entry holds only that row's id; a secret field is named and nothing more.
 */
final readonly class AuditChainWriter
{
    /** The name of the chain's lock. */
    public const string CHAIN_LOCK = 'audit.chain';

    /** How long a commit waits for the chain's lock before it fails and rolls back, in seconds. */
    private const float CHAIN_LOCK_WAIT_SECONDS = 30.0;

    /**
     * @param  AuditFingerprinter  $fingerprinter  Makes each fingerprint.
     * @param  Keyring  $keyring  Encrypts the values kept apart.
     * @param  PublicIdGenerator  $publicIds  Makes each entry's and each kept-apart value's id.
     * @param  NamedLock  $locks  Takes the chain's lock.
     * @param  AuditTrailColumns  $columns  Says which names the trail's columns have in the database written to.
     */
    public function __construct(
        private AuditFingerprinter $fingerprinter,
        private Keyring $keyring,
        private PublicIdGenerator $publicIds,
        private NamedLock $locks,
        private AuditTrailColumns $columns,
    ) {}

    /**
     * The purpose the values kept apart are encrypted for.
     */
    public static function sensitiveValuePurpose(): KeyPurpose
    {
        return new KeyPurpose('auditSensitiveValue', 1);
    }

    /**
     * Add entries to the end of the chain, in order.
     *
     * @param  AuditedConnection  $connection  The connection, inside the transaction about to commit.
     * @param  list<PendingEntry>  $entries  The transaction's entries, oldest first.
     * @param  string  $transactionId  The id of the transaction they are committed in.
     *
     * @throws \Throwable When the database refuses a write; the caller rolls the transaction back.
     */
    public function append(AuditedConnection $connection, array $entries, string $transactionId): void
    {
        $connection->writeGuard()->asAuditTrail(function () use ($connection, $entries, $transactionId): void {
            $stamped = $this->columns->hasTransactionId($connection);
            $this->takeChainLock($connection);
            /** @var ?object{sequence: int|string, fingerprint: string} $head */
            $head = $connection->table(WriteGuard::AUDIT_ENTRIES)->orderByDesc('sequence')->first(['sequence', 'fingerprint']);
            $sequence = $head === null ? 0 : (int) $head->sequence;
            $previous = $head === null ? AuditFingerprinter::GENESIS : $head->fingerprint;

            foreach ($entries as $entry) {
                [$changes, $keptApart] = $this->changesOf($entry);
                $row = [
                    'public_id' => $this->publicIds->next()->value,
                    'sequence' => ++$sequence,
                    'created_at' => $entry->at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
                    'type' => $entry->type->value,
                    'action' => $entry->action->value,
                    'actor_origin' => $entry->actor->origin->value,
                    'actor_type' => $entry->actor->type->value,
                    'actor_person_id' => $entry->actor->personId,
                    'actor_integration_key_id' => $entry->actor->integrationKeyId,
                    'for_person_id' => $entry->actor->forPersonId,
                    'cause' => $entry->actor->cause,
                    'credential_type' => $entry->actor->credentialType->value,
                    'credential_scope' => $entry->actor->scope,
                    'operation_id' => $entry->actor->operationId,
                    'request_id' => $entry->actor->requestId,
                    'host' => $entry->actor->host,
                    'system_account' => $entry->actor->systemAccount,
                    'record_type' => $entry->recordType,
                    'record_public_id' => $entry->recordPublicId,
                    'record_table' => $entry->recordTable,
                    'changes' => json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'stated_address' => $entry->actor->statedAddress,
                    'connection_address' => $entry->actor->connectionAddress,
                    'address_vouched_by' => $entry->actor->addressVouchedBy->value,
                    'vouching_integration_key_id' => $entry->actor->vouchingIntegrationKeyId,
                    'previous_fingerprint' => $previous,
                ];
                // A column added to the trail later is written only where it holds a value, so the
                // migrations that run before the one that adds it can still write their entries.
                if ($entry->actor->signInSessionId !== null) {
                    $row['sign_in_session_id'] = $entry->actor->signInSessionId;
                }
                if ($stamped) {
                    $row['transaction_id'] = $transactionId;
                }
                $row['fingerprint'] = $previous = $this->fingerprinter->fingerprint($row);
                $entryKey = $connection->table(WriteGuard::AUDIT_ENTRIES)->insertGetId($this->columns->named($connection, $row));

                if ($keptApart !== []) {
                    foreach ($keptApart as $index => $value) {
                        $keptApart[$index]['audit_entry_id'] = $entryKey;
                        $keptApart[$index]['record_type'] = $entry->recordType;
                        $keptApart[$index]['record_public_id'] = $entry->recordPublicId;
                    }
                    $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->insert(array_map(fn (array $value): array => $this->columns->named($connection, $value), $keptApart));
                }
            }
        });
    }

    /**
     * An entry's changes as the entry holds them, and the rows of the values kept apart.
     *
     * @param  PendingEntry  $entry  The entry.
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private function changesOf(PendingEntry $entry): array
    {
        $changes = [];
        $keptApart = [];
        foreach ($entry->changes as $change) {
            $item = ['field' => $change->field, 'auditClass' => $change->auditClass->value];
            if ($change->auditClass === AuditClass::Ordinary) {
                if ($change->hasBefore) {
                    $item['before'] = $change->before;
                }
                if ($change->hasAfter) {
                    $item['after'] = $change->after;
                }
            } elseif ($change->auditClass === AuditClass::Sensitive && ($change->hasBefore || $change->hasAfter)) {
                $values = [];
                if ($change->hasBefore) {
                    $values['before'] = $change->before;
                }
                if ($change->hasAfter) {
                    $values['after'] = $change->after;
                }
                $item['valueId'] = $this->publicIds->next()->value;
                $keptApart[] = [
                    'public_id' => $item['valueId'],
                    'field' => $change->field,
                    'encrypted_values' => $this->keyring->encrypt(self::sensitiveValuePurpose(), json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                ];
            }
            $changes[] = $item;
        }

        return [$changes, $keptApart];
    }

    /**
     * Take the chain's lock until the transaction ends.
     *
     * @param  AuditedConnection  $connection  The connection, inside the transaction.
     *
     * @throws \RuntimeException When another commit held it for the whole wait.
     */
    private function takeChainLock(AuditedConnection $connection): void
    {
        if (! $this->locks->acquireForTransaction(self::CHAIN_LOCK, self::CHAIN_LOCK_WAIT_SECONDS, $connection)) {
            throw new \RuntimeException('The audit chain\'s lock was not free within '.self::CHAIN_LOCK_WAIT_SECONDS.' seconds; the change was rolled back.');
        }
    }
}
