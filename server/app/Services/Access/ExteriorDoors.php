<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessDoors;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which doors are outside doors (docs/design.md D122, D285, EVT-34): the way into the outermost area
 * that has a reader that can ask, an area at which hardware that reads credentials is located, with no
 * such hardware at any area above it. Where a site holds a building and only the building has a reader,
 * the building's door is an outside door. A reader counts only while it can ask: it is set up and a key
 * of it works, not revoked and not past its end, and it is not retired. A reader on record that was never
 * set up, or whose key was revoked, makes no door below it an inner one. It is worked out when asked, from
 * where the hardware is located then, and nothing is stored. The same readers say which of the areas
 * around a place is the nearest a person can badge into, where a guardian's presence is asked (AGE-5). It
 * reads and never writes.
 */
final readonly class ExteriorDoors implements AccessDoors
{
    /**
     * Whether a reader located at an area is at an outside door at a moment: no area above it has a
     * reader that can ask then.
     *
     * @param  Area  $area  The area the reader is located at.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     */
    #[\Override]
    public function isExteriorDoor(Area $area, \DateTimeImmutable $at): bool
    {
        $above = array_map(static fn (Area $one): int => $one->id, array_slice($area->chain()->areas, 1));
        if ($above === []) {
            return true;
        }

        return ! self::readersAt($above, $at)->exists();
    }

    /**
     * The nearest of some areas, the first first, at which a reader that can ask is located at a moment.
     *
     * @param  list<Area>  $areas  The areas, the nearest first.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     * @return ?Area Null where none has one.
     */
    #[\Override]
    public function findNearestWithReader(array $areas, \DateTimeImmutable $at): ?Area
    {
        if ($areas === []) {
            return null;
        }
        $with = array_map(static fn (mixed $key): int => (int) $key, self::readersAt(array_map(static fn (Area $area): int => $area->id, $areas), $at)->distinct()->pluck('area_id')->all());
        foreach ($areas as $area) {
            if (in_array($area->id, $with, true)) {
                return $area;
            }
        }

        return null;
    }

    /**
     * The readers that can ask at a moment located at some areas.
     *
     * @param  list<int>  $areaKeys  The areas' row keys.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     * @return Builder<Hardware>
     */
    private static function readersAt(array $areaKeys, \DateTimeImmutable $at): Builder
    {
        $moment = $at->format(IntegrationKey::MOMENT_FORMAT);

        return Hardware::query()
            ->whereIn('area_id', $areaKeys)
            ->whereNull('retired_at')
            ->whereIn('type', self::readingTypes())
            ->whereIn('id', static fn (QueryBuilder $keys): QueryBuilder => $keys->select('hardware_id')->from((new IntegrationKey)->getTable())
                ->whereNotNull('hardware_id')
                ->whereNull('revoked_at')
                ->where(static fn (QueryBuilder $end): QueryBuilder => $end->whereNull('expires_at')->orWhere('expires_at', '>', $moment)));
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
            if (in_array(Permission::AccessAccessCheck, $type->permissions(), true)) {
                $types[] = $type->value;
            }
        }

        return $types;
    }
}
