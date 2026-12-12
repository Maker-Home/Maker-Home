<?php

declare(strict_types=1);

namespace App\Contracts\Settings;

use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\StoredSecret;

/**
 * One place values are kept encrypted under the master key (docs/design.md SEC-64): the stored settings,
 * the values the audit trail keeps apart, the kept idempotent answers, and every encrypted column a later
 * part adds. Each part registers its own in its service provider with
 * {@see ReencryptableStores}, and `mh oneoff reencrypt-secrets` walks them all, so
 * a replaced key is not retired while anything is still encrypted under it.
 *
 * A store that can only be counted, not yet encrypted again, says so with {@see canReencrypt()}; the
 * command then reports what it holds under old keys and refuses to call the job done. Every column a
 * store keeps its values in is named by {@see listColumns()}, and a test reads every text column of the
 * migrated database for an encrypted value in a column no registered store names.
 */
interface ReencryptableStore
{
    /**
     * What the store holds, for the operator: "Settings", "Audit trail kept-apart values".
     */
    public function name(): string;

    /**
     * The values kept under keys other than the current ones, in a stable order. A store that can hold
     * many reads them a chunk at a time as they are asked for, so no store is ever held whole; values
     * encrypted again while the walk goes on are not named again. A value not in the encrypted form is
     * given as one under old keys, so the walk names it and goes on.
     *
     * @return iterable<StoredSecret>
     */
    public function listUnderOldKeys(): iterable;

    /**
     * The columns the store keeps its values in, as `table.column`; none for a store kept in a file.
     *
     * @return list<string>
     */
    public function listColumns(): array;

    /**
     * Whether {@see reencrypt()} can encrypt this store's values again.
     */
    public function canReencrypt(): bool;

    /**
     * Encrypt one value again under the current keys, read fresh under the store's own lock. The caller is
     * inside a transaction, with its actor set.
     *
     * @param  StoredSecret  $secret  A value {@see listUnderOldKeys()} gave.
     * @return bool Whether it was encrypted again; false when it is gone or already under the current keys.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     * @throws \RuntimeException When its lock is not taken in time, or its database fails, in its own words.
     * @throws \LogicException When the store cannot encrypt again.
     */
    public function reencrypt(StoredSecret $secret): bool;
}
