<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Clear the networks an integration key may be used from (docs/design.md API-22, SEC-60): from its next
 * call it is used from anywhere, as a key with none set is. It changes where a credential works, so it
 * asks a recent reauthentication, as revoking does. A key with none set is answered as it is. A revoked
 * key is history and is not changed, and nor is a hardware's key, which is changed on its hardware: each
 * is answered as not found. The key is answered with its new tag.
 */
final readonly class ClearIntegrationKeyAllowedNetworks
{
    /**
     * @param  IntegrationKeyService  $keys  Clears the networks.
     * @param  KeyAnswers  $answers  The key's answer.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyAnswers $answers,
    ) {}

    /**
     * Clear them.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     * @return IntegrationKey|Refusal A refusal with code `notFound` for a revoked key or a hardware's key.
     */
    public function __invoke(Request $request, IntegrationKeyRecord $integrationKeyId): IntegrationKey|Refusal
    {
        $key = $this->keys->setAllowedNetworks($integrationKeyId, null);

        return $key instanceof Refusal ? $key : $this->answers->one($key, Caller::of($request));
    }
}
