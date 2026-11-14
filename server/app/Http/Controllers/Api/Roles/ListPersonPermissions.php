<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\PersonPermission;
use App\Http\Resources\Roles\PersonPermissionList;
use App\Http\Resources\Roles\RoleSummary;
use App\Models\People\Person;
use App\Services\Permissions\RoleHoldings;
use App\Support\JobQueue\SectionPager;
use App\Support\Refusal;

/**
 * List what a person may do through their roles (docs/design.md PRM-8, PRM-11): each permission their
 * roles give now, in the catalogue's order, with the roles that give it. A person reads their own, which
 * is how a screen decides what to show. What a relationship to a record gives is not listed: it is
 * answered for each record by the permission function. The list is about the person, so a person whose
 * name the caller may not see is not found, by the API layer (R129).
 */
final readonly class ListPersonPermissions
{
    /**
     * @param  RoleHoldings  $holdings  What the person's roles give.
     * @param  SectionPager  $pager  Pages the list.
     */
    public function __construct(
        private RoleHoldings $holdings,
        private SectionPager $pager,
    ) {}

    /**
     * One page of the person's permissions.
     *
     * @param  Person  $personId  The person the path named.
     * @param  PagedListRequest  $request  The page.
     * @return PersonPermissionList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(Person $personId, PagedListRequest $request): PersonPermissionList|Refusal
    {
        $held = $this->holdings->of($personId->id);
        $rows = [];
        foreach ($held->given as $key => $roles) {
            $rows[] = new PersonPermission(Permission::from($key), array_map(RoleSummary::of(...), $roles), $personId->publicId());
        }
        $page = $this->pager->page([$rows], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<PersonPermission> $items */
        $items = $page->items;

        return new PersonPermissionList($items, $page->nextCursor);
    }
}
