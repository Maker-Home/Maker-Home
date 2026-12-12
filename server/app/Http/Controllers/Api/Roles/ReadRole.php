<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Resources\Roles\Role;
use App\Models\Permissions\Role as RoleRecord;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleNeeds;

/**
 * Read one role in use (docs/design.md PRM-3).
 *
 * A retired role is not found, like one that never was. Who holds it is listed by listGivenRoles, kept
 * to the role.
 */
final readonly class ReadRole
{
    /**
     * @param  RoleGrantReader  $grants  The permissions it holds.
     * @param  RoleNeeds  $needs  The certifications it needs.
     */
    public function __construct(
        private RoleGrantReader $grants,
        private RoleNeeds $needs,
    ) {}

    /**
     * The role.
     *
     * @param  RoleRecord  $roleId  The role the path named.
     */
    public function __invoke(RoleRecord $roleId): Role
    {
        return Role::of($roleId, $this->grants->listPermissionsByRole([$roleId])[$roleId->id] ?? [], $this->needs->of([$roleId])[$roleId->id] ?? []);
    }
}
