<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Permission;
use App\Support\PublicId;

/**
 * What a key holds until the integration keys part binds its own: nothing, so a key alone is refused
 * every operation that is not public.
 */
final readonly class NoKeyPermissions implements KeyPermissions
{
    /**
     * Nothing.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    #[\Override]
    public function heldBy(PublicId $integrationKeyId): array
    {
        return [];
    }

    /**
     * Nothing, for every record.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     */
    #[\Override]
    public function holdingOf(PublicId $integrationKeyId): KeyHolding
    {
        return KeyHolding::everyRecord([]);
    }
}
