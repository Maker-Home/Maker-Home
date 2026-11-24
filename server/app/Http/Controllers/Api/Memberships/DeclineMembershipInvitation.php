<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Resources\Memberships\MembershipInvitation;
use App\Models\Memberships\MembershipInvitation as InvitationRecord;
use App\Services\Memberships\MembershipInvitations;
use App\Support\Refusal;

/**
 * Decline an invitation to take a place on a plan, `POST /membershipInvitations/{membershipInvitationId}/decline`
 * (docs/design.md MEM-2, D271): the page the invitation's link opens calls it, with the link's token, when the
 * person invited presses Decline. It takes no body. The payer is told the answer. An invitation is answered
 * once: after that, or a cancel, or its end, its link is refused. The answer is the invitation as it now stands.
 */
final readonly class DeclineMembershipInvitation
{
    /**
     * @param  MembershipInvitations  $invitations  Answers it.
     */
    public function __construct(private MembershipInvitations $invitations) {}

    /**
     * Decline it.
     *
     * @param  InvitationRecord  $membershipInvitationId  The invitation the path named.
     * @return MembershipInvitation|Refusal A refusal with code `linkRefused`, `membershipEnded`,
     *                                      `inChargeElsewhere` or `notFound`.
     */
    public function __invoke(InvitationRecord $membershipInvitationId): MembershipInvitation|Refusal
    {
        $answered = $this->invitations->declineInvitation($membershipInvitationId);

        return $answered instanceof Refusal ? $answered : MembershipInvitation::of($answered);
    }
}
