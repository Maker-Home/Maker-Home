<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Items\Item as ItemAnswer;
use App\Http\Resources\Items\ItemUnit as ItemUnitAnswer;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Services\Payments\PaymentMethods;
use App\Support\Api\Caller;
use App\Support\Items\ItemBuyer;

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
     * @return list<ItemAnswer>
     */
    public function items(array $items, bool $whole, ?ItemBuyer $buyer = null): array
    {
        $terms = $this->items->termsOf($items);
        $counts = $this->units->countsOf($items);
        $asked = $this->waitlists->askedOf($items);
        $lengths = $this->waitlists->lengthsOf(array_map(static fn (Item $item): int => $item->id, $items));
        $pictures = $this->pictures->of(array_map(static fn (Item $item): int => $item->id, $items));
        $included = $whole ? $this->included->rowsOf($items) : [];
        $savesMethods = $buyer === null ? [] : $this->savesMethods($items, $terms, $buyer);

        return array_map(static function (Item $item) use ($terms, $counts, $asked, $lengths, $pictures, $whole, $included, $savesMethods): ItemAnswer {
            $count = $counts[$item->id];

            return ItemAnswer::of(
                $item,
                $whole ? $terms[$item->id] : array_values(array_filter($terms[$item->id], static fn (ItemPrice $term): bool => $term->offered)),
                $count === null ? null : ['units' => $count['units'], 'free' => max(0, $count['free'] - ($asked[$item->id] ?? 0)), 'waiting' => $lengths[$item->id] ?? 0],
                $whole,
                $pictures[$item->id] ?? [],
                $included[$item->id] ?? [],
                $savesMethods,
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
     */
    public function item(Item $item, bool $whole, ?ItemBuyer $buyer = null): ItemAnswer
    {
        return $this->items([$item], $whole, $buyer)[0];
    }

    /**
     * The answers for units of one item, in the order given.
     *
     * @param  Item  $item  Their item.
     * @param  list<ItemUnit>  $units  The units.
     * @return list<ItemUnitAnswer>
     */
    public function units(Item $item, array $units): array
    {
        $held = $this->units->heldOf($units);

        return array_map(static fn (ItemUnit $unit): ItemUnitAnswer => ItemUnitAnswer::of($unit, $item->public_id, in_array($unit->id, $held, true)), $units);
    }

    /**
     * The answer for one unit.
     *
     * @param  ItemUnit  $unit  The unit.
     */
    public function unit(ItemUnit $unit): ItemUnitAnswer
    {
        return ItemUnitAnswer::of($unit, $this->units->itemPublicId($unit), $this->units->heldOf([$unit]) !== []);
    }
}
