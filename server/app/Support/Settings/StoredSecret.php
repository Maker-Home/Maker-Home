<?php

declare(strict_types=1);

namespace App\Support\Settings;

/**
 * One value a re-encryptable store keeps under keys other than the current ones (docs/design.md SEC-64).
 *
 * A store that takes a named lock for each value it encrypts again names that lock, and a batch takes its
 * locks in the order of their names, as every other holder of several of them does, so two transactions
 * never each hold a lock the other waits for.
 */
final readonly class StoredSecret
{
    /**
     * @param  string  $id  What names it within its store: a setting's name, a row's id.
     * @param  string  $keys  The keys it was encrypted under, as the stored value names them: `{enc:<master>.<purpose>}`.
     * @param  string  $lockName  The named lock the store takes to encrypt it again; empty for a store that takes none.
     */
    public function __construct(
        public string $id,
        public string $keys,
        public string $lockName = '',
    ) {}

    /**
     * The keys a stored value was encrypted under, as it names them in front.
     *
     * @param  string  $stored  The stored value.
     */
    public static function keysOf(string $stored): string
    {
        $end = strpos($stored, '}');

        return $end === false ? '' : substr($stored, 0, $end + 1);
    }
}
