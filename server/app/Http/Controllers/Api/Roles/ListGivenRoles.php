<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\ListGivenRolesRequest;
use App\Http\Resources\Roles\GivenRole;
use App\Http\Resources\Roles\GivenRoleList;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Refusal;

/**
 * List every admin with their roles (docs/design.md PRM-8): every holding that counts now, oldest first,
 * of one role if asked, so that powers nobody uses can be taken back. A role that is not in use holds
 * nothing to list. The list names no person, so the API layer lets only a caller who holds
 * `system.role.view` for everyone reach it.
 * A holding names its person whole, so one whose person's name the caller may not see is left out of the
 * page by the answer writer (R129).
 */
final readonly class ListGivenRoles
{
    /**
     * @param  RoleService  $roles  Finds the role asked for.
     * @param  RoleGrantService  $grants  The holdings.
     */
    public function __construct(
        private RoleService $roles,
        private RoleGrantService $grants,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListGivenRolesRequest  $request  The role, if one, and the page.
     * @return GivenRoleList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListGivenRolesRequest $request): GivenRoleList|Refusal
    {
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
