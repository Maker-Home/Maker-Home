<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Support\Memberships\OwnMembershipEnding as EndingView;
use App\Support\PublicId;

/**
 * The membership of their own that a person ends by accepting a place on another payer's plan, as the API
 * gives it (docs/design.md MEM-2, PAY-38, PAY-41): the membership and its plan, what is left of its present
 * term from today, tax included, and how much of that is refunded to the payment method that paid the term.
 * The rest, unusedPart less refundAmount, is kept as the person's credit, which pays what they are invoiced
 * later. Read before accepting, it says what accepting does; in the answer to an accept, what it did.
 */
final readonly class OwnMembershipEnding
{
    /**
     * @param  PublicId  $membershipId  The membership, which ends on the day before the accept.
     * @param  PlanSummary  $plan  Its plan.
     * @param  Money  $unusedPart  What is left of its present term from today, worked out by the day, tax included; an amount of nothing where nothing is left, as for a term not paid or one billed in the old member system.
     * @param  Money  $refundAmount  How much of unusedPart is refunded to the payment method that paid the term, tax included; an amount of nothing where none can be. Send it back as setMembershipInvitationResponse's refundAmount.
     */
    public function __construct(
        public PublicId $membershipId,
        public PlanSummary $plan,
        public Money $unusedPart,
        public Money $refundAmount,
    ) {}

    /**
     * The answer for a membership a person ends, or ended, by accepting.
     *
     * @param  EndingView  $ending  The membership with what it gives back.
     */
    public static function of(EndingView $ending): self
    {
        return new self($ending->membership->publicId(), PlanSummary::of($ending->plan), Money::of($ending->unusedPart), Money::of($ending->refundAmount));
    }
}
