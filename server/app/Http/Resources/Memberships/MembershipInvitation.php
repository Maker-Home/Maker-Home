<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Memberships\MembershipInvitationState;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Memberships\InvitationView;
use App\Support\PublicId;

/**
 * An invitation to take a place on a plan that covers more than one person, as the API gives it
 * (docs/design.md MEM-2, D271): the names, the address and the age group the payer gave, the payer and the
 * plan, and where it stands. While it is pending it holds a place on the plan; it runs out at `expiresAt`, and
 * the payer can send it again. The link sent to the address reads it and answers it
 * (setMembershipInvitationResponse), once. The payer and an admin read it with the membership, and the link
 * reads it alone.
 */
final readonly class MembershipInvitation
{
    /**
     * @param  PublicId  $id  The invitation's id.
     * @param  PublicId  $membershipId  The membership whose plan it offers a place on.
     * @param  string  $firstName  The first name the payer gave.
     * @param  string  $lastName  The last name the payer gave.
     * @param  string  $email  The address it was sent to.
     * @param  int  $ageBand  The age the age group the payer invited them in starts at (AGE-2): the date of birth given as they accept is held to it.
     * @param  ?PersonSummary  $payer  Who pays for the plan. Null where the caller may no longer be given their name: the invitation's link, once it is answered.
     * @param  PlanSummary  $plan  The plan the membership is on today.
     * @param  MembershipInvitationState  $state  Where it stands now.
     * @param  \DateTimeInterface  $expiresAt  When it runs out unanswered.
     * @param  \DateTimeInterface  $createdAt  When it was first sent.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $membershipId,
        public string $firstName,
        public string $lastName,
        public string $email,
        public int $ageBand,
        public ?PersonSummary $payer,
        public PlanSummary $plan,
        public MembershipInvitationState $state,
        public \DateTimeInterface $expiresAt,
        public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The answer for an invitation as read.
     *
     * @param  InvitationView  $view  The invitation with what it names.
     */
    public static function of(InvitationView $view): self
    {
        $invitation = $view->invitation;

        return new self(
            $invitation->publicId(),
            $view->membershipId,
            $invitation->first_name,
            $invitation->last_name,
            $invitation->email,
            $invitation->age_band,
            PersonSummary::of($view->payer),
            PlanSummary::of($view->plan),
            $view->state,
            $invitation->expires_at,
            $invitation->created_at,
        );
    }
}
