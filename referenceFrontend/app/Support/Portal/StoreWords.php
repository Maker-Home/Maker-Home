<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Item;
use App\ApiClient\ItemPicture;
use App\ApiClient\ItemPrice;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\Money;
use App\ApiClient\PlanTerm;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemState;
use App\Support\Admin\ItemWords;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\Words;

/**
 * The words the member's Store and its card Recurring write for what the item operations answer
 * (docs/design.md POR-20, PAY-18, SVC-1 to SVC-12): each price's button, Buy for an item and Give for a
 * donation; the one line of price an item's tile shows; a price as the page that buys it shows it; how
 * often a recurring item is charged; when it is next charged; the words of End, or Stop for a donation;
 * and which picture the Store shows for an item. A value of a list this client does not know
 * is written by {@see Words::of()}, never as the value.
 */
final class StoreWords
{
    /** What the Store says of an item whose every unit is held. */
    public const string NONE_FREE = 'Sold out.';

    /** What an item's tile and its page say of an item whose every unit is held. */
    public const string SOLD_OUT = 'Sold out';

    /** What an item's tile says of a donation whose every price leaves the amount to the giver. */
    public const string ANY_AMOUNT = 'Any amount';

    /** What the card Recurring says with nothing in it. */
    public const string NOTHING_RECURRING = 'You have nothing recurring.';

    /** Where the giver chooses the amount: what the choice of one time says. */
    public const string ONE_TIME = 'One time';

    /**
     * Whether the Store offers an item: one offered that a member buys themselves, or that anyone may.
     *
     * @param  Item  $item  The item.
     */
    public static function offered(Item $item): bool
    {
        return $item->offered && in_array($item->takenBy, [ItemTakenBy::MembersInGoodStanding, ItemTakenBy::Anyone], true);
    }

    /**
     * The prices of an item that have a button of their own: those offered with an amount set.
     *
     * @param  Item  $item  The item.
     * @return list<ItemPrice>
     */
    public static function setPrices(Item $item): array
    {
        return array_values(array_filter($item->prices, static fn (ItemPrice $price): bool => $price->offered && $price->price !== null));
    }

    /**
     * The one line of price an item's tile shows: the price where it is offered at one, `$5.00 a month`,
     * `$25.00`; `From $1.00`, its smallest amount, where it is offered at several; `Any amount` for a
     * donation whose every price leaves the amount to the giver; a dash where it is offered at none.
     *
     * @param  Item  $item  The item.
     */
    public static function priceLine(Item $item): string
    {
        $offered = array_values(array_filter($item->prices, static fn (ItemPrice $price): bool => $price->offered));
        $set = self::setPrices($item);
        if ($set === []) {
            return $offered === [] ? '—' : self::ANY_AMOUNT;
        }
        if (count($offered) === 1) {
            return self::price($set[0]->term, $set[0]->price);
        }
        $least = null;
        foreach ($set as $price) {
            if ($price->price !== null && ($least === null || $price->price->amount < $least->amount)) {
                $least = $price->price;
            }
        }

        return $least === null ? self::ANY_AMOUNT : 'From '.MembershipWords::money($least);
    }

    /**
     * The picture the Store shows for an item: its first; null where it has none.
     *
     * @param  Item  $item  The item.
     */
    public static function firstPicture(Item $item): ?ItemPicture
    {
        return $item->pictures[0] ?? null;
    }

    /**
     * Where the giver chooses the amount: what each offered term with no amount set says, by the term's
     * value, in the order the API lists them. Only a donation has such a price.
     *
     * @param  Item  $item  The item.
     * @return array<string, string> `once` => "One time", `monthly` => "Monthly".
     */
    public static function chosenTerms(Item $item): array
    {
        $terms = [];
        foreach ($item->prices as $price) {
            if ($price->offered && $price->price === null) {
                $terms[self::termValue($price->term)] = self::termOfPrice($price->term);
            }
        }

        return $terms;
    }

    /**
     * The words of one price's button: `Buy for $10.00 a month`, `Buy for $25.00` for a price paid once;
     * for a donation `Give $5.00`, `Give $5.00 monthly`.
     *
     * @param  Item  $item  The item.
     * @param  ItemPrice  $price  One of its prices, with an amount set.
     */
    public static function button(Item $item, ItemPrice $price): string
    {
        $amount = $price->price === null ? '' : MembershipWords::money($price->price);
        if ($item->donation) {
            return match ($price->term) {
                ItemPriceTerm::Once => 'Give '.$amount,
                ItemPriceTerm::Monthly => 'Give '.$amount.' monthly',
                ItemPriceTerm::Yearly => 'Give '.$amount.' yearly',
                default => 'Give '.$amount.' '.strtolower(Words::of($price->term)),
            };
        }

        return 'Buy for '.self::price($price->term, $price->price);
    }

