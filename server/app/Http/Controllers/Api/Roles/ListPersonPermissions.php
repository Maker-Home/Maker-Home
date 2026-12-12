<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Contracts\Permissions\StatusPermissions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Reference;
use App\Http\Resources\Roles\PersonPermission;
use App\Http\Resources\Roles\PersonPermissionList;
use App\Http\Resources\Roles\RoleGrantLimit;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Permissions\CertificationSourceResources;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Api\Caller;
use App\Support\Api\SectionPager;
use App\Support\Permissions\CertificationGrantSource;
use App\Support\Permissions\LimitedGrant;
use App\Support\Permissions\PersonGrants;
use App\Support\Refusal;

/**
 * List what a person may do through their roles, their certifications and their standing (docs/design.md
 * PRM-3, PRM-5, PRM-8, PRM-11, DIR-2): each permission their roles or their certifications give now, in
 * the catalogue's order, with the roles and the certifications that give it, a certification with where it
 * gives it, until when it counts and its last use, and, for one that only limited holdings give, the
 * records it is limited to; and each permission they
 * hold by being in good standing or in grace, marked so, with no roles where no role gives it, as the
 * permission function answers ({@see StatusPermissions}). A person reads their own, which is how a
 * screen decides what to show. What a relationship to a record gives is not listed: it is
 * answered for each record by the permission function. The list is about the person, so a person whose
 * name the caller may not see is refused, by the API layer (R129).
 */
final readonly class ListPersonPermissions
{
    /**
     * @param  RoleGrantReader  $grants  What the person's roles give.
     * @param  StatusPermissions  $status  What the person holds by their standing.
     * @param  SectionPager  $pager  Pages the list.
     * @param  CertificationSourceResources  $certifications  The certifications that give each, for the page.
     */
    public function __construct(
        private RoleGrantReader $grants,
        private StatusPermissions $status,
        private SectionPager $pager,
        private CertificationSourceResources $certifications,
    ) {}

    /**
     * One page of the person's permissions.
     *
     * @param  Person  $personId  The person the path named.
     * @param  PagedListRequest  $request  The page.
     * @return PersonPermissionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(Person $personId, PagedListRequest $request): PersonPermissionList|Refusal
    {
        $held = $this->grants->of($personId->id);
        $byStatus = $this->status->listGrantedByStatus($personId);
        $rows = [];
        foreach (Permission::cases() as $permission) {
            $status = in_array($permission, $byStatus, true);
            if ($held->isGranted($permission)) {
                $rows[] = [$permission, array_map(Reference::of(...), $held->listRolesGranting($permission)), self::certificationsEverywhere($held, $permission), [], $status];

                continue;
            }
            $limited = $held->listLimitedGrants($permission);
            if ($limited !== [] || $status) {
                $rows[] = [$permission, self::rolesOf($limited), self::certificationsOf($limited), $status ? [] : self::limitsOf($limited), $status];
            }
        }
        $page = $this->pager->page([$rows], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<array{0: Permission, 1: list<Reference>, 2: list<CertificationGrantSource>, 3: list<RoleGrantLimit>, 4: bool}> $items */
        $items = $page->items;
        $certifications = $this->certifications->of(array_map(static fn (array $row): array => $row[2], $items), Caller::of($request));
        $resources = [];
        foreach ($items as $index => [$permission, $roles, , $limits, $status]) {
            $resources[] = new PersonPermission($permission, $roles, $certifications[$index] ?? [], $limits, $status, $personId->publicId());
        }

        return new PersonPermissionList($resources, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }

    /**
     * The certifications that give a permission everywhere, each with the holding that does.
     *
     * @param  PersonGrants  $held  What the person holds.
     * @param  Permission  $permission  The permission.
     * @return list<CertificationGrantSource>
     */
    private static function certificationsEverywhere(PersonGrants $held, Permission $permission): array
    {
        $permissionGrants = [];
        foreach ($held->listCertificationsGranting($permission) as $certification) {
            foreach ($held->certifiedHoldings[$certification->id] ?? [] as $holdingKey) {
                $permissionGrants[] = [$certification, $holdingKey, null];
            }
        }

        return CertificationGrantSource::gathered($permissionGrants);
    }

    /**
     * The certifications of some limited holdings, each once, in the order first met, with where each
     * gives it.
     *
     * @param  list<LimitedGrant>  $limited  The limited holdings.
     * @return list<CertificationGrantSource>
     */
    private static function certificationsOf(array $limited): array
    {
        $permissionGrants = [];
        foreach ($limited as $permissionGrant) {
            if ($permissionGrant->source instanceof Certification) {
                $permissionGrants[] = [$permissionGrant->source, $permissionGrant->ref->key, $permissionGrant->limit];
            }
        }

        return CertificationGrantSource::gathered($permissionGrants);
    }

    /**
     * The roles of some limited holdings, each once, in the order first met; a certification's is not a
     * role's.
     *
     * @param  list<LimitedGrant>  $limited  The limited holdings.
     * @return list<Reference>
     */
    private static function rolesOf(array $limited): array
    {
        $roles = [];
        foreach ($limited as $permissionGrant) {
            if ($permissionGrant->source instanceof Role) {
                $roles[$permissionGrant->source->id] ??= Reference::of($permissionGrant->source);
            }
        }

        return array_values($roles);
    }

    /**
     * The limits of some limited holdings, each once, in the order first met.
     *
     * @param  list<LimitedGrant>  $limited  The limited holdings.
     * @return list<RoleGrantLimit>
     */
    private static function limitsOf(array $limited): array
    {
        $limits = [];
        foreach ($limited as $permissionGrant) {
            $limits[$permissionGrant->limit->key()] ??= RoleGrantLimit::of($permissionGrant->limit);
        }

        return array_values($limits);
    }
}
