<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\People\PersonRelationships;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Memberships\ListMembershipsRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipService;
use App\Services\RateLimits\AfterTransactions;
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
 * A membership names its holder whole, so a caller who may not see every name is given only the
 * memberships of the people they may name: none for a key, which no relationship reaches, and for a
 * person only those of the people related to them, asked of each of those alone (R129, SEC-48).
 */
final readonly class ListMemberships
{
    /**
     * @param  MembershipService  $memberships  The memberships.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the account class for everyone.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  PersonRelationships  $relationships  The only people a caller who may not name everyone may name.
     */
    public function __construct(
        private MembershipService $memberships,
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private PersonRelationships $relationships,
    ) {}

    /**
     * One page of the memberships.
     *
     * @param  ListMembershipsRequest  $request  The filters, the order and the page.
     * @return Page<Membership>|Refusal A refusal with code `permissionMissing` for a caller who may not
     *                                  see the fields of every membership, `secondFactorNeeded` where
     *                                  only their roles would let them and those powers are not live, or
     *                                  `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListMembershipsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $everyone = $this->permissions->holdsForEveryRecord($caller, VisibilityClass::Account->seenWith());
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->refusedPermission($caller->logName());
            });

            return $everyone;
        }
        // A membership names its holder whole, so one whose holder the caller may not name is in no page (R129).
        $shown = null;
        if ($this->permissions->holdsForEveryRecord($caller, VisibilityClass::Name->seenWith()) !== true) {
            if ($caller->personId === null) {
                return new Page([], null);
            }
            $shown = array_values(array_filter($this->relationships->near($caller->personId),
                fn (Person $holder): bool => in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $holder->publicId()), true)));
        }
        $page = $this->memberships->page($request->filter(), $request->page(), $shown);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(Membership::of(...), $page->items), $page->nextCursor);
    }
}
