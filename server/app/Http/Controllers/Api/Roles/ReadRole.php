<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Resources\Roles\Role;
use App\Models\Permissions\Role as RoleRecord;
use App\Services\Permissions\RoleHoldings;

/**
 * Read one role in use (docs/design.md PRM-3).
 *
 * A retired role is not found, like one that never was. Who holds it is listed by listGivenRoles, kept
 * to the role.
 */
final readonly class ReadRole
{
    /**
     * @param  RoleHoldings  $holdings  The permissions apart it carries.
     */
    public function __construct(private RoleHoldings $holdings) {}

    /**
     * The role.
     *
     * @param  RoleRecord  $roleId  The role the path named.
     */
    public function __invoke(RoleRecord $roleId): Role
    {
        return Role::of($roleId, $this->holdings->apartOf([$roleId])[$roleId->id] ?? []);
    }
}
