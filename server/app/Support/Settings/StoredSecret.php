<?php

declare(strict_types=1);

namespace App\Support\Settings;

/**
 * One value a re-encryptable store keeps under keys other than the current ones (docs/design.md SEC-64).
 */
final readonly class StoredSecret
{
    /**
     * @param  string  $id  What names it within its store: a setting's name, a row's id.
     * @param  string  $keys  The keys it was encrypted under, as the stored value names them: `{enc:<master>.<purpose>}`.
     */
    public function __construct(
        public string $id,
        public string $keys,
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
