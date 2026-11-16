<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * How much of an area a role may do (docs/design.md PRM-2). Each level includes the ones below it. A permission that stands apart from the levels has none.
 */
enum Level: string
{
    /** Nothing of the area. */
    case None = 'none';

    /** See it (PRM-2). */
    case View = 'view';

    /** Do the everyday job, and see it (PRM-2). */
    case Edit = 'edit';

    /** Change how it runs and take the sensitive actions, and do the everyday job (PRM-2). */
    case Manage = 'manage';

    /**
     * Whether this level includes another: each level includes the ones below it.
     *
     * @param  Level  $other  The level asked about.
     */
    public function includes(Level $other): bool
    {
        $order = array_flip(array_map(static fn (Level $level): string => $level->value, self::cases()));

        return $order[$this->value] >= $order[$other->value];
    }
}
