<?php

declare(strict_types=1);

namespace App\Contracts\RateLimits;

/**
 * The count of permission refusals (docs/design.md SEC-28): the API layer's permission steps tell it of
 * each operation the permission function refused a caller, so that one caller trying operations they may
 * not use is watched as a flood of bad credentials is. The rate limits part binds it.
 *
 * It is told before the operation's transaction opens, so the count stands; an operation that refuses
 * a caller by the permission function itself, a list asked for fields the caller may not see, tells it
 * once its transaction has ended, for the same reason. It is counted against the caller, a person or a
 * key, and never refuses or slows the call by itself.
 */
interface RefusedPermissions
{
    /**
     * Count one refusal.
     *
     * @param  string  $caller  The caller as the log names it: `person:<id>` or `integrationKey:<id>`.
     */
    public function countPermissionRefusal(string $caller): void;
}
