<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Http\Resources\IntegrationKeys\MadeIntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Replace an integration key (docs/design.md API-22, PRM-12, R71), behind a standing reauthentication: the
 * key gets a new value in one step, the old value stops working at once, and the new one is shown this
 * once, as text and as a QR code. Its id, short id, name, permissions, networks and the hardware it is
 * tied to stay; the replacer becomes its maker, which is how another admin takes a key over, and how a
 * device is set up again; the replacement announces `integrationKey.replaced`.
 *
 * Whoever replaces a key is shown a credential, so the replacer is held to the rules of making it
 * ({@see KeyGrantRules}), with the key's own permissions and end: never a key that holds more than the
 * replacer holds, and one that reads personal data only by a holder of the permission to export it. A
 * key that can no longer be used, revoked or past its end, is history and is not given a new value: its
 * end is not changed (R131), so a new value would never work. It is answered as not found.
 */
final readonly class ReplaceIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Replaces the key.
     * @param  KeyGrantRules  $rules  What the replacer may hold.
     * @param  KeyAnswers  $answers  The key's answer.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyGrantRules $rules,
        private KeyAnswers $answers,
    ) {}

    /**
     * Replace it.
     *
     * @param  Request  $request  The call, which carries the caller: a person, since replacing a key is
     *                            closed to a personal token and a key alone (PRM-14).
     * @param  IntegrationKey  $integrationKeyId  The key the path named.
     * @return MadeIntegrationKey|Refusal A refusal with code `notFound` for a revoked or ended key, or
     *                                    `permissionNotHeld`, `exportPermissionNeeded` or
     *                                    `endDateNeeded` when the replacer could not have made it.
     *
     * @throws \LogicException When a caller with no person came through, which the closure on making a
     *                         token or a key never lets through (PRM-14).
     */
    public function __invoke(Request $request, IntegrationKey $integrationKeyId): MadeIntegrationKey|Refusal
    {
        $replacer = Caller::of($request);
        if ($replacer->personId === null) {
            throw new \LogicException('Replacing a key is closed to a key alone: the closure refuses it before this runs.');
        }
        if ($this->keys->standingOf($integrationKeyId)->state !== IntegrationKeyState::Working) {
            return StandardRefusals::notFound();
        }
        $allowed = $this->rules->typeOf($replacer, $integrationKeyId->givenPermissions(), $integrationKeyId->expires_at?->toDateTimeImmutable());
        if ($allowed instanceof Refusal) {
            return $allowed;
        }
        $made = $this->keys->replace($integrationKeyId, $replacer->personId);
        if ($made instanceof Refusal) {
            return $made;
        }

        return $this->answers->made($made, $replacer);
    }
}
