<?php

declare(strict_types=1);

namespace App\Enums\Permissions;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;

/**
 * Where a permission sits in its area, as a row of the catalogue says it (docs/design.md PRM-2): at a
 * level, apart from the levels, or at none, which is a permission reached only through a relationship
 * to the record (PRM-15).
 */
enum CatalogueLevel: string
{
    /** Held by a role at view or above in its area. */
    case View = 'view';

    /** Held by a role at work or above in its area. */
    case Work = 'work';

    /** Held by a role at manage in its area. */
    case Manage = 'manage';

    /** Stands apart from the levels: held only by a role that carries it by name. */
    case Apart = 'apart';

    /** Held by no role: reached only through a relationship to the record. */
    case None = 'none';

    /**
     * Where a permission sits.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function of(Permission $permission): self
    {
        return match ($permission->level()) {
            null => self::Apart,
            Level::None => self::None,
            Level::View => self::View,
            Level::Work => self::Work,
            Level::Manage => self::Manage,
        };
    }
}
