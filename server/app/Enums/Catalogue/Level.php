<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * How much of an area a role may do (docs/design.md PRM-2): the schema `level`. Each level
 * includes the ones below it. A permission that stands apart from the levels has none.
 */
enum Level: string
{
    case None = 'none';
    case View = 'view';
    case Work = 'work';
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
