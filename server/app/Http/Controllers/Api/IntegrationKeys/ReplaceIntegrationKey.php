<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Http\Requests\IntegrationKeys\ReplaceIntegrationKeyRequest;
use App\Http\Resources\IntegrationKeys\KeySend;
use App\Http\Resources\IntegrationKeys\MadeIntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Hardware\HardwareKeySend;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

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
 *
 * A key tied to a piece whose type says its key is sent is given `sendTo`, the piece's address on the
 * building's network, which asks the permission to manage that piece, as making its key does: whether the
 * key may be sent there is asked, then the piece whether it will take one, before it is replaced, and the new key is
 * sent there, and the answer says whether the piece took it (HW-4, {@see HardwareKeySend}).
 */
final readonly class ReplaceIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Replaces the key.
     * @param  KeyGrantRules  $rules  What the replacer may hold.
     * @param  KeyAnswers  $answers  The key's answer.
     * @param  HardwareService  $hardware  Finds the piece of hardware the key is tied to.
     * @param  HardwareKeySend  $send  Sends the new key to a piece whose type says its key is sent.
     * @param  PermissionAnswer  $permissions  Whether the replacer may manage the piece a key is sent to.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyGrantRules $rules,
        private KeyAnswers $answers,
        private HardwareService $hardware,
        private HardwareKeySend $send,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Replace it.
     *
     * @param  ReplaceIntegrationKeyRequest  $request  The call, which carries the caller: a person, since
     *                                                 replacing a key is closed to a personal token and a key
     *                                                 alone (PRM-14); and the address to send it to.
     * @param  IntegrationKey  $integrationKeyId  The key the path named.
     * @return MadeIntegrationKey|Refusal A refusal with code `notFound` for a revoked or ended key, or
     *                                    `permissionNotHeld`, `exportPermissionNeeded` or
     *                                    `endDateNeeded` when the replacer could not have made it, or
     *                                    `malformed` for a key that cannot be sent where it was asked to be.
     *
     * @throws \LogicException When a caller with no person came through, which the closure on making a
     *                         token or a key never lets through (PRM-14).
     */
    public function __invoke(ReplaceIntegrationKeyRequest $request, IntegrationKey $integrationKeyId): MadeIntegrationKey|Refusal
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
        $sendTo = $request->sendTo();
        $hardware = $sendTo === null ? null : $this->hardware->ofKey($integrationKeyId);
        if ($sendTo !== null) {
            $sendable = match (true) {
                $hardware === null => StandardRefusals::malformed([HardwareKeySend::FIELD => 'A key tied to no hardware is not sent.'], 'sendTo is taken only for a key tied to hardware (HW-4).'),
                // Sending asks what making the piece's key asks: the permission to manage that piece (HW-4).
                ($manages = $this->permissions->forRecord($replacer, Permission::AccessHardwareEdit, $hardware)) instanceof Refusal => $manages,
                default => $this->send->check($hardware, $sendTo),
            };
            if ($sendable instanceof Refusal) {
                return $sendable;
            }
        }
        // The piece is asked last, after every refusal that needs no call, and no key is made unless it will take one.
        $there = $hardware === null ? true : $this->send->probe($hardware, $sendTo);
        if ($there instanceof Refusal) {
            return $there;
        }
        $made = $this->keys->replace($integrationKeyId, $replacer->personId);
        if ($made instanceof Refusal) {
            return $made;
        }
        $sent = $hardware === null ? null : KeySend::of($this->send->send($hardware, $made->key, $sendTo, $made->text->text()));

        return $this->answers->made($made, $replacer, $sent);
    }
}
