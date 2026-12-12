<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\ListMembershipsRequest;
use App\Http\Resources\Memberships\Membership;
use App\Services\Memberships\MembershipListVisibility;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List and search memberships (docs/design.md ADM-1, API-5, MEM-6): every membership, by plan, standing
 * and household. Standing is derived as the list is read; a list kept to one standing may give a page
 * shorter than asked, with a cursor to read on from. Every field of a membership, and so every field a
 * filter or the order reads, is of the visibility class `account`, so the list is refused, filtered or
 * not, to a caller who may not see that class for everyone, as the permission function says, naming
 * the permission that would show it (SEC-10, API-5): its rows would otherwise be empty objects whose
 * count, and the count of a filtered page, tell the caller what the rows do not. The refusal is counted
 * as a security event, as the API layer's permission step counts its own (SEC-28), once the operation's
 * transaction has ended, so its rollback does not take the count.
 *
 * A membership is read by its own permission, and its holder is a reference, given as every reference to a
 * person is (SEC-10, SEC-48).
 */
final readonly class ListMemberships
{
    /**
     * @param  MembershipService  $memberships  The memberships.
     * @param  MembershipListVisibility  $visibility  Whether the caller may read the list, and whose memberships it shows them.
     */
    public function __construct(
        private MembershipService $memberships,
        private MembershipListVisibility $visibility,
    ) {}

    /**
     * One page of the memberships.
     *
     * @param  ListMembershipsRequest  $request  The filters, the order and the page.
     * @return Page<Membership>|Refusal A refusal with code `permissionMissing` for a caller who may not
     *                                  see the fields of every membership, `secondFactorNeeded` where
     *                                  only their roles would let them and those powers are not live, or
     *                                  `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListMembershipsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $may = $this->visibility->mayRead($caller);
        if ($may !== true) {
            return $may;
        }
        // A membership is read by its own permission: its holder is a mention, which hides no row (R129).
        $page = $this->memberships->page($request->filter(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(Membership::of(...), $page->items));
    }
}
