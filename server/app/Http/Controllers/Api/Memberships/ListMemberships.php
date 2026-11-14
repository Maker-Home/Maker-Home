<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Memberships\ListMembershipsRequest;
use App\Http\Resources\Memberships\Membership;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List and search memberships (docs/design.md ADM-1, API-5, MEM-6): every membership, by plan, standing
 * and household. Standing is derived as the list is read; a list kept to one standing may give a page
 * shorter than asked, with a cursor to read on from. Every field a filter or the order reads is of the
 * visibility class `account`, so a filter or an order is refused to a caller who may not see that class
 * for everyone, as the permission function says, naming the permission that would show it (SEC-10,
 * API-5): the count of a page would otherwise tell them what the rows do not.
 */
final readonly class ListMemberships
{
    /**
     * @param  MembershipService  $memberships  The memberships.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the account class for everyone.
     */
    public function __construct(
        private MembershipService $memberships,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the memberships.
     *
     * @param  ListMembershipsRequest  $request  The filters, the order and the page.
     * @return Page<Membership>|Refusal A refusal with code `permissionMissing` for a filter or an order
     *                                  the caller may not see the fields of, `secondFactorNeeded` where
     *                                  only their roles would let them and those powers are not live, or
     *                                  `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListMembershipsRequest $request): Page|Refusal
    {
        $filter = $request->filter();
        if ($filter->readsFields()) {
            $everyone = $this->permissions->holdsForEveryRecord(Caller::of($request), VisibilityClass::Account->seenWith());
            if ($everyone !== true) {
                return $everyone;
            }
        }
        $page = $this->memberships->page($filter, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(Membership::of(...), $page->items), $page->nextCursor);
    }
}
