<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\ListMembershipsRequest;
use App\Http\Resources\Memberships\Membership;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List and search memberships (docs/design.md ADM-1, API-5, MEM-6): every membership, by plan, standing
 * and household. Standing is derived as the list is read; a list kept to one standing may give a page
 * shorter than asked, with a cursor to read on from.
 */
final readonly class ListMemberships
{
    /**
     * @param  MembershipService  $memberships  The memberships.
     */
    public function __construct(private MembershipService $memberships) {}

    /**
     * One page of the memberships.
     *
     * @param  ListMembershipsRequest  $request  The filters, the order and the page.
     * @return Page<Membership>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListMembershipsRequest $request): Page|Refusal
    {
        $page = $this->memberships->page($request->filter(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(Membership::of(...), $page->items), $page->nextCursor);
    }
}
