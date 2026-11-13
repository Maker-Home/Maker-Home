<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\ChangeIntegrationKeyRequest;
use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyHealth;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change a key's name, or how often it is expected to call (docs/design.md INT-14): a key expected to
 * call that goes quiet is announced, and announced again when it is heard from. Its permissions are not
 * changed. A revoked key is history and is not changed: it is answered as not found.
 */
final readonly class ChangeIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Changes the key.
     * @param  KeyHealth  $health  Its health, for the answer.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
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
        if ($integrationKeyId->revoked_at !== null) {
            return StandardRefusals::notFound();
        }
        $key = $this->keys->change($integrationKeyId, $request->name(), $request->changesExpectation(), $request->expectedEverySeconds());

        return IntegrationKey::of($key, $this->health->ofOne($key));
    }
}
