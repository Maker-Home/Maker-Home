<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\CatalogueLevel;

/**
 * What a role's levels and its permissions apart give (docs/design.md PRM-2, PRM-3, PRM-4): the one
 * place a level is turned into the permission keys it includes.
 *
 * A level includes every permission of its area at that level or below it (view, then edit, then
 * manage). The level none includes nothing, and a permission the catalogue puts at none is given by no
 * role: it is reached only through a relationship to the record (PRM-15). A permission that stands apart
 * is given only by a role that carries it by name, whatever the role's levels. Where each permission
 * sits is the catalogue enum's own fact, so this decides nothing the catalogue does not say.
 *
 * A role that carries the global admin permission gives every permission a role can give: every level
 * in every area and every permission that stands apart, whatever its stored levels and whatever the
 * catalogue adds later (D295). A permission that only a relationship to the record reaches is not among
 * them, since no role gives it: all is everything a role can give. Nothing is listed for it, so nothing
 * can be left out of it, and it cannot be narrowed while it carries that permission. Every reader of
 * what a role or a person holds reads it here: the permission function, who holds a permission, what a
 * person may do, and what a key's maker may give it. It lifts no limit that is not a permission: a
 * holding's limit, an age line, the second factor a role's powers need, a reauthentication, and the rule
 * that nobody changes their own roles all stay as they are.
 */
final class LevelPermissions
{
    /**
     * The permissions a level in an area includes, in the catalogue's order.
     *
     * @param  Area  $area  The area.
     * @param  Level  $level  The role's level there.
     * @return list<Permission>
     */
    public static function includedBy(Area $area, Level $level): array
    {
        if ($level === Level::None) {
            return [];
        }
        $included = [];
        foreach (Permission::cases() as $permission) {
            $at = $permission->level();
            if ($permission->area() === $area && $at !== null && $at !== Level::None && $level->includes($at)) {
                $included[] = $permission;
            }
        }

        return $included;
    }

    /**
     * Whether a permission stands apart from the levels, so that a role carries it only by name.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function standsApart(Permission $permission): bool
    {
        return CatalogueLevel::of($permission) === CatalogueLevel::Apart;
    }

    /**
     * The permissions a role with these levels and these permissions apart gives, in the catalogue's
     * order: every permission a role can give where it carries the global admin permission.
     *
     * @param  AreaLevels  $levels  The role's levels.
     * @param  list<Permission>  $apart  The permissions apart it carries.
     * @return list<Permission>
     */
    public static function givenBy(AreaLevels $levels, array $apart): array
    {
        if (in_array(Permission::SystemGlobalAdmin, $apart, true)) {
            return self::givenByAnyRole();
        }
        $byLevel = [];
        foreach (Area::cases() as $area) {
            $byLevel = [...$byLevel, ...self::includedBy($area, $levels->of($area))];
        }

        return array_values(array_filter(
            Permission::cases(),
            static fn (Permission $permission): bool => in_array($permission, $byLevel, true)
                || (self::standsApart($permission) && in_array($permission, $apart, true)),
        ));
    }

    /**
     * Every permission a role can give, in the catalogue's order: each at a level, and each that stands
     * apart. A permission the catalogue puts at none is reached only through a relationship to the
     * record, so no role gives it, the global admin permission's role included.
     *
     * @return list<Permission>
     */
    public static function givenByAnyRole(): array
    {
        return array_values(array_filter(
            Permission::cases(),
            static fn (Permission $permission): bool => CatalogueLevel::of($permission) !== CatalogueLevel::None,
        ));
    }
}
