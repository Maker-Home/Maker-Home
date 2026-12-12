<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Support\Api\Caller;

/**
 * Which records of one type a caller's limited holdings reach (docs/design.md PRM-5, D109, D126): the
 * permission function's own answer, for a list that keeps to a caller's limits, as an area's steward's
 * list of tools keeps to their area.
 */
interface LimitedAuthorization
{
    /**
     * Null where the caller holds the permission for every record. Otherwise the public ids that the
     * caller's limited holdings of the type name for the permission, with the roles' powers live: empty
     * where they name none, or the powers are not live.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  HoldingLimitType  $type  The type of record the limits name.
     * @return ?list<string>
     */
    public function listLimitedRecordIds(Caller $caller, Permission $permission, HoldingLimitType $type): ?array;
}
