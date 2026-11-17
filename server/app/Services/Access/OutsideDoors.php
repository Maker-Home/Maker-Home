<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Support\Areas\AreaChain;

/**
 * Which doors are outside doors (docs/design.md D122, D285, EVT-34): the way into the outermost area
 * that has a reader, an area at which hardware that reads credentials is located, with no such hardware
 * at any area above it. Where a site holds a building and only the building has a reader, the
 * building's door is an outside door. It is worked out when asked, from where the hardware is located
 * then, and nothing is stored. Retired hardware reads nothing. It reads and never writes.
 */
final readonly class OutsideDoors
{
    /**
     * Whether a reader located at an area is at an outside door: no area above it has a reader.
     *
     * @param  AreaChain  $chain  The area the reader is located at, then every area above it.
     */
    public function isOutsideDoor(AreaChain $chain): bool
    {
        $above = array_map(static fn (Area $area): int => $area->id, array_slice($chain->areas, 1));
        if ($above === []) {
            return true;
        }

        return ! Hardware::query()
            ->whereIn('area_id', $above)
            ->whereNull('retired_at')
            ->whereIn('type', self::readingTypes())
            ->exists();
    }

    /**
     * The types of hardware that read credentials: those whose key holds the access check.
     *
     * @return list<string>
     */
    private static function readingTypes(): array
    {
        $types = [];
        foreach (HardwareType::cases() as $type) {
            if (in_array(Permission::AccessCheckStart, $type->permissions(), true)) {
                $types[] = $type->value;
            }
        }

        return $types;
    }
}
