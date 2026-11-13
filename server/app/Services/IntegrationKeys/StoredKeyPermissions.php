<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Permission;
use App\Support\PublicId;

/**
 * What a key was given (docs/design.md PRM-12, API-17), read from its record for the permission function:
 * what it was given while it is live, and nothing once it is revoked or past its end. A frontend's key
 * holds `system.callerAddress.state` alone, so it is the one key whose stated address is believed
 * (SEC-54).
 */
final readonly class StoredKeyPermissions implements KeyPermissions
{
    /**
     * @param  IntegrationKeyService  $keys  The keys.
     */
    public function __construct(private IntegrationKeyService $keys) {}

    /**
     * What a live key was given.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    #[\Override]
    public function heldBy(PublicId $integrationKeyId): array
    {
        return $this->keys->heldBy($integrationKeyId);
    }
}
