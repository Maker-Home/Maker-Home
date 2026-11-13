<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Roles\ListGivenRolesRequest;
use App\Http\Resources\Roles\GivenRole;
use App\Http\Resources\Roles\GivenRoleList;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * List every admin with their roles (docs/design.md PRM-8): every holding that counts now, oldest first,
 * of one role if asked, so that powers nobody uses can be taken back. A role that is not in use holds
 * nothing to list. The list names no person, so only a caller who holds `system.role.view` for everyone
 * sees it.
 */
final readonly class ListGivenRoles
{
    /**
     * @param  PermissionFunction  $permissions  Whether the caller holds the permission for everyone.
     * @param  RoleService  $roles  Finds the role asked for.
     * @param  RoleGrantService  $grants  The holdings.
     */
    public function __construct(
        private PermissionFunction $permissions,
        private RoleService $roles,
        private RoleGrantService $grants,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListGivenRolesRequest  $request  The role, if one, and the page.
     * @return GivenRoleList|Refusal A refusal with code `permissionMissing` for a caller who holds the
     *                               permission only through a relationship, or `malformed` for a cursor
     *                               this list did not give.
     */
    public function __invoke(ListGivenRolesRequest $request): GivenRoleList|Refusal
    {
        if (! $this->permissions->holdsForEveryRecord(Caller::of($request), Permission::SystemRoleView)) {
            return StandardRefusals::permissionMissing(Permission::SystemRoleView);
        }
        $roleId = $request->roleId();
        $role = $roleId === null ? null : $this->roles->find($roleId);
        if ($roleId !== null && $role === null) {
            return new GivenRoleList([], null);
        }
        $page = $this->grants->page($request->page(), $role);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new GivenRoleList(array_map(GivenRole::of(...), $page->items), $page->nextCursor);
    }
}
