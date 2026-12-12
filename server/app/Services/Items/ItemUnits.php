<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Items\UnitOccupancy;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\ItemUnitFilter;
use App\Support\Items\UnitStateView;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The numbered units of extra items (docs/design.md SVC-1, SVC-2, SVC-12): the one place a unit is
 * added, changed, retired, found and listed, and the one answer to which units of an item are free.
 * Who may do each is the permission function's; each change is audited.
 *
 * A unit's number is its own within its item among the units not retired, compared without regard to
 * case: adding or renumbering a unit takes its item's row for update before it looks, so two at once
 * take turns, and an index holds the rule beneath. A unit is free while it is neither retired nor held,
 * and whether it is held is {@see UnitOccupancy}'s answer, so the free units are right before holdings
 * exist and after. A held unit is not retired: the holding ends and the unit is found empty first. A unit
 * retired stays retired. A unit added is offered to the item's waitlist under the item's lock
 * (SVC-10).
 *
 * An item's units are listed in one stated order, by where each is, then by number as text, then as they
 * were added ({@see inListOrder()}), kept to the states and the place asked (SVC-14). A unit's state is
 * derived ({@see UnitStates}), so a filter on it keeps the keys of the units the decider puts in the states
 * asked, worked out before the page from every unit of the item, which are bounded.
 */
