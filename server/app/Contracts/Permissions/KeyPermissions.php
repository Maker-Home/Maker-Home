<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Support\PublicId;

/**
 * The permissions an integration key was given from the catalogue (docs/design.md PRM-12, API-22): the
 * key's own facts, which the permission function reads when a key calls alone. It decides nothing: the
 * permission function says what they allow, a key given the global admin permission holding every
 * permission a role can give (PRM-3).
 */
interface KeyPermissions
{
    /**
     * What a live key was given.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    public function heldBy(PublicId $integrationKeyId): array;
}
