<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Memberships\MembershipInvitationState;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Memberships\InvitationView;
use App\Support\PublicId;

/**
 * An invitation to take a place on a plan that covers more than one person, as the API gives it
 * (MEM-2): the legal name, the address and the age group the payer gave, the payer and the
 * plan, and where it stands. While it is pending it holds a place on the plan; it runs out at `expiresAt`, and
 * the payer can send it again. The link sent to the address reads it and answers it
 * (acceptMembershipInvitation, declineMembershipInvitation), once. The payer and an admin read it with the membership, and the link
 * reads it alone. The link's own read and answer say, in ownMembership, the membership of their own that the
 * person who signs in with the address ends by accepting, and what of it is given back.
 */
#[Example(['id' => 'Bs5kD8tL', 'membershipId' => 'Jx4pS9mC', 'legalName' => 'Sample Q. Partner', 'email' => 'partner@example.org', 'ageBand' => 18, 'state' => 'pending', 'expiresAt' => '2030-06-04T18:30:00Z', 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class MembershipInvitation
{
    /**
     * @param  PublicId  $id  The invitation's id.
     * @param  PublicId  $membershipId  The membership whose plan it offers a place on.
     * @param  string  $legalName  The legal name the payer gave.
     * @param  string  $email  The address it was sent to.
     * @param  int  $ageBand  The age the age group the payer invited them in starts at (AGE-2): the date of birth given as they accept is held to it.
     * @param  ?Reference  $payer  Who pays for the plan. Null where the caller is not given their name: the invitation's link, once it is answered.
     * @param  Reference  $plan  The plan the membership is on today.
     * @param  MembershipInvitationState  $state  Where it stands now.
     * @param  \DateTimeInterface  $expiresAt  When it runs out unanswered.
     * @param  \DateTimeInterface  $createdAt  When it was first sent.
     * @param  ?OwnMembershipEnding  $ownMembership  The membership of their own that the person who signs in with the address pays for and ends by accepting, or ended by accepting it. Null where they pay for none, and in every answer but the invitation's link's own read and answer.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $membershipId,
        public string $legalName,
        public string $email,
        public int $ageBand,
        #[Derived] #[References('person')] public ?Reference $payer,
        #[Derived] #[References('plan')] public Reference $plan,
        public MembershipInvitationState $state,
        public \DateTimeInterface $expiresAt,
        public \DateTimeInterface $createdAt,
        #[Derived] public ?OwnMembershipEnding $ownMembership,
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
            $invitation->legal_name,
            $invitation->email,
            $invitation->age_band,
            Reference::of($view->payer),
            Reference::of($view->plan),
            $view->state,
            $invitation->expires_at,
            $invitation->created_at,
            $view->ownMembership === null ? null : OwnMembershipEnding::of($view->ownMembership),
        );
    }
}
