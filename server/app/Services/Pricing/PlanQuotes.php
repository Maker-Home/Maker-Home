<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Enums\Ledger\InvoiceLineKind;
use App\Services\Memberships\PlanService;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;

/**
 * A membership plan as a thing anyone may ask the price of (docs/design.md MEM-3, PAY-17), the pricing
 * part's entry in {@see QuotableThings}: one term of a plan the public can buy, at the plan's price,
 * from the day asked for, as a first term would be billed from that day.
 */
final readonly class PlanQuotes
{
    /**
     * @param  PlanService  $plans  The plans.
     */
    public function __construct(private PlanService $plans) {}

    /**
     * The first term of the plan an ask names.
     *
     * @param  QuoteAsk  $ask  The plan's public id, and the day; a plan's price is never chosen, so an ask
     *                         with an amount names nothing.
     * @return ?DueItem Null where the ask names no plan, a plan the public cannot buy, or gives an amount.
     */
    public function dueItem(QuoteAsk $ask): ?DueItem
    {
        if ($ask->thingId === null || $ask->amount !== null) {
            return null;
        }
        $plan = $this->plans->find($ask->thingId);
        if ($plan === null || ! $plan->public_can_buy) {
            return null;
        }
        $term = new Term(new BillingDay($ask->onDay), $plan->term, $ask->onDay);

        return new DueItem(InvoiceLineKind::MembershipTerm, $plan->public_id, $plan->name, $plan->price(), new LineTerm($ask->onDay, $term->lastDay));
    }
}
