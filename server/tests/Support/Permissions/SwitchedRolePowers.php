<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\RolePowers;
use App\Support\Api\Caller;

/**
 * Whether a role's powers are live, switched by the test, for every caller at once.
 */
final class SwitchedRolePowers implements RolePowers
{
    /** Whether they are live now. */
    public bool $live = true;

    /**
     * Whatever the switch says.
     *
     * @param  Caller  $caller  The caller.
     */
    #[\Override]
    public function areLive(Caller $caller): bool
    {
        return $this->live;
    }
}
