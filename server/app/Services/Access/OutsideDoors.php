<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessDoors;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which doors are outside doors (docs/design.md D122, D285, EVT-34): the way into the outermost area
 * that has a reader that can ask, an area at which hardware that reads credentials is located, with no
 * such hardware at any area above it. Where a site holds a building and only the building has a reader,
 * the building's door is an outside door. A reader counts only while it can ask: it is set up and a key
 * of it works, not revoked and not past its end, and it is not retired. A reader on record that was never
 * set up, or whose key was revoked, makes no door below it an inner one. It is worked out when asked, from
 * where the hardware is located then, and nothing is stored. It reads and never writes.
 */
final readonly class OutsideDoors implements AccessDoors
{
    /**
     * Whether a reader located at an area is at an outside door at a moment: no area above it has a
     * reader that can ask then.
     *
     * @param  Area  $area  The area the reader is located at.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     */
    #[\Override]
    public function isOutsideDoor(Area $area, \DateTimeImmutable $at): bool
    {
        $above = array_map(static fn (Area $one): int => $one->id, array_slice($area->chain()->areas, 1));
        if ($above === []) {
            return true;
        }
        $moment = $at->format(IntegrationKey::MOMENT_FORMAT);

        return ! Hardware::query()
            ->whereIn('area_id', $above)
            ->whereNull('retired_at')
            ->whereIn('type', self::readingTypes())
            ->whereIn('id', static fn (QueryBuilder $keys): QueryBuilder => $keys->select('hardware_id')->from((new IntegrationKey)->getTable())
                ->whereNotNull('hardware_id')
                ->whereNull('revoked_at')
                ->where(static fn (QueryBuilder $end): QueryBuilder => $end->whereNull('expires_at')->orWhere('expires_at', '>', $moment)))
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
