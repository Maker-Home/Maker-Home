<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Contracts\Permissions\StandingPermissions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\GivenRoleLimit;
use App\Http\Resources\Roles\PersonPermission;
use App\Http\Resources\Roles\PersonPermissionList;
use App\Http\Resources\Roles\RoleSummary;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Permissions\CertificationSourceAnswers;
use App\Services\Permissions\RoleHoldings;
use App\Support\Api\Caller;
use App\Support\Api\SectionPager;
use App\Support\Permissions\CertificationGiven;
use App\Support\Permissions\LimitedGiving;
use App\Support\Permissions\PersonHoldings;
use App\Support\Refusal;

/**
 * List what a person may do through their roles, their certifications and their standing (docs/design.md
 * PRM-3, PRM-5, PRM-8, PRM-11, DIR-2): each permission their roles or their certifications give now, in
 * the catalogue's order, with the roles and the certifications that give it, a certification with where it
 * gives it, until when it counts and its last use, and, for one that only limited holdings give, the
 * records it is limited to; and each permission they
 * hold by being in good standing or in grace, marked so, with no roles where no role gives it, as the
 * permission function answers ({@see StandingPermissions}). A person reads their own, which is how a
 * screen decides what to show. What a relationship to a record gives is not listed: it is
 * answered for each record by the permission function. The list is about the person, so a person whose
 * name the caller may not see is refused, by the API layer (R129).
 */
final readonly class ListPersonPermissions
{
    /**
     * @param  RoleHoldings  $holdings  What the person's roles give.
     * @param  StandingPermissions  $standing  What the person holds by their standing.
     * @param  SectionPager  $pager  Pages the list.
     * @param  CertificationSourceAnswers  $certifications  The certifications that give each, for the page.
     */
    public function __construct(
        private RoleHoldings $holdings,
        private StandingPermissions $standing,
        private SectionPager $pager,
        private CertificationSourceAnswers $certifications,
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
        $byStanding = $this->standing->heldByStanding($personId);
        $rows = [];
        foreach (Permission::cases() as $permission) {
            $standing = in_array($permission, $byStanding, true);
            if ($held->gives($permission)) {
                $rows[] = [$permission, array_map(RoleSummary::of(...), $held->rolesGiving($permission)), self::certificationsEverywhere($held, $permission), [], $standing];

                continue;
            }
            $limited = $held->givesWithin($permission);
            if ($limited !== [] || $standing) {
                $rows[] = [$permission, self::rolesOf($limited), self::certificationsOf($limited), $standing ? [] : self::limitsOf($limited), $standing];
            }
        }
        $page = $this->pager->page([$rows], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<array{0: Permission, 1: list<RoleSummary>, 2: list<CertificationGiven>, 3: list<GivenRoleLimit>, 4: bool}> $items */
        $items = $page->items;
        $certifications = $this->certifications->of(array_map(static fn (array $row): array => $row[2], $items), Caller::of($request));
        $answers = [];
        foreach ($items as $index => [$permission, $roles, , $limits, $standing]) {
            $answers[] = new PersonPermission($permission, $roles, $certifications[$index] ?? [], $limits, $standing, $personId->publicId());
        }

        return new PersonPermissionList($answers, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }

    /**
     * The certifications that give a permission everywhere, each with the holding that does.
     *
     * @param  PersonHoldings  $held  What the person holds.
     * @param  Permission  $permission  The permission.
     * @return list<CertificationGiven>
     */
    private static function certificationsEverywhere(PersonHoldings $held, Permission $permission): array
    {
        $givings = [];
        foreach ($held->certificationsGiving($permission) as $certification) {
            foreach ($held->certifiedHoldings[$certification->id] ?? [] as $holdingKey) {
                $givings[] = [$certification, $holdingKey, null];
            }
        }

        return CertificationGiven::gathered($givings);
    }

    /**
     * The certifications of some limited holdings, each once, in the order first met, with where each
     * gives it.
     *
     * @param  list<LimitedGiving>  $limited  The limited holdings.
     * @return list<CertificationGiven>
     */
    private static function certificationsOf(array $limited): array
    {
        $givings = [];
        foreach ($limited as $giving) {
            if ($giving->source instanceof Certification) {
                $givings[] = [$giving->source, $giving->ref->key, $giving->limit];
            }
        }

        return CertificationGiven::gathered($givings);
    }

    /**
     * The roles of some limited holdings, each once, in the order first met; a certification's is not a
     * role's.
     *
     * @param  list<LimitedGiving>  $limited  The limited holdings.
     * @return list<RoleSummary>
     */
    private static function rolesOf(array $limited): array
    {
        $roles = [];
        foreach ($limited as $giving) {
            if ($giving->source instanceof Role) {
                $roles[$giving->source->id] ??= RoleSummary::of($giving->source);
            }
        }

        return array_values($roles);
    }

    /**
     * The limits of some limited holdings, each once, in the order first met.
     *
     * @param  list<LimitedGiving>  $limited  The limited holdings.
     * @return list<GivenRoleLimit>
     */
    private static function limitsOf(array $limited): array
    {
        $limits = [];
        foreach ($limited as $giving) {
            $limits[$giving->limit->key()] ??= GivenRoleLimit::of($giving->limit);
        }

        return array_values($limits);
    }
}
