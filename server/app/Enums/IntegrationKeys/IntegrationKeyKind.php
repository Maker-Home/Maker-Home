<?php

declare(strict_types=1);

namespace App\Enums\IntegrationKeys;

use App\Enums\Catalogue\Permission;

/**
 * What an integration key is for (docs/design.md API-17, API-22, PRM-12, D38), worked out whenever it is
 * asked, and never chosen or stored apart: from the hardware it was made for, where it was made for one,
 * and otherwise from what it was given.
 *
 * A frontend's key holds stating the address of the person it calls for, alone or with the mark of a
 * first-party frontend, passing on what a person typed (`system.signIn.pass`, API-13); every other key is
 * general. The mark fits a frontend's key and nothing else: beside any other permission, or without the
 * address, it fits no kind. The card system's key has a fixed shape of its own (ACC-21) and works
 * only from the building's own network (SEC-60, D115). It comes with the access part, as a case of this
 * enum: this is the one place a kind is added, and {@see self::of()} the one place a key's kind is told
 * from its permissions. A reader's key is a hardware's key, made only by setting the hardware up.
 */
enum IntegrationKeyKind: string
{
    /** A key for a program, holding the permissions it was given. */
    case General = 'general';

    /**
     * A frontend's key: it holds `system.callerAddress.state`, alone or with `system.signIn.pass`, and
     * nothing else (API-17, API-13).
     */
    case Frontend = 'frontend';

    /**
     * A piece of hardware's key: made by the system when the hardware hands in a set-up code, and holding
     * its kind's permissions and no other, whatever it was given (D38, R586). A key is hardware's by the
     * hardware it was made for, and not by its permissions.
     */
    case Hardware = 'hardware';

    /**
     * The kind of a key given these permissions, or null when they fit no kind: the permission a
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
     * Whether permissions that fit a kind hold the mark of a first-party frontend, which only a
     * frontend's key can: such a key names the one client it serves, and no other key names one.
     *
     * @param  list<Permission>  $permissions  What the key is given, each once.
     */
    public static function marked(array $permissions): bool
    {
        return in_array(Permission::SystemSignInPass, $permissions, true);
    }
}
