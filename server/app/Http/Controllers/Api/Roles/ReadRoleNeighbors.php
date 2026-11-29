<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleService;

/**
 * Read where a role stands in the list of roles (docs/design.md ADM-1, PRM-3): the roles before and after it in
 * the list's own order, the oldest first, its place and the total, so that a role's page can step through the
 * list. The list takes no filter and shows every caller who may read it every role in use, so the read takes
 * no field and is read as the list is, under its permission. A deleted role is in no list and is not found,
 * as reading it is. Each neighbor is named by its name, as the list's row gives it. The list is worked out
 * afresh and nothing is kept.
 */
final readonly class ReadRoleNeighbors
{
    /**
     * @param  RoleService  $roles  The list.
     */
    public function __construct(private RoleService $roles) {}

    /**
     * The role's place.
     *
     * @param  Role  $roleId  The role the path named.
     */
    public function __invoke(Role $roleId): ListNeighbors
    {
        $neighbors = $this->roles->neighbors($roleId);

        return ListNeighbors::of($neighbors->map(static fn (Role $role): ListNeighbor => new ListNeighbor($role->publicId(), $role->name)));
    }
}
