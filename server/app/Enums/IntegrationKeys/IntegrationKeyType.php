<?php

declare(strict_types=1);

namespace App\Enums\IntegrationKeys;

use App\Enums\Catalogue\Permission;

/**
 * What an integration key is for (docs/design.md API-17, API-22, PRM-12), worked out from what it was
 * given whenever it is asked, and never chosen or stored apart.
 *
 * A frontend's key holds stating the address of the person it calls for, alone or with the mark of a
 * first-party frontend, passing on what a person typed (`system.signIn.pass`, API-13); every other key is
 * general, a device's key among them, which is a general key given its hardware type's preset. The mark
 * fits a frontend's key and nothing else: beside any other permission, or without the address, it fits no
 * type. This is the one place a type is added, and {@see self::of()} the one place a key's type is told
 * from its permissions.
 */
enum IntegrationKeyType: string
{
    /** A key for a program, holding the permissions it was given. */
    case General = 'general';

    /**
     * A frontend's key: it holds `system.callerAddress.state`, alone or with `system.signIn.pass`, and
     * nothing else (API-17, API-13).
     */
    case Frontend = 'frontend';

    /**
     * The type of a key given these permissions, or null when they fit no type: the permission a
     * frontend's key holds is held alone or with the mark, and the mark is held only beside it.
     *
     * @param  list<Permission>  $permissions  What the key is given, each once.
     */
    public static function of(array $permissions): ?self
    {
        $states = in_array(Permission::SystemCallerAddressState, $permissions, true);
        $marked = in_array(Permission::SystemSignInPass, $permissions, true);
        if (! $states) {
            return $marked ? null : self::General;
        }

        return count($permissions) === ($marked ? 2 : 1) ? self::Frontend : null;
    }

    /**
     * Whether a permission belongs to the fixed shape of a type of key and to no general key: given alone,
     * it makes a key that is not general ({@see self::of()}), as stating the caller's address and the mark of
     * a first-party frontend do.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function ownToAFixedShape(Permission $permission): bool
    {
        return self::of([$permission]) !== self::General;
    }

    /**
     * Whether permissions that fit a type hold the mark of a first-party frontend, which only a
     * frontend's key can: such a key names the one client it serves, and no other key names one.
     *
     * @param  list<Permission>  $permissions  What the key is given, each once.
     */
    public static function marked(array $permissions): bool
    {
        return in_array(Permission::SystemSignInPass, $permissions, true);
    }
}
