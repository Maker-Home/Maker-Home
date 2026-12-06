<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Items\Item as ItemAnswer;
use App\Http\Resources\Items\ItemPicture;
use App\Http\Resources\Items\ItemUnit as ItemUnitAnswer;
use App\Http\Resources\Items\ItemUnitsByState;
use App\Http\Resources\Reference;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Services\Payments\PaymentMethods;
use App\Support\Api\Caller;
use App\Support\Files\PictureAddresses;
use App\Support\Items\ItemBuyer;
use App\Support\Items\UnitStateView;

/**
 * The answers of the items operations, each read with what it carries beside the record: an item with
 * its terms, its pictures, its counts of units, the length of its waitlist and its included units, a unit
 * with its item's id and whether it is held. A page is read together, one query for each type of fact.
 *
 * An item is answered whole only to a caller who may manage items, for every item (SVC-1, SVC-2).
 * Anyone else is given an item only while it is offered, with only the terms it is offered on and
 * without the tax class its lines are set apart in, and is answered of any other item as of an id
 * that names nothing.
 *
 * The Store's list and an item's read also answer, on each price offered, what the checkout of a
 * purchase at it will ask for the caller (PAY-4), by the rule the purchase is opened with, so a page can
 * draw the choice of plugin before the purchase exists. Whether the person signed in has a saved method
 * is read once for the whole answer, and only where a price answered recurs.
 */
