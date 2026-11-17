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
 * and who is sent the link to set up their sign-in. A person already on a plan with others, or who pays for a
 * membership of their own that has not ended, is refused. The payer is told the answer. An invitation is
 * answered once: after that, or a cancel, or its end, its link is refused. The answer is the invitation as it
 * now stands.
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
     * @param  SetMembershipInvitationResponseRequest  $request  The answer, and to accept the date of birth.
     * @param  InvitationRecord  $membershipInvitationId  The invitation the path named.
     * @return MembershipInvitation|Refusal A refusal with code `malformed`, `linkRefused`, `ageBandMismatch`,
     *                                      `dateOfBirthConflict`, `householdConflict`, `alreadyMember`,
     *                                      `householdFull`, `membershipEnded` or `inChargeElsewhere`.
     */
    public function __invoke(SetMembershipInvitationResponseRequest $request, InvitationRecord $membershipInvitationId): MembershipInvitation|Refusal
    {
        $answered = $this->invitations->respond($membershipInvitationId, $request->answer(), $request->dateOfBirth());

        return $answered instanceof Refusal ? $answered : MembershipInvitation::of($this->invitations->view($answered));
    }
}
