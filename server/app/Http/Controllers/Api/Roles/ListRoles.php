<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\Role;
use App\Http\Resources\Roles\RoleList;
use App\Models\Permissions\Role as RoleRecord;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleNeeds;
use App\Services\Permissions\RoleService;
use App\Support\Refusal;

/**
 * List the roles in use (docs/design.md PRM-3), oldest first. The list names no record, so only a caller who
 * holds `system.role.view` for everyone reaches it.
 */
final readonly class ListRoles
{
    /**
     * @param  RoleService  $roles  The roles.
     * @param  RoleGrantReader  $grants  The permissions each holds.
     * @param  RoleNeeds  $needs  The certifications each needs.
     */
    public function __construct(
        private RoleService $roles,
        private RoleGrantReader $grants,
        private RoleNeeds $needs,
    ) {}

    /**
     * One page of the roles.
     *
     * @param  PagedListRequest  $request  The page.
     * @return RoleList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): RoleList|Refusal
    {
        $page = $this->roles->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $roles = $page->items;
        $apart = $this->grants->listPermissionsByRole($roles);
        $needs = $this->needs->of($roles);

        return new RoleList(array_map(static fn (RoleRecord $role): Role => Role::of($role, $apart[$role->id] ?? [], $needs[$role->id] ?? []), $roles), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
