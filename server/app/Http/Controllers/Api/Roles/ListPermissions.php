<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission as PermissionKey;
use App\Enums\Permissions\CatalogueLevel;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\Permission;
use App\Http\Resources\Roles\PermissionList;
use App\Services\Contract\CatalogueBlock;
use App\Services\Contract\DeclaredTypes;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\JobQueue\SectionPager;
use App\Support\Refusal;

/**
 * List the catalogue of permissions (docs/design.md PRM-1, PRM-8): every row of `x-catalogues.permissions`,
 * in the catalogue's order, for the screen that sets what a role may do.
 *
 * The list names no record, so a relationship reaches none of it: only a caller who holds
 * `system.role.view` for everyone sees it, which the permission function answers.
 */
final readonly class ListPermissions
{
    /**
     * @param  PermissionFunction  $permissions  Whether the caller holds the permission for everyone.
     * @param  CatalogueBlock  $catalogue  Which permissions are for a person only.
     * @param  DeclaredTypes  $types  Reads each permission's meaning.
     * @param  SectionPager  $pager  Pages the list.
     */
    public function __construct(
        private PermissionFunction $permissions,
        private CatalogueBlock $catalogue,
        private DeclaredTypes $types,
        private SectionPager $pager,
    ) {}

    /**
     * One page of the catalogue.
     *
     * @param  PagedListRequest  $request  The page.
     * @return PermissionList|Refusal A refusal with code `permissionMissing` for a caller who holds the
     *                                permission only through a relationship, or `malformed` for a cursor
     *                                this list did not give.
     */
    public function __invoke(PagedListRequest $request): PermissionList|Refusal
    {
        if (! $this->permissions->holdsForEveryRecord(Caller::of($request), PermissionKey::SystemRoleView)) {
            return StandardRefusals::permissionMissing(PermissionKey::SystemRoleView);
        }
        $rows = array_map(fn (PermissionKey $key): Permission => new Permission(
            $key,
            $key->area(),
            CatalogueLevel::of($key),
            $key->relationships(),
            $this->catalogue->personOnly($key),
            $key->readsPersonalData(),
            $this->types->meaning(new \ReflectionEnumBackedCase(PermissionKey::class, $key->name)) ?? '',
        ), PermissionKey::cases());
        $page = $this->pager->page([$rows], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<Permission> $items */
        $items = $page->items;

        return new PermissionList($items, $page->nextCursor);
    }
}
