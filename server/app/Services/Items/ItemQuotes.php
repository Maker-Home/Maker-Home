<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanTerm;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;

/**
 * An extra item as a thing anyone may ask the price of (docs/design.md SVC-1, SVC-3, PAY-17, PAY-67),
 * the items part's entry in {@see QuotableThings}: one term of an item, named by the term's id, at
 * the term's price, from the day asked for, its line set apart in the item's own tax class where it
 * has one. Only what a member may take by themselves is answered: an item that is offered, that admins
 * do not alone assign, on a term that is offered.
 */
final readonly class ItemQuotes
{
    /**
     * @param  Items  $items  The items and their terms.
     */
    public function __construct(private Items $items) {}

    /**
     * One term of the item an ask names.
     *
     * @param  QuoteAsk  $ask  The term's public id, and the day; an item's price is never chosen, so an
     *                         ask with an amount names nothing.
     * @return ?DueItem Null where the ask names no term, a term or an item not offered, an item only
     *                  admins assign, or gives an amount.
     */
    public function dueItem(QuoteAsk $ask): ?DueItem
    {
        if ($ask->thingId === null || $ask->amount !== null) {
            return null;
        }
        $found = $this->items->findTerm($ask->thingId);
        if ($found === null) {
            return null;
        }
        [$term, $item] = $found;
        if (! $term->offered || ! $item->offered || $item->taken_by === ItemTakenBy::AdminsAssign) {
            return null;
        }
        $days = new Term(new BillingDay($ask->onDay), $term->term, $ask->onDay);
        $words = $item->name.($term->term === PlanTerm::Monthly ? ', by the month' : ', by the year');

        return new DueItem(InvoiceLineType::ItemTerm, $term->public_id, $words, $term->price(), new LineTerm($ask->onDay, $days->lastDay), $item->tax_class_key);
    }
}
