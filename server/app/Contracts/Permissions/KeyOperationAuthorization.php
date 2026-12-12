<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Support\PublicId;

/**
 * Whether each of many integration keys, calling alone, may use an operation that requires a permission
 * (docs/design.md PRM-11, PRM-12), answered by the permission function exactly as it answers one key's
 * call, and read for them all at once: what the keys hold in a fixed number of statements however many
 * there are. For a list that says of each of its rows whether the key that made it still may act, so that
 * what one call costs does not grow with the keys.
 */
interface KeyOperationAuthorization
{
    /**
     * The keys that may.
     *
     * @param  list<PublicId>  $integrationKeyIds  The keys' ids.
     * @param  Permission  $permission  What the operation requires.
     * @return list<string> The ids of the keys that may.
     */
    public function listAuthorizedKeys(array $integrationKeyIds, Permission $permission): array;
}
