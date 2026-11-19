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
use App\Support\Api\Caller;

/**
 * The answers of the items operations, each read with what it carries beside the record: an item with
 * its terms, its pictures, its counts of units, the length of its waitlist and its included units, a unit
 * with its item's id and whether it is held. A page is read together, one query for each type of fact.
 *
 * An item is answered whole only to a caller who may manage items, for every item (SVC-1, SVC-2).
 * Anyone else is given an item only while it is offered, with only the terms it is offered on and
 * without the tax class its lines are set apart in, and is answered of any other item as of an id
 * that names nothing.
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
     */
    public function __construct(
        private Items $items,
        private ItemUnits $units,
        private ItemWaitlistReader $waitlists,
        private ItemPictures $pictures,
        private PermissionAnswer $permissions,
        private IncludedUnits $included,
    ) {}

    /**
     * Whether the caller is answered items whole: true where they may manage every item, by a
     * live role or a key's grant.
     *
     * @param  Caller  $caller  Who is calling; nobody included.
     */
    public function wholeFor(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::MoneyItemManage) === true;
    }

    /**
     * The answers for items, in the order given.
     *
     * @param  list<Item>  $items  The items; for an answer that is not whole, only offered ones.
     * @param  bool  $whole  Whether each is answered whole, every term and the tax class with it, or with
     *                       only the terms it is offered on and no tax class.
     * @return list<ItemAnswer>
     */
    public function items(array $items, bool $whole): array
    {
        $terms = $this->items->termsOf($items);
        $counts = $this->units->countsOf($items);
        $asked = $this->waitlists->askedOf($items);
        $lengths = $this->waitlists->lengthsOf(array_map(static fn (Item $item): int => $item->id, $items));
        $pictures = $this->pictures->of(array_map(static fn (Item $item): int => $item->id, $items));
        $included = $whole ? $this->included->rowsOf($items) : [];

        return array_map(static function (Item $item) use ($terms, $counts, $asked, $lengths, $pictures, $whole, $included): ItemAnswer {
            $count = $counts[$item->id];

            return ItemAnswer::of(
                $item,
                $whole ? $terms[$item->id] : array_values(array_filter($terms[$item->id], static fn (ItemPrice $term): bool => $term->offered)),
                $count === null ? null : ['units' => $count['units'], 'free' => max(0, $count['free'] - ($asked[$item->id] ?? 0)), 'waiting' => $lengths[$item->id] ?? 0],
                $whole,
                $pictures[$item->id] ?? [],
                $included[$item->id] ?? [],
            );
        }, $items);
    }

    /**
     * The answer for one item.
     *
     * @param  Item  $item  The item; for an answer that is not whole, an offered one.
     * @param  bool  $whole  Whether it is answered whole, as {@see items()} says.
     */
    public function item(Item $item, bool $whole): ItemAnswer
    {
        return $this->items([$item], $whole)[0];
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
