<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\MembershipInvitationState;
use App\Models\Memberships\MembershipInvitation;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * An invitation to take a place on a plan with everything an answer about it names (docs/design.md MEM-2,
 * D271): its membership's id, the payer who invites, the plan the place is on today, and where it stands now.
 */
final readonly class InvitationView
{
    /**
     * @param  MembershipInvitation  $invitation  The invitation.
     * @param  PublicId  $membershipId  Its membership's id.
     * @param  Person  $payer  The payer of the plan.
     * @param  Plan  $plan  The plan the membership is on today.
     * @param  MembershipInvitationState  $state  Where it stands now.
     */
    public function __construct(
        public MembershipInvitation $invitation,
        public PublicId $membershipId,
        public Person $payer,
        public Plan $plan,
        public MembershipInvitationState $state,
    ) {}
}
