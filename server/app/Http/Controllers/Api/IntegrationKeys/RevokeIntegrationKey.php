<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Revoke an integration key (docs/design.md API-22, SEC-29): it stops working at once, in one step, and
 * its record stays, marked as revoked. Revoking it announces `integrationKey.revoked`, naming the key's
 * maker; revoking a key already revoked, or revoked by another call meanwhile, changes nothing and
 * announces nothing. The key is answered as its read now gives it, with its new tag (API-26).
 */
final readonly class RevokeIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Revokes the key.
     * @param  KeyResources  $resources  Reads what the answer says.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyResources $resources,
    ) {}

    /**
     * Revoke it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     */
    public function __invoke(Request $request, IntegrationKeyRecord $integrationKeyId): IntegrationKey
    {
        $this->keys->revoke($integrationKeyId);

        return $this->resources->one($integrationKeyId->refresh(), Caller::of($request));
    }
}