final readonly class ItemUnits
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  UnitOccupancy  $occupancy  Which units are held.
     * @param  MembershipDays  $days  The moment a unit is retired.
     * @param  ItemWaitlists  $waitlists  Offers a unit added.
     * @param  UnitStates  $states  Where each unit stands, for a list kept to some states.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private UnitOccupancy $occupancy,
        private MembershipDays $days,
        private ItemWaitlists $waitlists,
        private UnitStates $states,
    ) {}

    /**
     * Add a unit to an item that hands out numbered units, and offer it to the item's waitlist.
     *
     * @param  Item  $item  The item.
     * @param  string  $number  Its number.
     * @param  string  $location  Where it is.
     * @return ItemUnit|Refusal A refusal: `itemNotNumbered` for an item that hands out no numbered
     *                          units; `unitNumberTaken` naming `number` for a number another unit of the
     *                          item not retired has.
     */
    public function add(Item $item, string $number, string $location): ItemUnit|Refusal
    {
        if (! $item->numbered) {
            return new Refusal(RefusalCode::ItemNotNumbered, 'This service hands out no numbered units.', 'The service was made with numbered false, which never changes.');
        }

        return $this->connections->connection()->transaction(function () use ($item, $number, $location): ItemUnit|Refusal {
            $locked = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($this->numberTaken($item->id, $number, null)) {
                return self::numberTakenRefusal($number);
            }
            $unit = new ItemUnit(['item_id' => $item->id, 'number' => $number, 'location' => $location]);
            $unit->save();
            $this->waitlists->offer($locked);

            return $unit;
        });
    }

    /**
     * Change a unit's number or where it is: each given, and nothing else. A change that changes nothing
     * writes nothing.
     *
     * @param  ItemUnit  $unit  The unit; it is given the stored values after the change.
     * @param  ?string  $number  A new number; null to keep it.
     * @param  ?string  $location  Where it is now; null to keep it.
     * @return ItemUnit|Refusal A refusal with code `unitNumberTaken` naming `number` for a number another
     *                          unit of the item not retired has.
     */
    public function change(ItemUnit $unit, ?string $number, ?string $location): ItemUnit|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($unit, $number, $location): ItemUnit|Refusal {
            Item::query()->whereKey($unit->item_id)->lockForUpdate()->firstOrFail();
            $stored = ItemUnit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            if ($number !== null && ! $stored->isRetired() && $this->numberTaken($stored->item_id, $number, $stored->id)) {
                return self::numberTakenRefusal($number);
            }
            $stored->fill(array_filter(['number' => $number, 'location' => $location], static fn (?string $value): bool => $value !== null));
            if ($stored->isDirty()) {
                $stored->save();
            }
            $unit->setRawAttributes($stored->getAttributes(), true);

            return $unit;
        });
    }

    /**
     * Retire a unit, so it is never free again. A unit retired already is answered as it is.
     *
     * @param  ItemUnit  $unit  The unit; it is given the stored values after the change.
     * @return ItemUnit|Refusal A refusal with code `unitHeld` for a unit that is held.
     */
    public function retire(ItemUnit $unit): ItemUnit|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($unit): ItemUnit|Refusal {
            $stored = ItemUnit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            if (! $stored->isRetired()) {
                if ($this->occupancy->getOccupancy([$stored]) !== []) {
                    return new Refusal(RefusalCode::UnitHeld, 'This unit is held, so it is deleted only once it is given up and found empty.', 'The unit is held.');
                }
                $stored->setAttribute('retired_at', $this->days->now());
                $stored->save();
            }
            $unit->setRawAttributes($stored->getAttributes(), true);

            return $unit;
        });
    }

    /**
     * A unit by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?ItemUnit
    {
        return ItemUnit::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of an item's units in the list's order, retired ones included, kept to a filter.
     *
     * @param  Item  $item  The item.
     * @param  PageRequest  $page  The page asked for.
     * @param  ItemUnitFilter  $filter  What the list is kept to.
     * @param  array<int, UnitStateView>  $states  Where each unit of the item stands today, by its row key, as
     *                                             {@see UnitStates::of()} gives it; read only where the filter
     *                                             names states.
     * @return Page<ItemUnit>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Item $item, PageRequest $page, ItemUnitFilter $filter, array $states): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($item, $filter, $states);

        /** @var Page<ItemUnit>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A unit's place in its item's list of units as {@see self::page()} gives it, from the same query: the
     * units on either side, its place and the total.
     *
     * @param  Item  $item  The item whose list it is.
     * @param  ItemUnit  $unit  The unit, one of the item's.
     * @param  ItemUnitFilter  $filter  What the list is kept to.
     * @return Neighbors<ItemUnit>
     */
    public function neighbors(Item $item, ItemUnit $unit, ItemUnitFilter $filter): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($item, $filter, $filter->states === [] ? [] : $this->states->of($item));

        /** @var Neighbors<ItemUnit> */
        return $this->pager->neighbors($query, $unit);
    }

    /**
     * A query of units put in the list's one stated order: by where each is, then by number, then as they
     * were added, so the order is total. The number column's collation orders a run of digits by its value,
     * so 2 comes before 10 and A-9 before A-10.
     *
     * @param  Builder<ItemUnit>  $query  The units.
     * @return Builder<ItemUnit>
     */
    public static function inListOrder(Builder $query): Builder
    {
        return $query->orderBy('location')->orderBy('number')->orderBy('id');
    }

    /**
     * The free units of an item, the oldest first: neither retired nor held. None for an item that
     * hands out no numbered units.
     *
     * @param  Item  $item  The item.
     * @return list<ItemUnit>
     */
    public function free(Item $item): array
    {
        /** @var list<ItemUnit> $live */
        $live = array_values(ItemUnit::query()->where('item_id', $item->id)->whereNull('retired_at')->orderBy('id')->get()->all());
        $held = $this->occupancy->getOccupancy($live);

        return array_values(array_filter($live, static fn (ItemUnit $unit): bool => ! in_array($unit->id, $held, true)));
    }

    /**
     * How many units each item has that are not retired, and how many of those are free; null for a
     * item that hands out no numbered units.
     *
     * @param  list<Item>  $items  The items.
     * @return array<int, ?array{units: int, free: int}> By the items' row keys.
     */
    public function countsOf(array $items): array
    {
        $counts = [];
        $numbered = [];
        foreach ($items as $item) {
            $counts[$item->id] = $item->numbered ? ['units' => 0, 'free' => 0] : null;
            if ($item->numbered) {
                $numbered[] = $item->id;
            }
        }
        if ($numbered === []) {
            return $counts;
        }
        /** @var list<ItemUnit> $live */
        $live = array_values(ItemUnit::query()->whereIn('item_id', $numbered)->whereNull('retired_at')->orderBy('id')->get()->all());
        $held = $this->occupancy->getOccupancy($live);
        foreach ($live as $unit) {
            $count = $counts[$unit->item_id] ?? ['units' => 0, 'free' => 0];
            $count['units']++;
            if (! in_array($unit->id, $held, true)) {
                $count['free']++;
            }
            $counts[$unit->item_id] = $count;
        }

        return $counts;
    }

    /**
     * Which of some units are held.
     *
     * @param  list<ItemUnit>  $units  The units.
     * @return list<int> The row keys of those held.
     */
    public function heldOf(array $units): array
    {
        return $this->occupancy->getOccupancy($units);
    }

    /**
     * The public id of a unit's item.
     *
     * @param  ItemUnit  $unit  The unit.
     */
    public function itemPublicId(ItemUnit $unit): string
    {
        return (string) Item::query()->whereKey($unit->item_id)->value('public_id');
    }

    /**
     * An item's units, as a page of them and a unit's place among them both read them: every unit, retired
     * ones included, in the list's order, kept to a filter.
     *
     * @param  Item  $item  The item.
     * @param  ItemUnitFilter  $filter  What the list is kept to.
     * @param  array<int, UnitStateView>  $states  Where each unit of the item stands, by its row key; read only
     *                                             where the filter names states.
     * @return Builder<ItemUnit>
     */
    private function listQuery(Item $item, ItemUnitFilter $filter, array $states): Builder
    {
        $query = ItemUnit::query()->where('item_id', $item->id);
        $filter->retired ? $query->whereNotNull('retired_at') : $query->whereNull('retired_at');
        if ($filter->location !== null) {
            $query->where('location', $filter->location);
        }
        if ($filter->states !== []) {
            $kept = array_keys(array_filter($states, static fn (UnitStateView $view): bool => in_array($view->state, $filter->states, true)));
            $query->whereIn('id', $kept);
        }

        return self::inListOrder($query);
    }

    /**
     * Whether another unit of an item that is not retired has a number, without regard to case.
     *
     * @param  int  $itemId  The item's row key.
     * @param  string  $number  The number.
     * @param  ?int  $exceptUnitId  The unit being renumbered, which does not count; null for none.
     */
    private function numberTaken(int $itemId, string $number, ?int $exceptUnitId): bool
    {
        $query = ItemUnit::query()->where('item_id', $itemId)->whereNull('retired_at')->whereRaw('lower(number) = lower(?)', [$number]);
        if ($exceptUnitId !== null) {
            $query->whereKeyNot($exceptUnitId);
        }

        return $query->exists();
    }

    /**
     * The refusal of a number another unit has.
     *
     * @param  string  $number  The number.
     */
    private static function numberTakenRefusal(string $number): Refusal
    {
        return new Refusal(RefusalCode::UnitNumberTaken, "Another unit of this service is numbered {$number} already.", 'A unit of the service that is not retired has that number, compared without regard to case.', ['number' => 'In use by another unit of the service.']);
    }
}
