<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

/**
 * How much of a cell, an extra tick or a row a list of permissions gives (docs/design.md PRM-1): every
 * permission under it, some of them, or none. A cell or a tick is drawn ticked, half-ticked or clear by it.
 */
enum GrantCoverage: string
{
    case All = 'all';
    case Some = 'some';
    case None = 'none';

    /**
     * How much of a set is given, from how many of it are given and how many it holds; a set of none is None.
     *
     * @param  int  $given  How many of the set are given.
     * @param  int  $of  How many the set holds.
     */
    public static function of(int $given, int $of): self
    {
        return match (true) {
            $of > 0 && $given >= $of => self::All,
            $given > 0 => self::Some,
            default => self::None,
        };
    }
}
