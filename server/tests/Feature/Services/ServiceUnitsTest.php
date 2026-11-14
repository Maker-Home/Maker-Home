<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Services\ServiceUnit;
use App\Services\Services\ServiceUnits;
use App\Support\Refusal;

/**
 * The units of extra services (docs/design.md SVC-1, SVC-2, SVC-12): a unit's number is its own within its
 * service among the units not retired, without regard to case; a unit is free while it is neither retired
 * nor held, and whether it is held is the seam's answer alone.
 */
final class ServiceUnitsTest extends ServicesTestCase
{
    public function test_a_units_number_is_its_own_within_a_service(): void
    {
        $service = $this->services->service();
        $other = $this->services->service();
        $units = $this->app->make(ServiceUnits::class);
        $this->services->unit($service, 'Shelf 4');

        $taken = $units->add($service, 'SHELF 4', 'Elsewhere');
        $this->assertInstanceOf(Refusal::class, $taken);
        $this->assertSame(RefusalCode::UnitNumberTaken, $taken->code);
        $this->assertInstanceOf(ServiceUnit::class, $units->add($other, 'Shelf 4', 'Another room'), 'Another service may use the number.');
    }

    public function test_a_retired_unit_is_not_free_and_gives_up_its_number(): void
    {
        $service = $this->services->service();
        $units = $this->app->make(ServiceUnits::class);
        $kept = $this->services->unit($service);
        $retired = $this->services->unit($service, 'R-1');

        $this->assertInstanceOf(ServiceUnit::class, $units->retire($retired));

        $this->assertSame([$kept->id], array_map(static fn (ServiceUnit $unit): int => $unit->id, $units->free($service)));
        $this->assertSame(['units' => 1, 'free' => 1], $units->countsOf([$service])[$service->id]);
        $again = $units->add($service, 'R-1', 'The same rack');
        $this->assertInstanceOf(ServiceUnit::class, $again, 'The number of a retired unit may be given to another.');
        $this->assertTrue($this->stored(ServiceUnit::class)->whereKey($retired->id)->firstOrFail()->isRetired(), 'A retired unit is kept.');
    }

    public function test_a_held_unit_is_not_free_and_with_nothing_held_every_unit_in_use_is(): void
    {
        $service = $this->services->service();
        $units = $this->app->make(ServiceUnits::class);
        $first = $this->services->unit($service);
        $second = $this->services->unit($service);

        $this->assertCount(2, $units->free($service));
        $this->occupancy->hold($first);

        $this->assertSame([$second->id], array_map(static fn (ServiceUnit $unit): int => $unit->id, $units->free($service)));
        $this->assertSame(['units' => 2, 'free' => 1], $units->countsOf([$service])[$service->id]);
        $plain = $this->services->service(numbered: false);
        $this->assertNull($units->countsOf([$plain])[$plain->id], 'A service with no numbered units has no count.');
    }

    public function test_a_retired_unit_renumbered_keeps_no_number_from_a_unit_in_use(): void
    {
        $service = $this->services->service();
        $units = $this->app->make(ServiceUnits::class);
        $retired = $this->services->unit($service, 'Q-1');
        $this->assertInstanceOf(ServiceUnit::class, $units->retire($retired));
        $this->services->unit($service, 'Q-1');

        $this->assertInstanceOf(ServiceUnit::class, $units->change($retired, null, 'The old rack'));
        $this->assertSame('The old rack', $this->stored(ServiceUnit::class)->whereKey($retired->id)->value('location'));
    }
}
