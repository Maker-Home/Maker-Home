<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Http\Resources\IntegrationKeys\KeySend;
use App\Http\Resources\IntegrationKeys\MadeIntegrationKey;
use App\Services\Hardware\HardwareKeySend;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Make an integration key (docs/design.md API-22, API-17, PRM-12, PRM-14, D127), behind a reauthentication
 * each time. The answer carries the key, this once and never again; making it announces
 * `integrationKey.created`, which says whether it reads personal data, so the board can be told.
 *
 * What the maker may give it ({@see KeyGrantRules}): never a permission the maker does not hold by a
 * role, and a key that reads personal data only from a holder of the permission
 * to export it, with an end. A frontend's key is made here, given `system.callerAddress.state` alone or
 * with the mark of a first-party frontend, `system.signIn.pass` (API-13); a key with the mark names the
 * registered client it serves in `clientId`, which no other key names, and giving the mark to a
 * frontend is making it a new key and revoking the old, since a key's permissions and its client never
 * change. A key may be given the networks it may be used from, and is used from anywhere where it is given
 * none. Making a key is closed to a personal token and a key alone (PRM-14).
 *
 * A device is set up here (HW-3, HW-4): a key tied to a piece of hardware by `hardwareId`, which asks
 * `access.hardware.edit` for that piece, so a steward whose holding is limited to an area sets up the
 * hardware there; a piece out of the maker's reach is answered as one not on record, and a piece that
 * holds a working key is refused. The page sends its hardware type's
 * preset; the server fills in nothing. The answer carries the key as text and as a QR code to hold up to
 * the device, as for every key. A piece whose type says its key is sent is given `sendTo`, its address on
 * the building's network: whether the key may be sent there is asked, then the piece whether it will take one, before it is made, and the key, once
 * made and kept, is sent there, and the answer says whether the piece took it ({@see HardwareKeySend}).
 */
final readonly class MakeIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Makes the key.
     * @param  KeyGrantRules  $rules  What the maker may give it.
     * @param  KeyAnswers  $answers  The key's answer.
     * @param  HardwareService  $hardware  Finds the piece of hardware a key is tied to.
     * @param  PermissionAnswer  $permissions  Whether the maker may manage that piece.
     * @param  HardwareKeySend  $send  Sends the key to a piece whose type says its key is sent.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyGrantRules $rules,
        private KeyAnswers $answers,
        private HardwareService $hardware,
        private PermissionAnswer $permissions,
        private HardwareKeySend $send,
    ) {}

    /**
     * Make it.
     *
     * @param  MakeIntegrationKeyRequest  $request  Its name, permissions, end, expectation, client, networks, hardware and the address to send it to.
     * @return MadeIntegrationKey|Refusal A refusal with code `malformed`, `permissionNotHeld`,
     *                                    `exportPermissionNeeded`, `endDateNeeded`, `malformed` (a key that
     *                                    cannot be sent where it was asked to be), `unknownReference` (a
     *                                    client that is not registered, or hardware not on record or
     *                                    retired), the refusal of a piece of hardware the maker may not
     *                                    manage, or `takenByAnother` (hardware that holds a working key).
     *
     * @throws \LogicException When a caller with no person came through, which the closure on making a
     *                         token or a key never lets through (PRM-14).
     */
    public function __invoke(MakeIntegrationKeyRequest $request): MadeIntegrationKey|Refusal
    {
        $maker = Caller::of($request);
        if ($maker->personId === null) {
            throw new \LogicException('Making a key is closed to a key alone: the closure refuses it before this runs.');
        }
        $hardwareId = $request->hardwareId();
        $hardware = $hardwareId === null ? null : $this->hardware->find($hardwareId);
        if ($hardwareId !== null && ($hardware === null || $hardware->retired_at !== null)) {
            return IntegrationKeyService::unknownHardware();
        }
        if ($hardware !== null) {
            $manages = $this->permissions->forRecord($maker, Permission::AccessHardwareEdit, $hardware);
            if ($manages instanceof Refusal) {
                // A piece out of the maker's reach is answered exactly as one that is not on record.
                return $manages->code === RefusalCode::PermissionMissing ? IntegrationKeyService::unknownHardware() : $manages;
            }
        }
        $sendTo = $request->sendTo();
        if ($sendTo !== null) {
            $sendable = $hardware === null
                ? StandardRefusals::malformed([HardwareKeySend::FIELD => 'A key tied to no hardware is not sent.'], 'sendTo is taken only with hardwareId (HW-4).')
                : $this->send->check($hardware, $sendTo);
            if ($sendable instanceof Refusal) {
                return $sendable;
            }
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
        // The piece is asked last, after every refusal that needs no call, and no key is made unless it will take one.
        $there = $hardware === null || $sendTo === null ? true : $this->send->probe($hardware, $sendTo);
        if ($there instanceof Refusal) {
            return $there;
        }
        $made = $hardware === null
            ? $this->keys->make($request->name(), $permissions, $expiresAt, $request->heartbeatIntervalSeconds(), $maker->personId, $clientId, $request->allowedNetworks())
            : $this->keys->makeTied($hardware, $request->name(), $permissions, $expiresAt, $request->heartbeatIntervalSeconds(), $maker->personId, $clientId, $request->allowedNetworks());
        if ($made instanceof Refusal) {
            return $made;
        }
        // The key is made and kept before it is sent, so a send the piece does not take leaves it to be replaced.
        $sent = $hardware === null || $sendTo === null ? null : KeySend::of($this->send->send($hardware, $made->key, $sendTo, $made->text->text()));

        return $this->answers->made($made, $maker, $sent);
    }
}
