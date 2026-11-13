<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\CreateRoleRequest;
use App\Http\Resources\Roles\Role;
use App\Services\Permissions\ActingPerson;
use App\Services\Permissions\RoleService;
use App\Support\Refusal;

/**
 * Create a role (docs/design.md PRM-3, PRM-7): a name, a level in each area, and the permissions that
 * stand apart which it carries. Only a holder of the global admin permission does, as the permission
 * function answers.
 */
final readonly class CreateRole
{
    /**
     * @param  RoleService  $roles  The roles.
     * @param  ActingPerson  $acting  The person making it.
     */
    public function __construct(
        private RoleService $roles,
        private ActingPerson $acting,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateRoleRequest  $request  The role.
     * @return Role|Refusal A refusal with code `permissionMissing` when the caller no longer holds the
     *                      global admin permission by the time the change runs.
     */
    public function __invoke(CreateRoleRequest $request): Role|Refusal
    {
        $definition = $request->definition();
        $role = $this->roles->createAs($definition, $this->acting->of($request));

        return $role instanceof Refusal ? $role : Role::of($role, $definition->permissionsApart);
    }
}
