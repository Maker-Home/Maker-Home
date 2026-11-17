<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\Areas\Area;
use App\Services\Access\AccessDecision;

/**
 * What the access part reads of where its readers are (docs/design.md D122, D285, EVT-34): whether an
 * area's door is an outside door, the way into the outermost area that has a reader that can ask. It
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
    public function isOutsideDoor(Area $area, \DateTimeImmutable $at): bool;
}
