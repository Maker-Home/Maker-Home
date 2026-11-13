<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Contracts\Permissions\RolePowers;
use App\Support\Api\Caller;

/**
 * Whether a role's powers are live, until the second factor part binds its own: always, since no second
 * factor can be set up yet (SEC-21). The second factor part replaces it with the two timers.
 */
final readonly class LiveRolePowers implements RolePowers
{
    /**
     * Always live.
     *
     * @param  Caller  $caller  The caller.
     */
    #[\Override]
    public function areLive(Caller $caller): bool
    {
        return true;
    }
}
