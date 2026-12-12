<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\Areas\Area;
use App\Services\Access\AccessDecision;

/**
 * What the access part reads of where its readers are (docs/design.md D122, D285, EVT-34): whether an
 * area's door is an outside door, the way into the outermost area that has a reader that can ask, and
 * which of the areas around a place is the nearest a person can badge into. It
 * answers a fact as it stands and decides nothing: whether a pass waits there is {@see AccessDecision}'s
 * alone, which asks it only where a registration sets its outside doors to wait. It writes nothing.
 */
interface AccessDoors
{
    /**
     * Whether a reader located at an area is at an outside door at a moment: no area above it has a
     * reader that can ask then.
     *
     * @param  Area  $area  The area the reader is located at.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     */
    public function isExteriorDoor(Area $area, \DateTimeImmutable $at): bool;

    /**
     * The nearest of some areas, the first first, at which a reader that can ask is located at a moment,
     * in one statement: the area a person can badge into nearest a place (AGE-5).
     *
     * @param  list<Area>  $areas  The areas, the nearest first, as a chain holds them.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     * @return ?Area Null where none has one.
     */
    public function findNearestWithReader(array $areas, \DateTimeImmutable $at): ?Area;
}
