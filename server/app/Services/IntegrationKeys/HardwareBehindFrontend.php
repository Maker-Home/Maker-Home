<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Api\StandardRefusals;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Who calls when a frontend calls for hardware that is a browser (docs/design.md HW-13, API-17, SEC-60):
 * the caller identifier asks this for a request that sends `MH-Hardware-Key`, and nothing else reads that
 * header.
 *
 * It is read only beside a frontend's key, one that holds `system.callerAddress.state`, in
 * `MH-Integration-Key`, and with no `Authorization` header. The caller is then the hardware's key, with
 * its type's permissions alone, and the frontend's key is kept on the request only as what vouches for
 * the address it states ({@see VerifiedIntegrationKey::keepAsVouchingForHardware()}). Both keys are
 * checked by the key verifier, so each is stamped as having called, the hardware's as its own call would
 * be (HW-7). Sent any other way, or holding anything but a working key made for hardware, the call is
 * refused as `noCredential`, which the identifying step counts as a refused credential; where a good key
 * came in `MH-Integration-Key`, it is kept beside the refusal, so the refusal is counted at the address
 * that key may state.
 */
final readonly class HardwareBehindFrontend
{
    /**
     * @param  IntegrationKeyVerifier  $verifier  Checks each key.
     * @param  PermissionAnswer  $permissions  Whether the frontend's key may state an address.
     * @param  IntegrationKeyService  $keys  Whether the hardware's key was made for hardware.
     */
    public function __construct(
        private IntegrationKeyVerifier $verifier,
        private PermissionAnswer $permissions,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * Whether a request sends a hardware's key in its own header.
     *
     * @param  Request  $request  The request.
     */
    public static function asked(Request $request): bool
    {
        return $request->headers->has(KeyOnlyCallerIdentifier::HARDWARE_KEY_HEADER);
    }

    /**
     * The caller of a request that sends a hardware's key in its own header.
     *
     * @param  Request  $request  The request, its connection read.
     * @return Caller|Refusal The hardware's key as the caller, or a refusal with code `noCredential`.
     */
    public function identify(Request $request): Caller|Refusal
    {
        $calledFrom = AddressFacts::of($request)->callerAddress();
        $userAgent = $request->headers->get('User-Agent');
        $frontend = $request->headers->has(KeyOnlyCallerIdentifier::KEY_HEADER)
            ? $this->verifier->verify((string) $request->headers->get(KeyOnlyCallerIdentifier::KEY_HEADER), $calledFrom, $userAgent)
            : null;
        if ($frontend === null) {
            return StandardRefusals::noCredential();
        }
        if ($request->headers->has('Authorization') || ! $this->mayState($frontend)) {
            $frontend->keepBesideRefusedToken($request);

            return StandardRefusals::noCredential();
        }
        $hardware = $this->verifier->verify((string) $request->headers->get(KeyOnlyCallerIdentifier::HARDWARE_KEY_HEADER), $calledFrom, $userAgent);
        if ($hardware === null || $this->keys->find($hardware->id->value)?->hardware_id === null) {
            $frontend->keepBesideRefusedToken($request);

            return StandardRefusals::noCredential();
        }
        $frontend->keepAsVouchingForHardware($request);

        return new Caller(CredentialType::IntegrationKey, integrationKeyId: $hardware->id);
    }

    /**
     * Whether a key holds the permission to state a caller's address: a frontend's key. The key is asked
     * alone.
     *
     * @param  VerifiedIntegrationKey  $key  The key.
     */
    private function mayState(VerifiedIntegrationKey $key): bool
    {
        return $this->permissions->forOperation(new Caller(CredentialType::IntegrationKey, integrationKeyId: $key->id), Permission::SystemCallerAddressState) === true;
    }
}
