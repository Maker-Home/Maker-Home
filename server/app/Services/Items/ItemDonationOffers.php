<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Donations\DonationOffers;
use App\Enums\Catalogue\RefusalCode;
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
use App\Support\Refusal;

/**
 * A donation item as a thing to bill beside another purchase, and as a thing anyone may ask the price of
 * (docs/design.md PAY-18, POR-20, D307): the items part's {@see DonationOffers}, and its entry in
 * {@see QuotableThings} for the type `donation`. Each is named by the price of the item, which says the item
 * and its term, and costs that price's amount or, where the price has none, the amount the giver chose.
 * Only what the public may give is answered: a donation item that is offered and that anyone may give, at
 * a price that is offered. A line added to another purchase gives once, so only a price paid once fits it.
 * Every line of a donation is of the type `donation`, which no discount code takes anything off and which
 * is taxed as the tax table classes the type.
 */
final readonly class ItemDonationOffers implements DonationOffers
{
    /**
     * @param  Items  $items  The prices and their items.
     */
    public function __construct(private Items $items) {}

    /**
     * The line of a donation given once toward an item, beside another purchase.
     *
     * @param  string  $itemPriceId  The public id of the price, as it arrived.
     * @param  ?Money  $amount  The amount given, where the price has none; null where it has its own.
     * @param  ?string  $payerPersonId  The public id of the person giving; null for one not yet on record.
     * @return DueItem|Refusal A refusal with code `unknownReference` naming `itemPriceId` for a price that is
     *                         not a donation's paid once that anyone may give now; `invalidArgument` naming
     *                         `amount` for an amount left out where the price has none or given where it
     *                         has one; `currencyRefused` for an amount in another currency.
     */
    #[\Override]
    public function getDueItem(string $itemPriceId, ?Money $amount, ?string $payerPersonId): DueItem|Refusal
    {
        $found = $this->given($itemPriceId);
        if ($found === null || $found[0]->term !== ItemPriceTerm::Once) {
            return new Refusal(RefusalCode::UnknownReference, 'That is not something a donation can go toward here.', 'itemPriceId names no offered price paid once of an offered donation item that anyone may give.', ['itemPriceId' => 'Not a donation given once.']);
        }
        [$price, $item] = $found;
        if ($price->price_amount === null && $amount === null) {
            return new Refusal(RefusalCode::InvalidArgument, 'Give the amount you choose.', 'The price has no amount of its own, so amount is needed.', ['amount' => 'Needed for this donation.']);
        }
        if ($price->price_amount !== null && $amount !== null) {
            return new Refusal(RefusalCode::InvalidArgument, 'This donation has its own amount, so no other amount is given.', 'amount is given only for a price with no amount of its own.', ['amount' => 'Not for this donation.']);
        }
        if ($amount !== null && $amount->currency !== $price->price_currency) {
            return new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization charges in.', "The amount is in {$amount->currency}, and the organization charges in {$price->price_currency}.", ['amount' => "An amount in {$price->price_currency}."]);
        }
        if ($amount !== null && $amount->amount <= 0) {
            return new Refusal(RefusalCode::InvalidArgument, 'Give an amount above nothing.', 'A donation is above nothing.', ['amount' => 'Above nothing.']);
        }

        return new DueItem(InvoiceLineType::Donation, $item->public_id, ItemLineWords::of($item, ItemPriceTerm::Once, null), $amount ?? $price->price() ?? throw new \LogicException('A price paid once has an amount, or the giver gives one.'));
    }

    /**
     * One price of a donation item an ask names, at its amount or the amount chosen, from the day asked
     * for: a recurring price for its first term, which a donation pays whole.
     *
     * @param  QuoteAsk  $ask  The price's public id, the amount chosen where the price has none, and the day.
     * @return ?DueItem Null where the ask names no price the public may give, gives an amount against the
     *                  price or leaves one out, or gives one in another currency or not above nothing.
     */
    public function dueItem(QuoteAsk $ask): ?DueItem
    {
        $found = $ask->thingId === null ? null : $this->given($ask->thingId);
        if ($found === null) {
            return null;
        }
        [$price, $item] = $found;
        if (($price->price_amount === null) === ($ask->amount === null)
            || ($ask->amount !== null && ($ask->amount->currency !== $price->price_currency || $ask->amount->amount <= 0))) {
            return null;
        }
        $amount = $ask->amount ?? $price->price() ?? throw new \LogicException('A price has an amount, or the giver gives one.');
        $length = $price->term->recurs();
        $days = $length === null ? null : new LineTerm($ask->onDay, (new Term(new BillingDay($ask->onDay), $length, $ask->onDay))->lastDay);

        return new DueItem(InvoiceLineType::Donation, $price->public_id, ItemLineWords::of($item, $price->term, null), $amount, $days);
    }

    /**
     * A price the public may give at, with its item: an offered price of an offered donation item that
     * anyone may give; null for any other, or none.
     *
     * @param  string  $itemPriceId  The price's public id, as it arrived.
     * @return ?array{0: ItemPrice, 1: Item}
     */
    private function given(string $itemPriceId): ?array
    {
        $found = $this->items->findTerm($itemPriceId);
        if ($found === null) {
            return null;
        }
        [$price, $item] = $found;

        return $price->offered && $item->offered && $item->donation && $item->taken_by === ItemTakenBy::Anyone ? $found : null;
    }
}
