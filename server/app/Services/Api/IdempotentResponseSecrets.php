<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Contracts\Settings\ReencryptableStore;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\KeptValueReading;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\Query\Builder;

/**
 * The kept first answers to idempotency keys, as a re-encryptable store (docs/design.md SEC-64, API-4):
 * an answer's body can carry a secret shown once, so it is kept encrypted, and it is encrypted again
 * under the current keys so that a retired master key can leave the environment. Each is named by its
 * row's key; the table is working state, written through the working store, so no audit entry is made.
 *
 * A kept answer is removed by the daily purge once no repeat is answered from it, so the walk meets only
 * live answers and those of the last day; every one it meets is encrypted again, since the retired key
 * would still be needed to read it.
 */
final readonly class IdempotentResponseSecrets implements ReencryptableStore
{
    /** How many rows are read at a time. */
    private const int CHUNK = 500;

    /**
     * @param  WorkingStore  $working  The one way a working table is written.
     * @param  Keyring  $keyring  Says which keys made a body, and encrypts it again.
     */
    public function __construct(
        private WorkingStore $working,
        private Keyring $keyring,
    ) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Kept idempotent answers';
    }

    /**
     * The kept answers under keys other than the current ones, by row, read a chunk of rows at a time.
     *
     * @return \Generator<int, StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): \Generator
    {
        foreach ($this->working->table(WorkingTable::IdempotencyKeys)->select(['id', 'body'])->lazyById(self::CHUNK, 'id') as $row) {
            /** @var object{id: int|string, body: string} $row */
            if ($this->keyring->needsReencryption(IdempotencyKeyStore::purpose(), $row->body)) {
                yield new StoredSecret((string) $row->id, StoredSecret::keysOf($row->body));
            }
        }
    }

    /**
     * The kept answers' encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return [WorkingTable::IdempotencyKeys->value.'.body'];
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
     * How one kept answer reads with the keys this process holds, and the operation it answered. Read
     * locked, its row is read for update, so what it says holds until the caller's transaction ends.
     *
     * @param  string  $id  The row, as {@see listUnderOldKeys()} names it.
     * @param  bool  $locked  Whether to read it for update, inside the caller's transaction.
     * @return ?KeptValueReading Null when there is no such row.
     */
    public function read(string $id, bool $locked = false): ?KeptValueReading
    {
        $query = $this->working->table(WorkingTable::IdempotencyKeys)->where('id', (int) $id);
        /** @var ?object{operation_id: string, body: string} $row */
        $row = ($locked ? $query->lockForUpdate() : $query)->first(['operation_id', 'body']);
        if ($row === null) {
            return null;
        }
        try {
            $this->keyring->decrypt(IdempotencyKeyStore::purpose(), $row->body);
            $notRead = null;
        } catch (UnreadableSecret $unreadable) {
            $notRead = $unreadable->getMessage();
        }
        $encrypted = $this->keyring->isEncrypted($row->body);

        return new KeptValueReading(
            $notRead,
            $encrypted ? $this->keyring->masterVersionOf($row->body) : null,
            $encrypted && $this->keyring->holdsMasterKeyOf($row->body),
            $row->operation_id,
        );
    }

    /**
     * Remove one kept answer: its key is then free, as one past `idempotencyKeyHours` is.
     *
     * @param  string  $id  The row, as {@see listUnderOldKeys()} names it.
     * @return bool Whether it was there.
     */
    public function remove(string $id): bool
    {
        $row = (int) $id;

        return $this->working->write(WorkingTable::IdempotencyKeys, static fn (Builder $table): int => $table->where('id', $row)->delete()) > 0;
    }

    /**
     * Encrypt one kept answer again, read under its row's lock, so a new first answer written to the
     * same row meanwhile is not overwritten.
     *
     * @param  StoredSecret  $secret  A row {@see listUnderOldKeys()} named.
     * @return bool False when the row is gone or already under the current keys.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $purpose = IdempotencyKeyStore::purpose();
        $id = (int) $secret->id;
        $body = $this->working->table(WorkingTable::IdempotencyKeys)->where('id', $id)->lockForUpdate()->value('body');
        if (! is_string($body) || ! $this->keyring->needsReencryption($purpose, $body)) {
            return false;
        }
        $again = $this->keyring->encrypt($purpose, $this->keyring->decrypt($purpose, $body));
        $this->working->write(WorkingTable::IdempotencyKeys, static fn (Builder $table): int => $table->where('id', $id)->update(['body' => $again]));

        return true;
    }
}
