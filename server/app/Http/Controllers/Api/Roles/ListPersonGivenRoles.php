<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\GivenRole;
use App\Http\Resources\Roles\GivenRoleList;
use App\Models\People\Person;
use App\Services\Permissions\HoldingNames;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * List the roles a person holds now (docs/design.md PRM-4, PRM-8), oldest first. A person holds several
 * and has the most any gives. A person reads their own; anyone else's needs `system.role.view`, as the
 * permission function answers for the person the path named. A holding names its person whole, so a
 * person whose name the caller may not see is not found (R129).
 */
final readonly class ListPersonGivenRoles
{
    /**
     * @param  RoleGrantService  $grants  The holdings.
     * @param  HoldingNames  $names  Whether the caller may be told of the person's holdings.
     */
    public function __construct(
        private RoleGrantService $grants,
        private HoldingNames $names,
    ) {}

    /**
     * One page of the person's holdings.
     *
     * @param  Person  $personId  The person the path named.
     * @param  PagedListRequest  $request  The page.
     * @return GivenRoleList|Refusal A refusal with code `malformed` for a cursor this list did not give,
     *                               or `notFound` for a person whose name the caller may not see.
     */
    public function __invoke(Person $personId, PagedListRequest $request): GivenRoleList|Refusal
    {
        if (! $this->names->shown(Caller::of($request), $personId)) {
            return StandardRefusals::notFound();
        }
        $page = $this->grants->page($request->page(), null, $personId);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new GivenRoleList(array_map(GivenRole::of(...), $page->items), $page->nextCursor);
    }
}
