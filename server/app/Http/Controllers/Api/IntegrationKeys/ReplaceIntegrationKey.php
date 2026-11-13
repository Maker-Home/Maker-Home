<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\MadeIntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyHealth;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Replace an integration key (docs/design.md API-22, PRM-12), behind a fresh proof each time: the key
 * gets a new value in one step, the old value stops working at once, and the new one is shown this once.
 * Its id, short id, name and permissions stay. A revoked key is history and is not given a new value:
 * it is answered as not found.
 */
final readonly class ReplaceIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Replaces the key.
     * @param  KeyHealth  $health  Its health, for the answer.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
    ) {}

    /**
     * Replace it.
     *
     * @param  IntegrationKey  $integrationKeyId  The key the path named.
     * @return MadeIntegrationKey|Refusal A refusal with code `notFound` for a revoked key.
     */
    public function __invoke(IntegrationKey $integrationKeyId): MadeIntegrationKey|Refusal
    {
        if ($integrationKeyId->revoked_at !== null) {
            return StandardRefusals::notFound();
        }
        $made = $this->keys->replace($integrationKeyId);

        return MadeIntegrationKey::of($made, $this->health->ofOne($made->key));
    }
}