final readonly class ItemAnswers
{
    /**
     * @param  Items  $items  The items' terms.
     * @param  ItemUnits  $units  The units, their counts and which are held.
     * @param  ItemWaitlistReader  $waitlists  The units each waitlist asks, and its length.
     * @param  ItemPictures  $pictures  Each item's pictures.
     * @param  PermissionAnswer  $permissions  Whether a caller may manage every item.
     * @param  IncludedUnits  $included  Each item's included units.
     * @param  ItemPurchases  $purchases  Whether a purchase at a price saves the card entered.
     * @param  PaymentMethods  $methods  Whether the person signed in has a saved method.
     * @param  UnitStates  $states  Where each unit stands today.
     * @param  PictureAddresses  $addresses  The URL of each picture.
     */
    public function __construct(
        private Items $items,
        private ItemUnits $units,
        private ItemWaitlistReader $waitlists,
        private ItemPictures $pictures,
        private PermissionAnswer $permissions,
        private IncludedUnits $included,
        private ItemPurchases $purchases,
        private PaymentMethods $methods,
        private UnitStates $states,
        private PictureAddresses $addresses,
    ) {}

    /**
     * Whether the caller is answered items whole: true where they may manage every item, by a
     * live role or a key's grant.
     *
     * @param  Caller  $caller  Who is calling; nobody included.
     */
    public function wholeFor(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::MembersItemEdit) === true;
    }

    /**
     * The answers for items, in the order given.
     *
     * @param  list<Item>  $items  The items; for an answer that is not whole, only offered ones.
     * @param  bool  $whole  Whether each is answered whole, every term and the tax class with it, or with
     *                       only the terms it is offered on and no tax class.
     * @param  ?ItemBuyer  $buyer  Who each price offered answers its checkout for; null where the answer
     *                             says nothing of checkouts.
     * @param  ?Caller  $caller  Who is calling: how many units of each item stand in each state is worked out
     *                           only for a caller who may list every item's units, the one it is shown to; null
     *                           for an answer that shows it to nobody.
     * @return list<ItemAnswer>
     */
    public function items(array $items, bool $whole, ?ItemBuyer $buyer = null, ?Caller $caller = null): array
    {
        $terms = $this->items->termsOf($items);
        $counts = $this->units->countsOf($items);
        $asked = $this->waitlists->askedOf($items);
        $lengths = $this->waitlists->lengthsOf(array_map(static fn (Item $item): int => $item->id, $items));
        $pictures = $this->pictures->of(array_map(static fn (Item $item): int => $item->id, $items));
        $included = $whole ? $this->included->rowsOf($items) : [];
        $savesMethods = $buyer === null ? [] : $this->savesMethods($items, $terms, $buyer);
        $byState = $caller !== null && $this->permissions->holdsForEveryRecord($caller, Permission::MembersItemUnitView) === true ? $this->states->countsOf($items) : [];

        return array_map(function (Item $item) use ($terms, $counts, $asked, $lengths, $pictures, $whole, $included, $savesMethods, $byState): ItemAnswer {
            $count = $counts[$item->id];

            return ItemAnswer::of(
                $item,
                $whole ? $terms[$item->id] : array_values(array_filter($terms[$item->id], static fn (ItemPrice $term): bool => $term->offered)),
                $count === null ? null : ['units' => $count['units'], 'free' => max(0, $count['free'] - ($asked[$item->id] ?? 0)), 'waiting' => $lengths[$item->id] ?? 0],
                $whole,
                array_map(fn (array $picture): ItemPicture => ItemPicture::of($picture[0], $this->addresses->ofItemPicture($item->publicId(), $picture[0]->publicId())), $pictures[$item->id] ?? []),
                $included[$item->id] ?? [],
                $savesMethods,
                isset($byState[$item->id]) ? ItemUnitsByState::of($byState[$item->id]) : null,
            );
        }, $items);
    }

    /**
     * For each price offered of the items a purchase can be opened for ({@see ItemPurchases::sold()}),
     * whether a purchase at it by the buyer saves the card entered. An item taken with the saved method and
     * no checkout, one for members or with numbered units, and an item not offered say nothing of a
     * checkout. Whether the buyer has a saved method is read once, and only where one of those prices recurs.
     *
     * @param  list<Item>  $items  The items.
     * @param  array<int, list<ItemPrice>>  $terms  Each item's prices, by the item's row key.
     * @param  ItemBuyer  $buyer  Who would buy.
     * @return array<int, bool> By the price's row key.
     */
    private function savesMethods(array $items, array $terms, ItemBuyer $buyer): array
    {
        $sold = array_map(static fn (Item $item): array => $terms[$item->id], array_values(array_filter($items, ItemPurchases::sold(...))));
        $offered = array_values(array_filter(array_merge([], ...$sold), static fn (ItemPrice $term): bool => $term->offered));
        $recurs = array_filter($offered, static fn (ItemPrice $term): bool => $term->term->recurs() !== null) !== [];
        $hasSaved = $recurs && $buyer->person !== null && $this->methods->savedFor($buyer->person) !== null;
        $saves = [];
        foreach ($offered as $term) {
            $saves[$term->id] = $this->purchases->savesMethod($term, $hasSaved);
        }

        return $saves;
    }

    /**
     * The answer for one item.
     *
     * @param  Item  $item  The item; for an answer that is not whole, an offered one.
     * @param  bool  $whole  Whether it is answered whole, as {@see items()} says.
     * @param  ?ItemBuyer  $buyer  Who each price offered answers its checkout for, as {@see items()} says.
     * @param  ?Caller  $caller  Who is calling, as {@see items()} says.
     */
    public function item(Item $item, bool $whole, ?ItemBuyer $buyer = null, ?Caller $caller = null): ItemAnswer
    {
        return $this->items([$item], $whole, $buyer, $caller)[0];
    }

    /**
     * The answers for units of one item, in the order given.
     *
     * @param  Item  $item  Their item.
     * @param  list<ItemUnit>  $units  The units.
     * @param  array<int, UnitStateView>  $states  Where every unit of the item stands today, by its row key, as
     *                                             {@see UnitStates::of()} gives it.
     * @param  Caller  $caller  Who is calling, who is given a holder only where they may read the holding.
     * @return list<ItemUnitAnswer>
     *
     * @throws \LogicException When a unit is not among those whose states were given.
     */
    public function units(Item $item, array $units, array $states, Caller $caller): array
    {
        $everyHolding = $this->permissions->holdsForEveryRecord($caller, Permission::MembersRecurringItemView) === true;

        return array_map(function (ItemUnit $unit) use ($item, $states, $caller, $everyHolding): ItemUnitAnswer {
            $state = $states[$unit->id] ?? throw new \LogicException('Every unit of the item has a state.');

            return ItemUnitAnswer::of($unit, $item->public_id, $state, $this->holderFor($state, $caller, $everyHolding));
        }, $units);
    }

    /**
     * The answer for one unit.
     *
     * @param  ItemUnit  $unit  The unit.
     * @param  Caller  $caller  Who is calling.
     */
    public function unit(ItemUnit $unit, Caller $caller): ItemUnitAnswer
    {
        $item = Item::query()->whereKey($unit->item_id)->firstOrFail();

        return $this->units($item, [$unit], $this->states->of($item), $caller)[0];
    }

    /**
     * Who holds a unit, as this caller is given it: the holding's holder where the caller may read the
     * holding, as a role or a relationship to it gives that; null for none, or a holding not theirs to read.
     *
     * @param  UnitStateView  $state  Where the unit stands, with its holding.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $everyHolding  Whether the caller may read every holding.
     */
    private function holderFor(UnitStateView $state, Caller $caller, bool $everyHolding): ?Reference
    {
        $holding = $state->holding;
        if ($holding === null) {
            return null;
        }
        if (! $everyHolding && ! $this->mayReadHolding($caller, $holding->holding)) {
            return null;
        }

        return Reference::of($holding->holder);
    }

    /**
     * The one rule of whether a unit's holder, and the holding that holds it, are given to a caller (SVC-14,
     * SVC-12, SEC-10): they may read that holding, by a role that reads holdings or by their relationship to
     * it (its holder, its payer or an adult of the holder's household), as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  RecurringItem  $holding  The holding.
     */
    public function mayReadHolding(Caller $caller, RecurringItem $holding): bool
    {
        return $this->permissions->forRecord($caller, [Permission::MembersRecurringItemView, Permission::MembersRecurringItemMineView], $holding) === true;
    }
}
