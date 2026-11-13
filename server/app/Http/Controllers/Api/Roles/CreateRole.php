<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\CreateRoleRequest;
use App\Http\Resources\Roles\Role;
use App\Services\Permissions\RoleService;

/**
 * Create a role (docs/design.md PRM-3, PRM-7): a name, a level in each area, and the permissions that
 * stand apart which it carries. Only a holder of the global admin permission does, as the permission
 * function answers.
 */
final readonly class CreateRole
{
    /**
     * @param  RoleService  $roles  The roles.
     */
    public function __construct(private RoleService $roles) {}

    /**
     * Make it.
     *
     * @param  CreateRoleRequest  $request  The role.
     */
    public function __invoke(CreateRoleRequest $request): Role
    {
        $definition = $request->definition();

        return Role::of($this->roles->create($definition), $definition->permissionsApart);
    }
}
