<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\PermissionHolder;
use App\Http\Resources\Roles\PermissionHolderList;
use App\Services\Permissions\RoleHoldings;
use App\Support\JobQueue\SectionPager;
use App\Support\Refusal;

/**
 * List who holds a permission (docs/design.md PRM-8): every person whose roles give it now, with the
 * roles that do, in the order the people were first recorded.
 * A holding names its person whole, so one whose person's name the caller may not see is left out of the
 * page by the answer writer (R129).
 */
final readonly class ListPermissionHolders
{
    /**
     * @param  RoleHoldings  $holdings  Who holds what.
     * @param  SectionPager  $pager  Pages the list.
     */
    public function __construct(
        private RoleHoldings $holdings,
        private SectionPager $pager,
    ) {}

    /**
     * One page of the holders.
     *
     * @param  Permission  $permissionKey  The permission the path named.
     * @param  PagedListRequest  $request  The page.
     * @return PermissionHolderList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(Permission $permissionKey, PagedListRequest $request): PermissionHolderList|Refusal
    {
        $page = $this->pager->page([array_map(PermissionHolder::of(...), $this->holdings->holders($permissionKey))], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<PermissionHolder> $items */
        $items = $page->items;

        return new PermissionHolderList($items, $page->nextCursor);
    }
}
