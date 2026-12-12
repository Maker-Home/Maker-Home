<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Items\RecurringItemState;
use App\Enums\Items\UnitState;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Services\Memberships\MembershipDays;
use App\Support\Items\RecurringItemView;
use App\Support\Items\UnitStateView;

/**
 * The one decider of where each numbered unit of an extra item stands today (docs/design.md SVC-14, SVC-15,
 * P6): worked out when asked from the unit, the holding that holds it and the live offers of its item's
 * waitlist, and never stored.
 *
 * A retired unit is out of use. A held unit stands as its holding does: paid while the holding is active,
 * overdue while it is in grace, and to be cleared once it stands expired or ended, by its item's days to
 * clear after the first day it did. A unit held by nobody is offered where the item's waitlist holds a live
 * offer for it: an offer names no unit, so the first free units in the list's order are drawn offered, one
 * for each live offer. Any other is free.
 *
 * Every unit of an item is read in the list's order ({@see ItemUnits::inListOrder()}) so the units drawn
 * offered are the same wherever they are asked. The units are the subject, whatever the item is (P3). A
 * set of items is read together: one statement for the units, then the holdings and the offers of all of
 * them at once.
 */
final readonly class UnitStates
{
    /**
     * @param  RecurringItemReader  $holdings  The holdings that hold the units, read whole.
     * @param  ItemWaitlistReader  $waitlists  How many live offers each item's waitlist holds.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private RecurringItemReader $holdings,
        private ItemWaitlistReader $waitlists,
        private MembershipDays $days,
    ) {}

    /**
     * Where every unit of some items stands today.
     *
     * @param  list<Item>  $items  The items; one that hands out no numbered units has none.
     * @return array<int, array<int, UnitStateView>> By the items' row keys, then the units' row keys in
     *                                               the list's order; an item with no unit is left out.
     */
    public function statesOf(array $items): array
    {
        $itemKeys = array_values(array_map(static fn (Item $item): int => $item->id, array_filter($items, static fn (Item $item): bool => $item->numbered)));
        if ($itemKeys === []) {
            return [];
        }
        /** @var list<ItemUnit> $units */
        $units = array_values(ItemUnits::inListOrder(ItemUnit::query()->whereIn('item_id', $itemKeys))->get()->all());
        $live = array_values(array_filter($units, static fn (ItemUnit $unit): bool => ! $unit->isRetired()));
        $holdings = $this->holdings->holdingsOfUnits(array_map(static fn (ItemUnit $unit): int => $unit->id, $live));
        $views = [];
        foreach ($this->holdings->views(array_values($holdings)) as $view) {
            if ($view->holding->item_unit_id !== null) {
                $views[$view->holding->item_unit_id] = $view;
            }
        }
        $offers = $this->waitlists->offeredUnitsOf($itemKeys);
        $today = $this->days->today();
        $states = [];
        foreach ($units as $unit) {
            $view = $unit->isRetired() ? null : ($views[$unit->id] ?? null);
            if ($unit->isRetired()) {
                $state = new UnitStateView(UnitState::OutOfUse, null, null);
            } elseif ($view !== null) {
                $state = self::held($view, $today);
            } elseif (($offers[$unit->item_id] ?? 0) > 0) {
                $offers[$unit->item_id]--;
                $state = new UnitStateView(UnitState::Offered, null, null);
            } else {
                $state = new UnitStateView(UnitState::Free, null, null);
            }
            $states[$unit->item_id][$unit->id] = $state;
        }

        return $states;
    }

    /**
     * Where the units of one item stand today.
     *
     * @param  Item  $item  The item.
     * @return array<int, UnitStateView> By the units' row keys, in the list's order.
     */
    public function of(Item $item): array
    {
        return $this->statesOf([$item])[$item->id] ?? [];
    }

    /**
     * How many units of each of some items stand in each state today.
     *
     * @param  list<Item>  $items  The items.
     * @return array<int, array<value-of<UnitState>, int>> By the items' row keys; an item that hands out no
     *                                                     numbered units is left out, and one with none
     *                                                     counts none in each.
     */
    public function countsOf(array $items): array
    {
        $states = $this->statesOf($items);
        $counts = [];
        foreach ($items as $item) {
            if (! $item->numbered) {
                continue;
            }
            $count = array_fill_keys(array_map(static fn (UnitState $state): string => $state->value, UnitState::cases()), 0);
            foreach ($states[$item->id] ?? [] as $view) {
                $count[$view->state->value]++;
            }
            $counts[$item->id] = $count;
        }

        return $counts;
    }

    /**
     * Where a held unit stands: as its holding does today.
     *
     * @param  RecurringItemView  $view  The holding that holds it.
     * @param  string  $today  Today, `Y-m-d`.
     */
    private static function held(RecurringItemView $view, string $today): UnitStateView
    {
        return match ($view->stateOn($today)) {
            RecurringItemState::Active => new UnitStateView(UnitState::Paid, null, $view),
            RecurringItemState::Grace => new UnitStateView(UnitState::Overdue, null, $view),
            RecurringItemState::Expired, RecurringItemState::Ended => new UnitStateView(UnitState::ToClear, $view->details->clearBy($today), $view),
        };
    }
}
