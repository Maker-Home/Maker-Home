<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Item;
use App\ApiClient\ItemPrice;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\ItemUnit;
use App\ApiClient\PlanTerm;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemState;
use App\ApiClient\RecurringItemUnit;
use App\Enums\Tone;

/**
 * The words the items pages, the admin's and the member's, write for what the item operations
 * answer (docs/design.md SVC-1 to SVC-12): each price with how often it is charged, who may take a
 * item, where a holding stands, what a unit is and where, and how many units are free. A value of a
 * list this client does not know is written by {@see Words::of()}, never as the value.
 */
final class ItemWords
{
    /** What a page says of an item whose every unit is held, in the words the server gives the reason. */
    public const string NONE_FREE = 'Every unit of this item is taken.';

    /**
     * The prices an item is offered on, joined: `$5.00 a month, or $50.00 a year`.
     *
     * @param  list<ItemPrice>  $terms  Its terms, as the API lists them.
     * @param  bool  $offeredOnly  Whether a term taken off is left out.
     * @return string The prices; "No price" where none is left.
     */
    public static function prices(array $terms, bool $offeredOnly = true): string
    {
        $shown = [];
        foreach ($terms as $term) {
            if ((! $offeredOnly || $term->offered) && $term->price !== null) {
                $shown[] = self::price($term);
            }
        }

        return $shown === [] ? 'No price' : implode(', or ', $shown);
    }

    /**
     * One price as a person reads it: `$5.00 a month`; "No price" where the giver chooses the amount.
     *
     * @param  ItemPrice  $term  The price, as the API lists it.
     */
    public static function price(ItemPrice $term): string
    {
        $length = $term->term instanceof ItemPriceTerm ? $term->term->value : $term->term;

        return $term->price === null ? 'No price' : MembershipWords::price($term->price, PlanTerm::tryFrom($length) ?? $length);
    }

    /**
     * Who may take an item.
     *
     * @param  ItemTakenBy|string  $takenBy  As the API gives it.
     */
    public static function takenBy(ItemTakenBy|string $takenBy): string
    {
        return match ($takenBy) {
            ItemTakenBy::MembersInGoodStanding => 'Members buy it themselves',
            ItemTakenBy::AdminsAssign => 'Only an admin assigns it',
            default => Words::of($takenBy),
        };
    }

    /**
     * Where a holding stands today.
     *
     * @param  RecurringItemState|string  $state  As the API gives it.
     */
    public static function state(RecurringItemState|string $state): string
    {
        return match ($state) {
            RecurringItemState::Active => 'Active',
            RecurringItemState::Grace => 'Payment late',
            RecurringItemState::Expired => 'Expired',
            RecurringItemState::Ended => 'Ended',
            default => Words::of($state),
        };
    }

    /**
     * The tone of the status for where a holding stands.
     *
     * @param  RecurringItemState|string  $state  As the API gives it.
     */
    public static function stateTone(RecurringItemState|string $state): Tone
    {
        return match ($state) {
            RecurringItemState::Active => Tone::Success,
            RecurringItemState::Grace => Tone::Warning,
            RecurringItemState::Expired => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /**
     * How often a holding is charged: `Every month`.
     *
     * @param  PlanTerm|string  $term  As the API gives it.
     */
    public static function term(PlanTerm|string $term): string
    {
        return MembershipWords::renews($term);
    }

    /**
     * A unit as a person finds it: `14, rack B`.
     *
     * @param  RecurringItemUnit|ItemUnit  $unit  The unit, as a holding names it or as it is listed.
     */
    public static function unit(RecurringItemUnit|ItemUnit $unit): string
    {
        return $unit->number.', '.$unit->location;
    }

    /**
     * How many units of an item are free: `3 of 10 free`; null for an item with no numbered units.
     *
     * @param  Item  $item  The item.
     */
    public static function freeUnits(Item $item): ?string
    {
        if ($item->units === null || $item->freeUnits === null) {
            return null;
        }

        return $item->freeUnits.' of '.$item->units.' free';
    }

    /**
     * Whether a numbered item has no unit free now.
     *
     * @param  Item  $item  The item.
     */
    public static function noneFree(Item $item): bool
    {
        return $item->freeUnits !== null && $item->freeUnits <= 0;
    }

    /**
     * Where a unit stands: free, held or retired.
     *
     * @param  ItemUnit  $unit  The unit.
     */
    public static function unitState(ItemUnit $unit): string
    {
        return $unit->retiredAt !== null ? 'Deleted' : ($unit->held ? 'Held' : 'Free');
    }

    /**
     * What a holding comes to next: the day it is next charged, the day it ends where its ending was
     * asked, or nothing more.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function next(RecurringItem $holding): string
    {
        if ($holding->endingAskedAt !== null && in_array($holding->state, [RecurringItemState::Active, RecurringItemState::Grace], true)) {
            return 'Ends after '.MembershipWords::day($holding->paidThrough, 'its first payment');
        }
        if ($holding->nextDueOn !== null) {
            return 'Next charged on '.MembershipWords::day($holding->nextDueOn);
        }
        if ($holding->paidThrough === null && $holding->state === RecurringItemState::Active) {
            return 'Its first payment is being made';
        }

        return 'Not charged again';
    }

    /**
     * Whether a holding still runs and may be asked to end.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function mayEnd(RecurringItem $holding): bool
    {
        return $holding->endingAskedAt === null && in_array($holding->state, [RecurringItemState::Active, RecurringItemState::Grace], true);
    }

    /**
     * Whether a holding's unit waits for an admin to find it empty: the holding no longer runs and its
     * unit was not found empty yet.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function waitsToBeEmptied(RecurringItem $holding): bool
    {
        return $holding->unit !== null && $holding->unitReleasedAt === null
            && in_array($holding->state, [RecurringItemState::Expired, RecurringItemState::Ended], true);
    }
}
