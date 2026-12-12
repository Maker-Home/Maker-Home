<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Support\Permissions\PermissionGrant;

/**
 * What a person holds through their roles alone (docs/design.md PRM-5, PRM-7), as another part reads it
 * where a power must trace back to an appointment: a certification that carries permissions is granted
 * only by a person who holds them by a role, so holding them through a certification never counts there.
 * The permissions part answers it from the same role holdings every permission question reads.
 */
interface RoleGrants
{
    /**
     * What a person's roles give them now: each permission given everywhere, or under the limit of the
     * holding that gives it. A certification gives nothing here.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<PermissionGrant>
     */
    public function listGrantedByRoles(int $personKey): array;
}
