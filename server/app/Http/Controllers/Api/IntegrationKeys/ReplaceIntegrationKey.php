<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\MadeIntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\IntegrationKeys\KeyHealth;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Replace an integration key (docs/design.md API-22, PRM-12, R71), behind a fresh proof each time: the
 * key gets a new value in one step, the old value stops working at once, and the new one is shown this
 * once. Its id, short id, name and permissions stay; the replacer becomes its maker, which is how
 * another admin takes a key over, and the replacement announces `integrationKey.replaced`.
 *
 * Whoever replaces a key is shown a credential, so the replacer is held to the rules of making it
 * ({@see KeyGrantRules}), with the key's own permissions and end: never a key that holds more than the
 * replacer holds, and one that reads personal data only by a holder of the permission to export it. A
 * revoked key is history and is not given a new value: it is answered as not found.
 */
final readonly class ReplaceIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Replaces the key.
     * @param  KeyGrantRules  $rules  What the replacer may hold.
     * @param  KeyHealth  $health  Its health, for the answer.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyGrantRules $rules,
        private KeyHealth $health,
    ) {}

    /**
     * Replace it.
     *
     * @param  Request  $request  The call, which carries the caller: a person, since replacing a key is
     *                            for a person only.
     * @param  IntegrationKey  $integrationKeyId  The key the path named.
     * @return MadeIntegrationKey|Refusal A refusal with code `notFound` for a revoked key, or
     *                                    `personOnlyPermission`, `permissionNotHeld`,
     *                                    `exportPermissionNeeded` or `endDateNeeded` when the replacer
     *                                    could not have made it.
     *
     * @throws \LogicException When the permission function let a caller with no person through, which a
     *                         permission for a person only never does.
     */
    public function __invoke(Request $request, IntegrationKey $integrationKeyId): MadeIntegrationKey|Refusal
    {
        $replacer = Caller::of($request);
        if ($replacer->personId === null) {
            throw new \LogicException('system.integrationKey.manage is for a person only: the permission step refuses it to a key alone.');
        }
        if ($integrationKeyId->revoked_at !== null) {
            return StandardRefusals::notFound();
        }
        $allowed = $this->rules->kindOf($replacer, $integrationKeyId->givenPermissions(), $integrationKeyId->ends_at?->toDateTimeImmutable());
        if ($allowed instanceof Refusal) {
            return $allowed;
        }
        $made = $this->keys->replace($integrationKeyId, $replacer->personId);
        if ($made instanceof Refusal) {
            return $made;
        }

        return MadeIntegrationKey::of($made, $this->health->ofOne($made->key), $this->keys->standingOf($made->key));
    }
}
