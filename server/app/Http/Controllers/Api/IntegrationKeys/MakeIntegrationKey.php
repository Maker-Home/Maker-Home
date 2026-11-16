<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Http\Resources\IntegrationKeys\MadeIntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make an integration key (docs/design.md API-22, API-17, PRM-12, PRM-14, D127), behind a reauthentication
 * each time. The answer carries the key, this once and never again; making it announces
 * `integrationKey.created`, which says whether it reads personal data, so the board can be told.
 *
 * What the maker may give it ({@see KeyGrantRules}): never a permission for a person only, never one the
 * maker does not hold, and a key that reads personal data only from a holder of the permission
 * to export it, with an end. A frontend's key is made here, given `system.callerAddress.state` alone or
 * with the mark of a first-party frontend, `system.signIn.pass` (API-13); a key with the mark names the
 * registered client it serves in `clientId`, which no other key names, and giving the mark to a
 * frontend is making it a new key and revoking the old, since a key's permissions and its client never
 * change. Making a key is for a person only, so the permission function refuses it to a key alone.
 */
final readonly class MakeIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Makes the key.
     * @param  KeyGrantRules  $rules  What the maker may give it.
     * @param  KeyAnswers  $answers  The key's answer.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyGrantRules $rules,
        private KeyAnswers $answers,
    ) {}

    /**
     * Make it.
     *
     * @param  MakeIntegrationKeyRequest  $request  Its name, permissions, end, expectation and client.
     * @return MadeIntegrationKey|Refusal A refusal with code `malformed`, `personOnlyPermission`,
     *                                    `permissionNotHeld`, `exportPermissionNeeded`, `endDateNeeded` or
     *                                    `unknownReference` (a client that is not registered).
     *
     * @throws \LogicException When the permission function let a caller with no person through, which a
     *                         permission for a person only never does.
     */
    public function __invoke(MakeIntegrationKeyRequest $request): MadeIntegrationKey|Refusal
    {
        $maker = Caller::of($request);
        if ($maker->personId === null) {
            throw new \LogicException('system.integrationKey.manage is for a person only: the permission step refuses it to a key alone.');
        }
        $permissions = $request->permissions();
        $expiresAt = $request->expiresAt();
        $type = $this->rules->typeOf($maker, $permissions, $expiresAt);
        if ($type instanceof Refusal) {
            return $type;
        }
        $clientId = $request->clientId();
        $client = $this->rules->clientFor($permissions, $clientId);
        if ($client instanceof Refusal) {
            return $client;
        }
        $made = $this->keys->make($request->name(), $permissions, $expiresAt, $request->heartbeatIntervalSeconds(), $maker->personId, $clientId);

        return MadeIntegrationKey::of($made, $this->answers->one($made->key, $maker));
    }
}
