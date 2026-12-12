<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Support\Api\Caller;

/**
 * Whether a role's powers are live for a caller now (docs/design.md SEC-21, SEC-2): the one contract through
 * which the second factor reaches the permission function. A role's powers start only once its holder
 * has set up a second factor, and lapse a set time after it was last proven in the session, and sooner
 * when idle; outside that the session is a member's session. The permission function asks this before
 * it counts any role or certification, and answers `secondFactorNeeded` where only a role or a
 * certification would have given the permission. The second factor part binds the one real answer with `singleton()`, and nothing stands in
 * for it: an application without that binding cannot make the permission function.
 */
interface RolePowers
{
    /**
     * Whether the roles of the caller's person count for this caller.
     *
     * @param  Caller  $caller  A caller who came with a person's token.
     */
    public function isLive(Caller $caller): bool;
}
