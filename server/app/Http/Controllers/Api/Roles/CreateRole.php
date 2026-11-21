<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\CreateRoleRequest;
use App\Http\Resources\Roles\Role;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Permissions\RoleNeeds;
use App\Services\Permissions\RoleService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Create a role (docs/design.md PRM-3, PRM-7): a name, a level in each area, the permissions that stand
 * apart which it carries, and the certifications it needs. Only a holder of the global admin permission does, as the permission
 * function answers.
 */
final readonly class CreateRole
{
    /**
     * @param  RoleService  $roles  The roles.
     * @param  ActedByCaller  $actors  Who is making it: the caller's person, or an integration key.
     * @param  RoleNeeds  $needs  The certifications it needs.
     */
    public function __construct(
        private RoleService $roles,
        private ActedByCaller $actors,
        private RoleNeeds $needs,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateRoleRequest  $request  The role.
     * @return Role|Refusal A refusal with code `permissionMissing` when the caller no longer holds the
     *                      global admin permission by the time the change runs, or `unknownReference`
     *                      naming the field of a certification it would need that is deleted or never made.
     */
    public function __invoke(CreateRoleRequest $request): Role|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $definition = $request->definition();
        $role = $this->roles->createAs($definition, $by, $request->needsCertifications() ?? []);

        return $role instanceof Refusal ? $role : Role::of($role, $definition->permissionsApart, $this->needs->of([$role])[$role->id] ?? []);
    }
}
