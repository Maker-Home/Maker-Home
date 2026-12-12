<?php

declare(strict_types=1);

namespace Tests\Support\Settings;

use App\Contracts\Settings\ReencryptableStore;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;

/**
 * A re-encryptable store kept in memory, for the one-off's own tests: its values are under an old key
 * until they are encrypted again, and it notes the database transaction each was encrypted again in. It
 * can be told to throw a failure of its own, or to say it encrypted a value again and keep it under the
 * old key, as a store that misses one would, and names a lock for each value when given them.
 */
final class MemoryStore implements ReencryptableStore
{
    /** @var array<string, true> The values still under the old key. */
    private array $old;

    /** @var list<int> The transaction each value was encrypted again in. */
    public array $transactions = [];

    /** @var list<string> The values encrypted again, in the order they were. */
    public array $order = [];

    /**
     * @param  list<string>  $ids  Its values.
     * @param  ?\Throwable  $failure  What encrypting one again throws; null to succeed.
     * @param  bool  $stuck  Whether a value stays under the old key after it is said to be encrypted again.
     * @param  array<string, string>  $lockNames  The lock each value names, by its id; none for a value not here.
     */
    public function __construct(array $ids, private readonly ?\Throwable $failure = null, private readonly bool $stuck = false, private readonly array $lockNames = [])
    {
        $this->old = array_fill_keys($ids, true);
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Memory';
    }

    /**
     * The values still under the old key, in order.
     *
     * @return \Generator<int, StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): \Generator
    {
        foreach (array_keys($this->old) as $id) {
            yield new StoredSecret((string) $id, '{enc:7.1}', $this->lockNames[(string) $id] ?? '');
        }
    }

    /**
     * None: it is kept in memory.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return [];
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
     * Encrypt one again, noting the transaction.
     *
     * @param  StoredSecret  $secret  The value.
     *
     * @throws \Throwable The failure it was given.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if (! isset($this->old[$secret->id])) {
            return false;
        }
        $this->transactions[] = (int) DB::selectOne('SELECT txid_current() AS id')->id;
        $this->order[] = $secret->id;
        if (! $this->stuck) {
            unset($this->old[$secret->id]);
        }

        return true;
    }
}
