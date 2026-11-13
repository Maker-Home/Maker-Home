<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\Role;
use App\Http\Resources\Roles\RoleList;
use App\Models\Permissions\Role as RoleRecord;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * List the roles in use (docs/design.md PRM-3), oldest first. The list names no record, so only a
 * caller who holds `system.role.view` for everyone sees it.
 */
final readonly class ListRoles
{
    /**
     * @param  PermissionFunction  $permissions  Whether the caller holds the permission for everyone.
     * @param  RoleService  $roles  The roles.
     * @param  RoleHoldings  $holdings  The permissions apart each carries.
     */
    public function __construct(
        private PermissionFunction $permissions,
        private RoleService $roles,
        private RoleHoldings $holdings,
    ) {}

    /**
     * One page of the roles.
     *
     * @param  PagedListRequest  $request  The page.
     * @return RoleList|Refusal A refusal with code `permissionMissing` for a caller who holds the
     *                          permission only through a relationship, or `malformed` for a cursor this
     *                          list did not give.
     */
    public function __invoke(PagedListRequest $request): RoleList|Refusal
    {
        if (! $this->permissions->holdsForEveryRecord(Caller::of($request), Permission::SystemRoleView)) {
            return StandardRefusals::permissionMissing(Permission::SystemRoleView);
        }
        $page = $this->roles->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $roles = $page->items;
        $apart = $this->holdings->apartOf($roles);

        return new RoleList(array_map(static fn (RoleRecord $role): Role => Role::of($role, $apart[$role->id] ?? []), $roles), $page->nextCursor);
    }
}
