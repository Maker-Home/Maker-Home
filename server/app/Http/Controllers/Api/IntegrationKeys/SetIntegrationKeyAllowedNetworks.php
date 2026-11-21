<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\SetIntegrationKeyAllowedNetworksRequest;
use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set the networks an integration key may be used from (docs/design.md API-22, SEC-60): the building's
 * network, ranges of its own, or both, replacing what was set. From its next call the key is refused with
 * `addressNotAllowed` from anywhere else. It changes where a credential works, so it asks a recent
 * reauthentication, as revoking does. It limits nothing the key may do. Replacing the key keeps its
 * networks. A revoked key is history and is not changed, and nor is a hardware's key, which is changed on
 * its hardware: each is answered as not found. The key is answered with its new tag.
 */
final readonly class SetIntegrationKeyAllowedNetworks
{
    /**
     * @param  IntegrationKeyService  $keys  Sets the networks.
     * @param  KeyAnswers  $answers  The key's answer.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyAnswers $answers,
    ) {}

    /**
     * Set them.
     *
     * @param  SetIntegrationKeyAllowedNetworksRequest  $request  The networks.
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     * @return IntegrationKey|Refusal A refusal with code `notFound` for a revoked key or a hardware's key.
     */
    public function __invoke(SetIntegrationKeyAllowedNetworksRequest $request, IntegrationKeyRecord $integrationKeyId): IntegrationKey|Refusal
    {
        $key = $this->keys->setAllowedNetworks($integrationKeyId, $request->allowedNetworks());

        return $key instanceof Refusal ? $key : $this->answers->one($key, Caller::of($request));
    }
}
