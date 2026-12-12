<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\ChangeIntegrationKeyRequest;
use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a key's name, or how often it is expected to call (docs/design.md INT-14): a key expected to
 * call that goes quiet is announced, and announced again when it is heard from. Its permissions are not
 * changed. A revoked key is history and is not changed: it is answered as not found.
 *
 * A key gone quiet is also a task of the gone quiet list until it calls again, is no longer expected
 * to call, or ends.
 */
final readonly class ChangeIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Changes the key.
     * @param  KeyResources  $resources  The key's answer.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeIntegrationKeyRequest  $request  What changes.
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     * @return IntegrationKey|Refusal A refusal with code `notFound` for a revoked key.
     */
    public function __invoke(ChangeIntegrationKeyRequest $request, IntegrationKeyRecord $integrationKeyId): IntegrationKey|Refusal
    {
        $key = $this->keys->change($integrationKeyId, $request->name(), $request->changesExpectation(), $request->heartbeatIntervalSeconds());
        if ($key instanceof Refusal) {
            return $key;
        }

        return $this->resources->one($key, Caller::of($request));
    }
}
