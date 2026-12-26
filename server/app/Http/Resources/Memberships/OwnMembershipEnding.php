<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Memberships\OwnMembershipEnding as EndingView;
use App\Support\PublicId;

/**
 * The membership of their own that a person ends by accepting a place on another payer's plan, as the API
 * gives it (MEM-2, PAY-38, PAY-41): the membership and its plan, what is left of its present
 * term from today, tax included, how much of that is refunded to the payment method that paid the term, and
 * how much is kept as the person's credit because it cannot go back there, which pays what they are invoiced
 * later. No choice is offered between the two. Read before accepting, it says what accepting does; in the
 * answer to an accept, what it did.
 */
#[Example(['membershipId' => 'Jx4pS9mC'])]
final readonly class OwnMembershipEnding
{
    /**
     * @param  PublicId  $membershipId  The membership, which ends on the day before the accept.
     * @param  Reference  $plan  Its plan.
     * @param  Money  $unusedPart  What is left of its present term from today, worked out by the day, tax included; an amount of nothing where nothing is left, as for a term not paid or one billed in the old member system.
     * @param  Money  $refundAmount  How much of unusedPart is refunded to the payment method that paid the term, tax included; an amount of nothing where none can be. Send it back as acceptMembershipInvitation's refundAmount.
     * @param  Money  $creditAmount  How much of unusedPart is kept as the person's credit because it cannot go back to the payment method that paid, tax included; an amount of nothing where none is. It shows on their billing.
     */
    public function __construct(
        public PublicId $membershipId,
        #[References('plan')] public Reference $plan,
        public Money $unusedPart,
        public Money $refundAmount,
        public Money $creditAmount,
    ) {}

    /**
     * The answer for a membership a person ends, or ended, by accepting.
     *
     * @param  EndingView  $ending  The membership with what it gives back.
     */
    public static function of(EndingView $ending): self
    {
        return new self($ending->membership->publicId(), Reference::of($ending->plan), Money::of($ending->unusedPart), Money::of($ending->refundAmount), Money::of($ending->creditAmount));
    }
}
