<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Http\Resources\Pricing\PricingQuote;
use App\Support\Contract\Format;
use App\Support\Memberships\PlanChangePreview;

/**
 * What a change of a membership's plan would do, as the API gives it (docs/design.md PAY-39, PAY-42): the
 * plan it moves from and to, when it takes effect, what is charged now with the credit and the charge that
 * make it up, and the next renewal. It holds nothing: the same ask on another day can be answered otherwise.
 */
final readonly class MembershipPlanChangePreview
{
    /**
     * @param  PlanSummary  $fromPlan  The plan the membership is on today.
     * @param  PlanSummary  $toPlan  The plan it would move to.
     * @param  PlanChangeTimeframe  $takesEffect  Now, for a dearer plan of the same term length; on the next billing day for any other.
     * @param  string  $effectiveOn  The day it would take effect, which changeMembershipPlan is sent.
     * @param  ?PricingQuote  $price  For a change made now, its two lines, the credit for the old plan's days still to come and the charge for the new plan over the same days, each stating its days and the rate it was worked from, and their total, which is charged to the saved payment method now. Null for a change on the next billing day, which charges nothing now.
     * @param  string  $renewalOn  The next billing day, when the membership next renews.
     * @param  Money  $renewalPrice  The new plan's price for one term before tax: what that renewal and each after it charge.
     */
    public function __construct(
        public PlanSummary $fromPlan,
        public PlanSummary $toPlan,
        public PlanChangeTimeframe $takesEffect,
        #[Format(StringFormat::Date)] public string $effectiveOn,
        public ?PricingQuote $price,
        #[Format(StringFormat::Date)] public string $renewalOn,
        public Money $renewalPrice,
    ) {}

    /**
     * The answer for a preview.
     *
     * @param  PlanChangePreview  $preview  The preview.
     */
    public static function of(PlanChangePreview $preview): self
    {
        return new self(
            PlanSummary::of($preview->from),
            PlanSummary::of($preview->to),
            $preview->timeframe,
            $preview->effectiveOn,
            $preview->lines === null || $preview->lines === [] ? null : PricingQuote::of($preview->lines),
            $preview->renewalOn,
            Money::of($preview->renewalPrice),
        );
    }
}