    /**
     * A price as a person reads it: `$10.00 a month`, `$100.00 a year`, `$25.00` for one paid once.
     *
     * @param  ItemPriceTerm|string  $term  The price's term, as the API gives it.
     * @param  ?Money  $amount  Its amount, or the amount the giver chose; null for none.
     */
    public static function price(ItemPriceTerm|string $term, ?Money $amount): string
    {
        if ($amount === null) {
            return '—';
        }
        $shown = MembershipWords::money($amount);

        return match ($term) {
            ItemPriceTerm::Once => $shown,
            ItemPriceTerm::Monthly => $shown.' a month',
            ItemPriceTerm::Yearly => $shown.' a year',
            default => $shown.' '.strtolower(Words::of($term)),
        };
    }

    /**
     * Whether a price is paid once and so makes nothing recurring.
     *
     * @param  ItemPriceTerm|string  $term  The price's term, as the API gives it.
     */
    public static function once(ItemPriceTerm|string $term): bool
    {
        return $term === ItemPriceTerm::Once;
    }

    /**
     * The term of a price where the giver chooses the amount: "One time", "Monthly", "Yearly".
     *
     * @param  ItemPriceTerm|string  $term  The price's term, as the API gives it.
     */
    public static function termOfPrice(ItemPriceTerm|string $term): string
    {
        return match ($term) {
            ItemPriceTerm::Once => self::ONE_TIME,
            ItemPriceTerm::Monthly => 'Monthly',
            ItemPriceTerm::Yearly => 'Yearly',
            default => Words::of($term),
        };
    }

    /**
     * How often a recurring item is charged: "Monthly", "Yearly".
     *
     * @param  PlanTerm|string  $term  As the API gives it.
     */
    public static function term(PlanTerm|string $term): string
    {
        return match ($term) {
            PlanTerm::Monthly => 'Monthly',
            PlanTerm::Yearly => 'Yearly',
            default => Words::of($term),
        };
    }

    /**
     * When a recurring item is next charged: the day; "Ends after" its last paid day where its ending was
     * asked; a dash where it is not charged again.
     *
     * @param  RecurringItem  $recurring  The recurring item.
     */
    public static function nextCharge(RecurringItem $recurring): string
    {
        if ($recurring->endingAskedAt !== null && in_array($recurring->state, [RecurringItemState::Active, RecurringItemState::Grace], true)) {
            return 'Ends after '.MembershipWords::day($recurring->paidThrough);
        }

        return MembershipWords::day($recurring->nextDueOn);
    }

    /**
     * Whether the card Recurring lists a recurring item: every one not ended.
     *
     * @param  RecurringItem  $recurring  The recurring item.
     */
    public static function listed(RecurringItem $recurring): bool
    {
        return $recurring->state !== RecurringItemState::Ended;
    }

    /**
     * The words of the press that ends a recurring item: "Stop" for a donation, "End" for any other.
     *
     * @param  RecurringItem  $recurring  The recurring item.
     */
    public static function end(RecurringItem $recurring): string
    {
        return $recurring->item->donation ? 'Stop' : 'End';
    }

    /**
     * What the box that asks to end it says will happen.
     *
     * @param  RecurringItem  $recurring  The recurring item.
     */
    public static function endWarning(RecurringItem $recurring): string
    {
        if ($recurring->item->donation || $recurring->paidThrough === null) {
            return 'You will not be charged for it again.';
        }

        return 'You will not be charged for it again. It is yours until '.MembershipWords::day($recurring->paidThrough).', and nothing is refunded.';
    }

    /**
     * What the Store says once it is ended.
     *
     * @param  RecurringItem  $recurring  The recurring item, as the API answers it ended.
     */
    public static function ended(RecurringItem $recurring): string
    {
        if ($recurring->item->donation) {
            return $recurring->item->name.' is stopped. You will not be charged for it again.';
        }

        return $recurring->paidThrough === null
            ? $recurring->item->name.' is ended. You will not be charged for it again.'
            : $recurring->item->name.' is ended. It is yours until '.MembershipWords::day($recurring->paidThrough).', and you will not be charged for it again.';
    }

    /**
     * Whether a recurring item still runs and may be ended.
     *
     * @param  RecurringItem  $recurring  The recurring item.
     */
    public static function mayEnd(RecurringItem $recurring): bool
    {
        return ItemWords::mayEnd($recurring);
    }

    /**
     * The value of a price's term, as the API writes it.
     *
     * @param  ItemPriceTerm|string  $term  As the API gives it.
     */
    public static function termValue(ItemPriceTerm|string $term): string
    {
        return $term instanceof ItemPriceTerm ? $term->value : $term;
    }
}
