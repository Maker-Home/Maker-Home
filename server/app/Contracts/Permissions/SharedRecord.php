<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * A record of one person's own that they may share, to be read and not changed, with everyone who holds
 * a permission (docs/design.md REP-3, SEC-10): a saved view, shared with everyone who may open its list.
 * The permission function gives it, by the relationship `own`, to its maker alone. A caller who is not
 * its maker but holds the permission it is shared with for every record is refused the missing
 * permission, since the record is no secret to them; anyone else is answered as for a record that does not exist.
 */
interface SharedRecord
{
    /**
     * The permission whose holders it is shared with; null where its maker has not shared it.
     */
    public function sharedPermission(): ?Permission;
}
