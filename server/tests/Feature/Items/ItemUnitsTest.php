<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Items\ItemUnit;
use App\Services\Items\ItemUnits;
use App\Support\Refusal;
use Tests\ApiTestCase;

/**
 * The units of extra items (docs/design.md SVC-1, SVC-2, SVC-12): a unit's number is its own within its
 * item among the units not retired, without regard to case; a unit is free while it is neither retired
 * nor held, and whether it is held is the contract's answer alone.
 */
final class ItemUnitsTest extends ItemsTestCase
{
    public function test_a_units_number_is_its_own_within_an_item(): void
    {
        $item = $this->items->item();
        $other = $this->items->item();
        $units = $this->app->make(ItemUnits::class);
        $this->items->unit($item, 'Shelf 4');

        $taken = $units->add($item, 'SHELF 4', 'Elsewhere');
        $this->assertInstanceOf(Refusal::class, $taken);
        $this->assertSame(RefusalCode::UnitNumberTaken, $taken->code);
        $this->assertInstanceOf(ItemUnit::class, $units->add($other, 'Shelf 4', 'Another room'), 'Another service may use the number.');
    }

    public function test_a_retired_unit_is_not_free_and_gives_up_its_number(): void
    {
        $item = $this->items->item();
        $units = $this->app->make(ItemUnits::class);
        $kept = $this->items->unit($item);
        $retired = $this->items->unit($item, 'R-1');

        $this->assertInstanceOf(ItemUnit::class, $units->retire($retired));

        $this->assertSame([$kept->id], array_map(static fn (ItemUnit $unit): int => $unit->id, $units->free($item)));
        $this->assertSame(['units' => 1, 'free' => 1], ApiTestCase::withoutTags($units->countsOf([$item])[$item->id]));
        $again = $units->add($item, 'R-1', 'The same rack');
        $this->assertInstanceOf(ItemUnit::class, $again, 'The number of a retired unit may be given to another.');
        $this->assertTrue($this->stored(ItemUnit::class)->whereKey($retired->id)->firstOrFail()->isRetired(), 'A retired unit is kept.');
    }

    public function test_a_held_unit_is_not_free_and_with_nothing_held_every_unit_in_use_is(): void
    {
        $item = $this->items->item();
        $units = $this->app->make(ItemUnits::class);
        $first = $this->items->unit($item);
        $second = $this->items->unit($item);

        $this->assertCount(2, $units->free($item));
        $this->occupancy->hold($first);

        $this->assertSame([$second->id], array_map(static fn (ItemUnit $unit): int => $unit->id, $units->free($item)));
        $this->assertSame(['units' => 2, 'free' => 1], ApiTestCase::withoutTags($units->countsOf([$item])[$item->id]));
        $plain = $this->items->item(numbered: false);
        $this->assertNull($units->countsOf([$plain])[$plain->id], 'A service with no numbered units has no count.');
    }

    public function test_a_retired_unit_renumbered_keeps_no_number_from_a_unit_in_use(): void
    {
        $item = $this->items->item();
        $units = $this->app->make(ItemUnits::class);
        $retired = $this->items->unit($item, 'Q-0');
        $this->assertInstanceOf(ItemUnit::class, $units->retire($retired));
        $inUse = $this->items->unit($item, 'Q-1');

        $this->assertInstanceOf(ItemUnit::class, $units->change($retired, 'q-1', 'The old rack'), 'A retired unit holds no number, so it may carry one in use.');
        $this->assertSame(['q-1', 'The old rack'], array_values($this->stored(ItemUnit::class)->whereKey($retired->id)->firstOrFail()->only(['number', 'location'])));
        $this->assertSame('Q-1', $this->stored(ItemUnit::class)->whereKey($inUse->id)->value('number'), 'The unit in use keeps its own number.');

        $taken = $units->add($item, 'Q-1', 'Elsewhere');
        $this->assertInstanceOf(Refusal::class, $taken);
        $this->assertSame(RefusalCode::UnitNumberTaken, $taken->code, 'The number is still the unit in use\'s.');
        $this->assertSame(2, $this->stored(ItemUnit::class)->where('item_id', $item->id)->count());
    }
}
