<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Items\ItemLineWords;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\Money;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;

/**
 * An item as a thing anyone may ask the price of (docs/design.md SVC-1, SVC-3, PAY-17, PAY-67), the
 * items part's entries in {@see QuotableThings} for the types `itemTerm` and `fee`: one price of an item
 * that is no donation, named by the price's id, at its amount, its line set apart in the item's own tax
 * class where it has one. A recurring price is of the type `itemTerm`, for its days from the day asked
 * for; a price paid once is of the type `fee`, for no days, as {@see ItemLineWords::typeOf()} types it.
 * Only what a member may take by themselves is answered: an item that is offered, that admins do not alone
 * assign, at a price that is offered and has an amount. A donation's price is a line of the type
 * `donation`, which this does not answer.
 */
final readonly class ItemQuotes
{
    /**
     * @param  Items  $items  The items and their terms.
     */
    public function __construct(private Items $items) {}

    /**
     * One recurring price of the item an ask names.
     *
     * @param  QuoteAsk  $ask  The price's public id, and the day; an item's price is never chosen, so an
     *                         ask with an amount names nothing.
     * @return ?DueItem Null where the ask names nothing {@see offered()} finds, or a price paid once.
     */
    public function dueItem(QuoteAsk $ask): ?DueItem
    {
        $found = $this->offered($ask);
        if ($found === null) {
            return null;
        }
        [$price, $item, $amount] = $found;
        $length = $price->term->recurs();
        if ($length === null) {
            return null;
        }
        $days = new Term(new BillingDay($ask->onDay), $length, $ask->onDay);

        return new DueItem(InvoiceLineType::ItemTerm, $price->public_id, ItemLineWords::of($item, $price->term, null), $amount, new LineTerm($ask->onDay, $days->lastDay), $item->tax_class_key);
    }

    /**
     * One price paid once of the item an ask names.
     *
     * @param  QuoteAsk  $ask  The price's public id, and the day; an ask with an amount names nothing.
     * @return ?DueItem Null where the ask names nothing {@see offered()} finds, or a price that recurs.
     */
    public function onceDueItem(QuoteAsk $ask): ?DueItem
    {
        $found = $this->offered($ask);
        if ($found === null || $found[0]->term !== ItemPriceTerm::Once) {
            return null;
        }
        [$price, $item, $amount] = $found;

        return new DueItem(ItemLineWords::typeOf($item, ItemPriceTerm::Once), $price->public_id, ItemLineWords::of($item, ItemPriceTerm::Once, null), $amount, null, ItemLineWords::taxClassKeyOf($item), classOfType: ItemLineWords::classOfTypeOf($item));
    }

    /**
     * The price an ask names, with its item and its amount, where a member may take it by themselves.
     *
     * @param  QuoteAsk  $ask  The ask.
     * @return ?array{0: ItemPrice, 1: Item, 2: Money} Null where the ask names no price, gives an amount,
     *                                                 or names a price or an item not offered, an item
     *                                                 only admins assign, a donation, or a price with no
     *                                                 amount.
     */
    private function offered(QuoteAsk $ask): ?array
    {
        if ($ask->thingId === null || $ask->amount !== null) {
            return null;
        }
        $found = $this->items->findTerm($ask->thingId);
        if ($found === null) {
            return null;
        }
        [$price, $item] = $found;
        $amount = $price->price();
        if (! $price->offered || ! $item->offered || $item->taken_by === ItemTakenBy::AdminsAssign || $item->donation || $amount === null) {
            return null;
        }

        return [$price, $item, $amount];
    }
}
