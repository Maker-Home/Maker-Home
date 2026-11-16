<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\HoldingLimitKind;
use App\Enums\Catalogue\Permission;
use App\Support\Api\Caller;

/**
 * Which records of one kind a caller's limited holdings reach (docs/design.md PRM-5, D109, D126): the
 * permission function's own answer, for a list that keeps to a caller's limits, as a shop steward's
 * list of tools keeps to their shop.
 */
interface LimitedReach
{
    /**
     * Null where the caller holds the permission for every record. Otherwise the public ids that the
     * caller's limited holdings of the kind name for the permission, with the roles' powers live: empty
     * where they name none, or the powers are not live.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  HoldingLimitKind  $kind  The kind of record the limits name.
     * @return ?list<string>
     */
    public function limitedTo(Caller $caller, Permission $permission, HoldingLimitKind $kind): ?array;
}
