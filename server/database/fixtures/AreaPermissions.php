<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Support\Permissions\GrantedPermissions;

/**
 * The permissions a fixture's role is given, by area: every one a role can hold there, or those that only view.
 */
final class AreaPermissions
{
    /**
     * Every permission a role can hold in some areas, in the catalogue's order.
     *
     * @param  Area  ...$areas  The areas.
     * @return list<Permission>
     */
    public static function every(Area ...$areas): array
    {
        return array_values(array_filter(GrantedPermissions::listGrantableToRoles(), static fn (Permission $permission): bool => in_array($permission->area(), $areas, true)
            && ! in_array($permission, [Permission::SystemGlobalAdmin, Permission::SystemCallerAddressState, Permission::SystemSignInPass], true)));
    }

    /**
     * The permissions a role can hold in some areas that only view, in the catalogue's order.
     *
     * @param  Area  ...$areas  The areas.
     * @return list<Permission>
     */
    public static function viewing(Area ...$areas): array
    {
        return array_values(array_filter(self::every(...$areas), static fn (Permission $permission): bool => $permission->action() === 'view'));
    }
}
