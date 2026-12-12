<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\ChangeRoleRequest;
use App\Http\Resources\Roles\Role;
use App\Models\Permissions\Role as RoleRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleNeeds;
use App\Services\Permissions\RoleService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change what a role may do (docs/design.md PRM-3, PRM-7, SEC-21, R58): only what is sent is changed, and
 * it takes effect on the next request of everyone who holds the role. Nobody raises what a role they
 * hold gives; lowering it is allowed. A role that carries the global admin permission has all
 * permissions whatever else it lists, so a change of its permissions is refused; its name still changes (D295).
 * What it needs is set whole (PRM-7), and the holders it stops stop at their next request.
 */
final readonly class ChangeRole
{
    /**
     * @param  RoleService  $roles  The roles.
     * @param  RoleGrantReader  $grants  The permissions it holds afterwards.
     * @param  ActedByCaller  $actors  Who is changing it: the caller's person, or an integration key.
     * @param  RoleNeeds  $needs  The certifications it needs afterwards.
     */
    public function __construct(
        private RoleService $roles,
        private RoleGrantReader $grants,
        private ActedByCaller $actors,
        private RoleNeeds $needs,
    ) {}

    /**
     * Change it.
     *
     * @param  RoleRecord  $roleId  The role the path named.
     * @param  ChangeRoleRequest  $request  What to change.
     * @return Role|Refusal A refusal with code `roleHasAllPermissions` for a list that gives a role that
     *                      carries the global admin permission any other beside a frontend key's marks, `ownRoles` for a raise of a
     *                      role the caller holds, or `lastSystemAdmin` when the role would stop carrying the global admin
     *                      permission and nobody else would hold it with no end, or `unknownReference`
     *                      naming the field of a certification it would need that is deleted or never made.
     */
    public function __invoke(RoleRecord $roleId, ChangeRoleRequest $request): Role|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $changed = $this->roles->change($roleId, $request->name(), $request->permissions(), $by, $request->needsCertifications());
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return Role::of($changed, $this->grants->listPermissionsByRole([$changed])[$changed->id] ?? [], $this->needs->of([$changed])[$changed->id] ?? []);
    }
}
