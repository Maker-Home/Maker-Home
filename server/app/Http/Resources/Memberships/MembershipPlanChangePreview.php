<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\PlanChangeDirection;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Http\Resources\Pricing\PricingQuote;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Memberships\Money as MoneyValue;
use App\Support\Memberships\PlanChangePreview;

/**
 * What a change of a membership's plan would do, as the API gives it (PAY-39, PAY-41,
 * PAY-42): the plan it moves from and to, which way it goes, the credit and the charge of the change made today
 * and their total, and the next renewal. A move up or the same takes effect today and its total is charged now.
 * A move down is given both ways, for an admin to choose: the day it takes effect at the end of the paid term,
 * and what a change made now gives back. Then what of the payer's credit comes off what the change made today
 * charges, and what the saved method is charged for the rest (PAY-32). It holds nothing: the same ask on
 * another day can be answered otherwise.
 */
#[Example(['direction' => 'up', 'takesEffect' => 'now', 'effectiveOn' => '2030-05-04', 'atTermEnd' => '2030-06-15', 'renewalOn' => '2030-06-15'])]
final readonly class MembershipPlanChangePreview
{
    /**
     * @param  Reference  $fromPlan  The plan the membership is on today.
     * @param  Reference  $toPlan  The plan it would move to.
     * @param  PlanChangeDirection  $direction  Up, down or the same, from the change made today; a move down is made only by a caller who may change another person's membership.
     * @param  ?PlanChangeTimeframe  $takesEffect  Now, for a move up or the same. Null for a move down, whose way the caller chooses and sends as changeMembershipPlan's takesEffect. termEnd for any change while a free month covers the present term: it takes effect at the term's end whatever way is sent, and charges and gives back nothing.
     * @param  string  $effectiveOn  The day the change takes effect, which changeMembershipPlan is sent for it: today for a change made now, and atTermEnd while a free month covers the present term; a move down at the end of the paid term is sent atTermEnd.
     * @param  PricingQuote  $price  The change made today: its two lines, the credit for the old plan's days still to come and the charge for the new plan over the same days, or over a whole new term from today where the term length changes, each stating its days and the rate it was worked from, and their total. Above nothing it is charged to the saved payment method now; below nothing it is what a move down made now gives back. No lines and a total of nothing while a free month covers the present term, since nothing is charged.
     * @param  ?string  $atTermEnd  For a move down, the day after the paid-through day, when it takes effect if the member finishes the term they paid for, with nothing given back; for any change while a free month covers the present term, the day it takes effect. Null for any other.
     * @param  ?PlanChangeRefund  $now  For a move down, what it gives back if it takes effect now, how much of that is refunded to the payment method that paid, and how much is left as credit. Null for any other, and while a free month covers the present term.
     * @param  string  $renewalOn  The next billing day after the change made today, when the membership next renews.
     * @param  Money  $renewalPrice  The new plan's price for one term before tax: what each renewal on it charges.
     * @param  Money  $creditApplied  What of the payer's credit comes off what the change made today charges: the least of the credit they may spend now and the price's total above nothing; 0 for a move down, which charges nothing.
     * @param  Money  $amountDue  What the saved payment method is charged for the change made today: the price's total above nothing, less the credit that comes off, which changeMembershipPlan is sent as expectedTotal; 0 for a move down, and while a free month covers the present term.
     */
    public function __construct(
        #[References('plan')] public Reference $fromPlan,
        #[References('plan')] public Reference $toPlan,
        public PlanChangeDirection $direction,
        public ?PlanChangeTimeframe $takesEffect,
        #[Format(StringFormat::Date)] public string $effectiveOn,
        public PricingQuote $price,
        #[Format(StringFormat::Date)] public ?string $atTermEnd,
        public ?PlanChangeRefund $now,
        #[Format(StringFormat::Date)] public string $renewalOn,
        public Money $renewalPrice,
        public Money $creditApplied,
        public Money $amountDue,
    ) {}

    /**
     * The answer for a preview.
     *
     * @param  PlanChangePreview  $preview  The preview.
     */
    public static function of(PlanChangePreview $preview): self
    {
        $nothing = new Money(0, $preview->renewalPrice->currency);
        $free = $preview->timeframe === PlanChangeTimeframe::TermEnd;

        return new self(
            Reference::of($preview->from),
            Reference::of($preview->to),
            $preview->direction,
            $preview->timeframe,
            $preview->effectiveOn,
            $free ? new PricingQuote([], $nothing, $nothing, $nothing) : PricingQuote::of($preview->lines),
            $preview->atTermEnd,
            $preview->refundTo === null ? null : new PlanChangeRefund(Money::of(new MoneyValue($preview->dueNow(), $preview->renewalPrice->currency)->negated()), $preview->refundTo, Money::of(new MoneyValue($preview->refundAmount, $preview->renewalPrice->currency))),
            $preview->renewalOn,
            Money::of($preview->renewalPrice),
            Money::of(new MoneyValue($preview->creditApplied, $preview->renewalPrice->currency)),
            Money::of(new MoneyValue($preview->amountDue(), $preview->renewalPrice->currency)),
        );
    }
}
