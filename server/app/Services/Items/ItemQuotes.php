<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Items\ItemLineWords;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;

/**
 * An item as a thing anyone may ask the price of (docs/design.md SVC-1, SVC-3, PAY-17, PAY-67), the
 * items part's entry in {@see QuotableThings} for the type `itemTerm`: one recurring price of an item that
 * is no donation, named by the price's id, at its amount, from the day asked for, its line set apart in the
 * item's own tax class where it has one. Only what a member may take by themselves is answered: an item
 * that is offered, that admins do not alone assign, at a recurring price that is offered. A donation's
 * price is a line of the type `donation`, which this does not answer.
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
     * @return ?DueItem Null where the ask names no price, a price or an item not offered, an item only
     *                  admins assign, a donation, a price paid once, or gives an amount.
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
        $length = $term->term->recurs();
        $price = $term->price();
        if (! $term->offered || ! $item->offered || $item->taken_by === ItemTakenBy::AdminsAssign || $item->donation || $length === null || $price === null) {
            return null;
        }
        $days = new Term(new BillingDay($ask->onDay), $length, $ask->onDay);

        return new DueItem(InvoiceLineType::ItemTerm, $term->public_id, ItemLineWords::of($item, $term->term, null), $price, new LineTerm($ask->onDay, $days->lastDay), $item->tax_class_key);
    }
}
