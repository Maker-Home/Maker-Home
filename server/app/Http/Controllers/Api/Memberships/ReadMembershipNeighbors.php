<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\ReadMembershipNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Memberships\Membership;
use App\Services\Memberships\MembershipListSight;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Memberships\MembershipView;
use App\Support\Refusal;

/**
 * Read where a membership stands in a list of memberships (docs/design.md ADM-1, R526): the memberships
 * before and after it under the list's own filters and order, its place and the total, so that a
 * membership's page can step through the list it was opened from. Each neighbor is named by its holder,
 * as a row of the list names it. The list is worked out afresh and nothing is kept. It is read as the list
 * is: refused to a caller who may not see the fields of every membership, and kept to the memberships of
 * the people the caller may name, so a neighbor the caller may not be given is passed over. A membership
 * that is no longer in the list keeps its place by its own days of the order. A list kept to one standing
 * answers the memberships on either side and no place and no total. A membership whose holder the caller
 * may not name is answered not found, as for an id that names nothing (R129).
 */
final readonly class ReadMembershipNeighbors
{
    /**
     * @param  MembershipService  $memberships  The memberships.
     * @param  MembershipListSight  $sight  Whether the caller may read the list, and whose memberships it shows them.
     */
    public function __construct(
        private MembershipService $memberships,
        private MembershipListSight $sight,
    ) {}

    /**
     * The membership's place.
     *
     * @param  ReadMembershipNeighborsRequest  $request  The list's filters and order.
     * @param  Membership  $membershipId  The membership the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a caller who may not see
     *                               the fields of every membership, or `secondFactorNeeded` where only
     *                               their roles would let them and those powers are not live.
     */
    public function __invoke(ReadMembershipNeighborsRequest $request, Membership $membershipId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        $may = $this->sight->mayRead($caller);
        if ($may !== true) {
            return $may;
        }
        $neighbors = $this->memberships->neighbors($request->filter(), $membershipId, $this->sight->shownHolders($caller));

        return ListNeighbors::of($neighbors->map(static fn (MembershipView $view): ListNeighbor => new ListNeighbor($view->membership->publicId(), $view->holder->display_name)));
    }
}
