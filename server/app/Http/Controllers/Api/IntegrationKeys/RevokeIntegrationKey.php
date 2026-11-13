<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;

/**
 * Revoke an integration key (docs/design.md API-22, SEC-29): it stops working at once, in one step, and
 * its record stays, marked as revoked. Revoking it announces `integrationKey.revoked`, naming the key's
 * maker; revoking a key already revoked, or revoked by another call meanwhile, changes nothing and
 * announces nothing.
 */
final readonly class RevokeIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Revokes the key.
     */
    public function __construct(private IntegrationKeyService $keys) {}

    /**
     * Revoke it.
     *
     * @param  IntegrationKey  $integrationKeyId  The key the path named.
     */
    public function __invoke(IntegrationKey $integrationKeyId): null
    {
        $this->keys->revoke($integrationKeyId);

        return null;
    }
}
