<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\PermissionHolder;
use App\Http\Resources\Roles\PermissionHolderList;
use App\Services\Permissions\CertificationSourceResources;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Api\Caller;
use App\Support\Api\SectionPager;
use App\Support\Permissions\PermissionHolderGrants;
use App\Support\Refusal;

/**
 * List who holds a permission (docs/design.md PRM-8): every person whose roles or certifications give it
 * now, with the roles and the certifications that do, in the order the people were first recorded.
 * Each holder is a reference, given as every reference to a person is (SEC-10): to a caller not signed in,
 * only its own person, kept before the page is cut.
 */
final readonly class ListPermissionHolders
{
    /**
     * @param  RoleGrantReader  $grants  Who holds what.
     * @param  SectionPager  $pager  Pages the list.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  CertificationSourceResources  $certifications  The certifications that give it, for the page.
     */
    public function __construct(
        private RoleGrantReader $grants,
        private SectionPager $pager,
        private PersonMentions $mentions,
        private CertificationSourceResources $certifications,
    ) {}

    /**
     * One page of the holders.
     *
     * @param  Permission  $permissionKey  The permission the path named.
     * @param  PagedListRequest  $request  The page.
     * @return PermissionHolderList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(Permission $permissionKey, PagedListRequest $request): PermissionHolderList|Refusal
    {
        $shown = $this->mentions->givenTo(Caller::of($request));
        $holders = array_values(array_filter($this->grants->listHolders($permissionKey), static fn (PermissionHolderGrants $holderGrants): bool => $shown($holderGrants->person)));
        $page = $this->pager->page([$holders], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<PermissionHolderGrants> $items */
        $items = $page->items;
        $certifications = $this->certifications->of(array_map(static fn (PermissionHolderGrants $holderGrants): array => $holderGrants->certifications, $items), Caller::of($request));

        return new PermissionHolderList(array_map(static fn (PermissionHolderGrants $holderGrants, int $row): PermissionHolder => PermissionHolder::of($holderGrants, $certifications[$row] ?? []), $items, array_keys($items)), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
