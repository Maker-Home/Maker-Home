<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessDoors;
use App\Models\Areas\Area;

/**
 * Doors for a unit test of the decider: an area is at an outside door where the test said so, and each
 * area asked about is kept.
 */
final class ScriptedAccessDoors implements AccessDoors
{
    /** @var list<int> The areas at an outside door, by row key. */
    public array $outside = [];

    /** @var list<int> Each area asked about, by row key, in order. */
    public array $asked = [];

    /**
     * Whether an area is at an outside door: what the test said, whenever.
     *
     * @param  Area  $area  The area.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function isOutsideDoor(Area $area, \DateTimeImmutable $at): bool
    {
        $this->asked[] = $area->id;

        return in_array($area->id, $this->outside, true);
    }
}
