<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Item;
use App\ApiClient\ItemPrice;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\ItemWaitlistEntryState;
use App\ApiClient\PlanTerm;

/**
 * The words the admin's Store writes for what the item operations answer (docs/design.md SVC-1 to
 * SVC-12, POR-20, PAY-18): an item's type and status, each price with how often it is paid, who can buy
 * an item, how many of its units are free, and where a waitlist entry stands. A value of a list this
 * client does not know is written by {@see Words::of()}, never as the value.
 */
final class StoreWords
{
    /** What a page says of an item whose every unit is occupied. */
    public const string NONE_FREE = 'Every unit of this item is taken.';

    /** What a price says where the giver chooses the amount. */
    public const string ANY_AMOUNT = 'Any amount';

    /** The item form's line under This is a donation: what a donation is. */
    public const string DONATION_HINT = 'A gift, not a sale; it may let the giver choose the amount.';

    /** The item form's line under Numbered units: what an item with numbered units is. */
    public const string NUMBERED_HINT = 'Each holder gets a numbered unit, like storage bin 12, by the month or the year.';

    /** The item form's line under the grace period: what the grace is. */
    public const string GRACE_HINT = 'Days after the last paid day before it expires.';

    /** The hint under the days to clear a unit (SVC-15). */
    public const string CLEAR_DAYS_HINT = 'Days the holder has to clear a unit once it ends or expires.';

    /** The item form's line under Offered in the Store: what turning it off does. */
    public const string OFFERED_HINT = 'Off: no one new can buy it or be assigned it.';

    /** The item form's words under Shown in the Store (SVC-13). */
    public const string SHOWN_IN_STORE_HINT = 'Off: it is sold only with a program or a session that lists it.';

    /** The item form's words under a choice that is made with the item and never changed. */
    public const string SET_WHEN_MADE = 'Can\'t be changed once the item is made.';

    /** The item form's words under Numbered units while the item is a donation. */
    public const string NO_UNITS_FOR_DONATION = 'A donation has no numbered units.';

    /** The item form's words under the tax class while the item is a donation. */
    public const string DONATION_TAX = 'Set for every donation on the Tax rates page.';

    /** The item form's words beside Any amount while the item is no donation. */
    public const string ANY_AMOUNT_DONATION_ONLY = 'Only for a donation.';

    /** The item form's words under Included with while the item has no numbered units. */
    public const string INCLUDED_NUMBERED_ONLY = 'Only for an item with numbered units.';

    /**
     * An item's type.
     *
     * @param  Item  $item  The item.
     * @return string "Donation" or "Item".
     */
    public static function type(Item $item): string
    {
        return $item->donation ? 'Donation' : 'Item';
    }

    /**
     * Whether the Store shows an item (SVC-13).
     *
     * @param  Item  $item  The item.
     * @return string "Yes" or "No".
     */
    public static function shown(Item $item): string
    {
        return $item->shownInStore ? 'Yes' : 'No';
    }

    /**
     * Whether an item is offered in the Store.
     *
     * @param  Item  $item  The item.
     * @return string "Offered" or "Not offered".
     */
    public static function status(Item $item): string
    {
        return $item->offered ? 'Offered' : 'Not offered';
    }

    /**
     * The prices an item is offered at, joined: `$5.00 a month, $50.00 a year`.
     *
     * @param  list<ItemPrice>  $prices  Its prices, as the API lists them.
     * @return string The prices offered; "No price" where none is.
     */
    public static function prices(array $prices): string
    {
        $shown = [];
        foreach ($prices as $price) {
            if ($price->offered) {
                $shown[] = self::price($price);
            }
        }

        return $shown === [] ? 'No price' : implode(', ', $shown);
    }

    /**
     * One price as a person reads it: `$5.00 one time`, `$5.00 a month`, `Any amount a month`.
     *
     * @param  ItemPrice  $price  The price, as the API lists it.
     */
    public static function price(ItemPrice $price): string
    {
        $amount = $price->price === null ? self::ANY_AMOUNT : MembershipWords::money($price->price);

        return $amount.match ($price->term) {
            ItemPriceTerm::Once => ' one time',
            ItemPriceTerm::Monthly => ' a month',
            ItemPriceTerm::Yearly => ' a year',
            default => ', '.Words::of($price->term),
        };
    }

    /**
     * How often a price is paid, as the form names it.
     *
     * @param  ItemPriceTerm  $term  The term.
     * @return string "One time", "Monthly" or "Yearly".
     */
    public static function term(ItemPriceTerm $term): string
    {
        return match ($term) {
            ItemPriceTerm::Once => 'One time',
            ItemPriceTerm::Monthly => 'Monthly',
            ItemPriceTerm::Yearly => 'Yearly',
        };
    }

    /**
     * How often a recurring item is charged.
     *
     * @param  PlanTerm|string  $term  As the API gives it.
     * @return string "Monthly" or "Yearly".
     */
    public static function recurringTerm(PlanTerm|string $term): string
    {
        return match ($term) {
            PlanTerm::Monthly => 'Monthly',
            PlanTerm::Yearly => 'Yearly',
            default => Words::of($term),
        };
    }

    /**
     * Who can buy an item.
     *
     * @param  ItemTakenBy|string  $takenBy  As the API gives it.
     */
    public static function buyer(ItemTakenBy|string $takenBy): string
    {
        return match ($takenBy) {
            ItemTakenBy::MembersInGoodStanding => 'Members in good standing',
            ItemTakenBy::AdminsAssign => 'Admins only',
            ItemTakenBy::Anyone => 'Anyone',
            default => Words::of($takenBy),
        };
    }

    /**
     * Who can buy an item, as the item form offers the choice: an item only admins give says that they
     * assign it, since no one buys it.
     *
     * @param  ItemTakenBy  $takenBy  The choice.
     */
    public static function buyerChoice(ItemTakenBy $takenBy): string
    {
        return $takenBy === ItemTakenBy::AdminsAssign ? 'No one; admins assign it' : self::buyer($takenBy);
    }

    /**
     * How many units of an item are free: `3 of 20 free`; a dash for an item with no numbered units.
     *
     * @param  Item  $item  The item.
     */
    public static function units(Item $item): string
    {
        return ItemWords::freeUnits($item) ?? '—';
    }

    /**
     * Where a waitlist entry stands.
     *
     * @param  ItemWaitlistEntryState|string  $state  As the API gives it.
     */
    public static function waitlistState(ItemWaitlistEntryState|string $state): string
    {
        return match ($state) {
            ItemWaitlistEntryState::Waiting => 'Waiting',
            ItemWaitlistEntryState::Offered => 'Offered',
            ItemWaitlistEntryState::Accepted => 'Accepted',
            ItemWaitlistEntryState::Left => 'Left',
            ItemWaitlistEntryState::Closed => 'Closed',
            default => Words::of($state),
        };
    }
}
