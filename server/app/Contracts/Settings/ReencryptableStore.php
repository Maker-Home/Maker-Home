<?php

declare(strict_types=1);

namespace App\Contracts\Settings;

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
 * command then reports what it holds under old keys and refuses to call the job done.
 */
interface ReencryptableStore
{
    /**
     * What the store holds, for the operator: "Settings", "Audit trail kept-apart values".
     */
    public function name(): string;

    /**
     * The values kept under keys other than the current ones, in a stable order.
     *
     * @return list<StoredSecret>
     */
    public function underOldKeys(): array;

    /**
     * Whether {@see reencrypt()} can encrypt this store's values again.
     */
    public function canReencrypt(): bool;

    /**
     * Encrypt one value again under the current keys, read fresh under the store's own lock. The caller is
     * inside a transaction, with its actor set.
     *
     * @param  StoredSecret  $secret  A value {@see underOldKeys()} gave.
     * @return bool Whether it was encrypted again; false when it is gone or already under the current keys.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     * @throws \LogicException When the store cannot encrypt again.
     */
    public function reencrypt(StoredSecret $secret): bool;
}
