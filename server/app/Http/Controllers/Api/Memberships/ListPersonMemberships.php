<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's memberships (docs/design.md MEM-1, MEM-6, PRM-15): every membership they hold or have
 * held, and every one that covers their household, the newest first. A member reads their own; who else
 * may read them is the permission function's.
 */
final readonly class ListPersonMemberships
{
    /**
     * @param  MembershipService  $memberships  The memberships.
     */
    public function __construct(private MembershipService $memberships) {}

    /**
     * One page of the person's memberships.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<Membership>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $page = $this->memberships->pageForPerson($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(Membership::of(...), $page->items), $page->nextCursor);
    }
}
