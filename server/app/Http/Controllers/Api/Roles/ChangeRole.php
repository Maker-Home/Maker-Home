<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\ChangeRoleRequest;
use App\Http\Resources\Roles\Role;
use App\Models\Permissions\Role as RoleRecord;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\Refusal;

/**
 * Change what a role may do (docs/design.md PRM-3, PRM-7, SEC-21): only what is sent is changed, and it
 * takes effect on the next request of everyone who holds the role.
 */
final readonly class ChangeRole
{
    /**
     * @param  RoleService  $roles  The roles.
     * @param  RoleHoldings  $holdings  The permissions apart it carries afterwards.
     */
    public function __construct(
        private RoleService $roles,
        private RoleHoldings $holdings,
    ) {}

    /**
     * Change it.
     *
     * @param  RoleRecord  $roleId  The role the path named.
     * @param  ChangeRoleRequest  $request  What to change.
     * @return Role|Refusal A refusal with code `lastSystemAdmin` when the role would stop carrying the
     *                      global admin permission and nobody else would hold it with no end.
     */
    public function __invoke(RoleRecord $roleId, ChangeRoleRequest $request): Role|Refusal
    {
        $changed = $this->roles->change($roleId, $request->name(), $request->levels(), $request->permissionsApart());
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return Role::of($changed, $this->holdings->apartOf([$changed])[$changed->id] ?? []);
    }
}
