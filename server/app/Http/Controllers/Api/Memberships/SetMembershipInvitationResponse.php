<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\SetMembershipInvitationResponseRequest;
use App\Http\Resources\Memberships\MembershipInvitation;
use App\Models\Memberships\MembershipInvitation as InvitationRecord;
use App\Services\Memberships\MembershipInvitations;
use App\Support\Refusal;

/**
 * Accept or decline an invitation to take a place on a plan (docs/design.md MEM-2, D271, AGE-1, PRM-10): the
 * page the invitation's link opens calls it, with the link's token, when the person invited presses Accept or
 * Decline. To accept they give their date of birth, which is held to the age group they were invited in on the
 * day they were invited, and to the date on their record. Accepting gives the place to the person who signs in
 * with the address invited, or else to a new person made from the names given, whose address is then confirmed
 * and who is sent the link to set up their sign-in. A person already on a plan with others is refused. A
 * person who pays for a membership of their own ends it by accepting: it ends yesterday and the place starts
 * today, what is left of its present term is refunded at once, as far as it can be, to the payment method that
 * paid it, in their own name, and the rest is kept as their credit. They send `refundAmount`, the amount
 * readMembershipInvitation's `ownMembership.refundAmount` showed, and the accept is refused as malformed where
 * that has moved; it is refused while a payment or a refund of that membership is going through. A membership
 * an admin gave them is refused `alreadyMember`, to be ended by an admin first. The payer is told the answer. An
 * invitation is answered once: after that, or a cancel, or its end, its link is refused, and a repeat is
 * refused as answered. The answer is the invitation as it now stands, with `ownMembership` saying what
 * accepting ended and refunded.
 */
final readonly class SetMembershipInvitationResponse
{
    /**
     * @param  MembershipInvitations  $invitations  Answers it.
     */
    public function __construct(private MembershipInvitations $invitations) {}

    /**
     * Answer it.
     *
     * @param  SetMembershipInvitationResponseRequest  $request  The answer, to accept the date of birth, and the refund shown.
     * @param  InvitationRecord  $membershipInvitationId  The invitation the path named.
     * @return MembershipInvitation|Refusal A refusal with code `malformed`, `linkRefused`, `ageBandMismatch`,
     *                                      `dateOfBirthConflict`, `householdConflict`, `alreadyMember`,
     *                                      `householdFull`, `membershipEnded`, `inChargeElsewhere`,
     *                                      `paymentUnderWay`, `refundUnderWay`, `refundTooLarge`,
     *                                      `paymentDisputed`, `partRefundNotOffered`, `pluginNotOffered` or
     *                                      `notFound`.
     */
    public function __invoke(SetMembershipInvitationResponseRequest $request, InvitationRecord $membershipInvitationId): MembershipInvitation|Refusal
    {
        $answered = $this->invitations->respond($membershipInvitationId, $request->answer(), $request->dateOfBirth(), $request->refundAmount());

        return $answered instanceof Refusal ? $answered : MembershipInvitation::of($answered);
    }
}
