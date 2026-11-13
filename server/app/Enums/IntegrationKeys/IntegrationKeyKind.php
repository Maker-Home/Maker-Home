<?php

declare(strict_types=1);

namespace App\Enums\IntegrationKeys;

use App\Enums\Catalogue\Permission;

/**
 * What an integration key is for (docs/design.md API-17, API-22, PRM-12), worked out from what it was
 * given whenever it is asked, and never chosen or stored apart from that.
 *
 * A frontend's key holds exactly one permission, stating the address of the person it calls for; every
 * other key is general. A reader's key and the card system's key have fixed shapes of their own (ACC-21,
 * ACC-24) and work only from the building's own network (SEC-60, D115). They come with the access part,
 * as cases of this enum: this is the one place a kind is added, and {@see self::of()} the one place a
 * key's kind is told.
 */
enum IntegrationKeyKind: string
{
    /** A key for a program, holding the permissions it was given. */
    case General = 'general';

    /** A frontend's key: it holds `system.callerAddress.state` and nothing else (API-17). */
    case Frontend = 'frontend';

    /**
     * The kind of a key given these permissions, or null when they fit no kind: the permission a
     * frontend's key holds is never held beside another.
     *
     * @param  list<Permission>  $permissions  What the key is given, each once.
     */
    public static function of(array $permissions): ?self
    {
        if (! in_array(Permission::SystemCallerAddressState, $permissions, true)) {
            return self::General;
        }

        return $permissions === [Permission::SystemCallerAddressState] ? self::Frontend : null;
    }
}
