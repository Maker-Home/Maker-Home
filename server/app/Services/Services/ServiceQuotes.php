<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Services\ServiceTakenBy;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;

/**
 * An extra service as a thing anyone may ask the price of (docs/design.md SVC-1, SVC-3, PAY-17, PAY-67),
 * the services part's entry in {@see QuotableThings}: one term of a service, named by the term's id, at
 * the term's price, from the day asked for, its line set apart in the service's own tax class where it
 * has one. Only what a member may take by themselves is answered: a service that is offered, that admins
 * do not alone assign, on a term that is offered.
 */
final readonly class ServiceQuotes
{
    /**
     * @param  Services  $services  The services and their terms.
     */
    public function __construct(private Services $services) {}

    /**
     * One term of the service an ask names.
     *
     * @param  QuoteAsk  $ask  The term's public id, and the day; a service's price is never chosen, so an
     *                         ask with an amount names nothing.
     * @return ?DueItem Null where the ask names no term, a term or a service not offered, a service only
     *                  admins assign, or gives an amount.
     */
    public function dueItem(QuoteAsk $ask): ?DueItem
    {
        if ($ask->thingId === null || $ask->amount !== null) {
            return null;
        }
        $found = $this->services->findTerm($ask->thingId);
        if ($found === null) {
            return null;
        }
        [$term, $service] = $found;
        if (! $term->offered || ! $service->offered || $service->taken_by === ServiceTakenBy::AdminsAssign) {
            return null;
        }
        $days = new Term(new BillingDay($ask->onDay), $term->term, $ask->onDay);
        $words = $service->name.($term->term === PlanTerm::Monthly ? ', by the month' : ', by the year');

        return new DueItem(InvoiceLineKind::ServiceTerm, $term->public_id, $words, $term->price(), new LineTerm($ask->onDay, $days->lastDay), $service->tax_class_key);
    }
}
