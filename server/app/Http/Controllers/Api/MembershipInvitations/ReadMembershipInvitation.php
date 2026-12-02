<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MembershipInvitations;

use App\Http\Resources\Memberships\MembershipInvitation;
use App\Models\Memberships\MembershipInvitation as InvitationRecord;
use App\Services\Memberships\MembershipInvitations;

/**
 * Read an invitation to take a place on a plan (docs/design.md MEM-2, D271): the page the invitation's link
 * opens calls it, with the link's token, to say who invited the person, to which plan, in which age group, and
 * whether it still waits for an answer. Where the person who signs in with the address pays for a membership of
 * their own, `ownMembership` says first that accepting ends it, what is left of its present term, and how much
 * of that is refunded to the payment method that paid it; the rest is kept as their credit. Opening it changes
 * nothing.
 */
final readonly class ReadMembershipInvitation
{
    /**
     * @param  MembershipInvitations  $invitations  The invitation with what it names.
     */
    public function __construct(private MembershipInvitations $invitations) {}

    /**
     * The invitation.
     *
     * @param  InvitationRecord  $membershipInvitationId  The invitation the path named.
     */
    public function __invoke(InvitationRecord $membershipInvitationId): MembershipInvitation
    {
        return MembershipInvitation::of($this->invitations->view($membershipInvitationId, true));
    }
}
