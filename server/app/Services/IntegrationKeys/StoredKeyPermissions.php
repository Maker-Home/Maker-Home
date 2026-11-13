<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Permission;
use App\Support\PublicId;

/**
 * What a key holds (docs/design.md PRM-12, API-17, R71), read for the permission function: nothing once
 * it is revoked or past its end; while it is live, a general key holds what it was given that its
 * maker's roles still give, and nothing while its maker is suspended, and a key of fixed shape holds its
 * shape ({@see IntegrationKeyService::heldBy()}). A frontend's key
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
     * What a key holds now.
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
