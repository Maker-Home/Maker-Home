<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Memberships\MembershipInvitation;
use App\Models\Memberships\Membership;
use App\Services\Memberships\MembershipInvitationsInclude;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the invitations to take a place on a membership's plan (MEM-2), the oldest first: those pending, declined or
 * run out, the latest sent to each address. A pending one holds a place. It is given to a caller who may add people
 * to the plan. The membership's read gives the first page as an include, and the plan's page of people goes on from
 * its cursor.
 */
final readonly class ListMembershipInvitations
{
    /**
     * @param  MembershipInvitationsInclude  $invitations  The invitations, paged as the membership's include pages them.
     */
    public function __construct(private MembershipInvitationsInclude $invitations) {}

    /**
     * One page of the invitations.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Membership  $membershipId  The membership the path named.
     * @return Page<MembershipInvitation>|Refusal A refusal with code `permissionMissing` naming the permission that shows the
     *                                            account class of the membership's holder, to a caller not shown it, or `invalidArgument` for a cursor this
     *                                            list did not give.
     */
    public function __invoke(PagedListRequest $request, Membership $membershipId): Page|Refusal
    {
        if (! $this->invitations->shows($membershipId, Caller::of($request))) {
            return RecordPermissions::notPermitted($request, VisibilityClass::Account);
        }

        return $this->invitations->page($membershipId, $request->page());
    }
}
