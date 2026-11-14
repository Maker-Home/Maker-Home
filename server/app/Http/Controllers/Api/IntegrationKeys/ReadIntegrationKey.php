<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyHealth;

/**
 * Read one integration key (docs/design.md API-22, INT-14, PRM-8), revoked or not, with its health and
 * where it stands.
 */
final readonly class ReadIntegrationKey
{
    /**
     * @param  KeyHealth  $health  When it last called and whether it is quiet.
     * @param  IntegrationKeyService  $keys  Where it stands, and who its maker is now, where they were merged.
     */
    public function __construct(
        private KeyHealth $health,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The key.
     *
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     */
    public function __invoke(IntegrationKeyRecord $integrationKeyId): IntegrationKey
    {
        return IntegrationKey::of($integrationKeyId, $this->health->ofOne($integrationKeyId), $this->keys->standingOf($integrationKeyId), $this->keys->keptMakers([$integrationKeyId]));
    }
}
