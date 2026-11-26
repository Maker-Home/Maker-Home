<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\PermissionHolder;
use App\Http\Resources\Roles\PermissionHolderList;
use App\Services\Permissions\CertificationSourceAnswers;
use App\Services\Permissions\HoldingNames;
use App\Services\Permissions\RoleHoldings;
use App\Support\Api\Caller;
use App\Support\Api\SectionPager;
use App\Support\Permissions\PermissionHolding;
use App\Support\Refusal;

/**
 * List who holds a permission (docs/design.md PRM-8): every person whose roles or certifications give it
 * now, with the roles and the certifications that do, in the order the people were first recorded.
 * A holding names its person whole, so one whose person's name the caller may not see is in no page and
 * no count: the holders are kept to the people the caller may name before the page is cut (R129).
 */
final readonly class ListPermissionHolders
{
    /**
     * @param  RoleHoldings  $holdings  Who holds what.
     * @param  SectionPager  $pager  Pages the list.
     * @param  HoldingNames  $names  Whose holdings the caller may be told of.
     * @param  CertificationSourceAnswers  $certifications  The certifications that give it, for the page.
     */
    public function __construct(
        private RoleHoldings $holdings,
        private SectionPager $pager,
        private HoldingNames $names,
        private CertificationSourceAnswers $certifications,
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
        $shown = $this->names->shownTo(Caller::of($request));
        $holders = array_values(array_filter($this->holdings->holders($permissionKey), static fn (PermissionHolding $holding): bool => $shown($holding->person)));
        $page = $this->pager->page([$holders], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<PermissionHolding> $items */
        $items = $page->items;
        $certifications = $this->certifications->of(array_map(static fn (PermissionHolding $holding): array => $holding->certifications, $items), Caller::of($request));

        return new PermissionHolderList(array_map(static fn (PermissionHolding $holding, int $row): PermissionHolder => PermissionHolder::of($holding, $certifications[$row] ?? []), $items, array_keys($items)), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
