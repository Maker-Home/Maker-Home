<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * What a list of permissions held by a role, a certification or a key gives (docs/design.md PRM-1, PRM-3): the
 * one place the global admin permission is turned into what it gives. A holder gives each permission it holds
 * that a role may hold; a mine key or a permission built in alone is given by its relationships or by good
 * standing, never by a holder, so it is given by none. A holder of the global admin permission gives every
 * permission a role can hold, whatever else it holds and whatever the catalogue adds later (D295): nothing is
 * listed for it, so nothing can be left out of it. Every reader of what a role or a person holds reads it here:
 * the permission function, who holds a permission, what a person may do, and what a key's maker may give it. It
 * lifts no limit that is not a permission: a holding's limit, the second factor a role's powers need, a
 * reauthentication, and the code's own refusals on one's own record all stay as they are.
 */
final class GrantedPermissions
{
    /**
     * The permissions a holder of these gives, in the catalogue's order: every permission a role can hold where
     * it holds the global admin permission.
     *
     * @param  list<Permission>  $held  What it holds.
     * @return list<Permission>
     */
    public static function listGrantedBy(array $held): array
    {
        if (in_array(Permission::SystemGlobalAdmin, $held, true)) {
            return self::listGrantableToRoles();
        }

        return array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->isGrantable() && in_array($permission, $held, true)));
    }

    /**
     * Every permission a role can hold, in the catalogue's order: each every-record key that is not built in alone.
     *
     * @return list<Permission>
     */
    public static function listGrantableToRoles(): array
    {
        return array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->isGrantable()));
    }
}
