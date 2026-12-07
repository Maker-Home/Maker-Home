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
 * Who calls when a frontend carries another key for a browser, such as a check-in tablet's (docs/design.md
 * HW-13, API-17, SEC-60): the caller identifier asks this for a request that sends `MH-Caller-Key`, and
 * nothing else reads that header.
 *
 * It is read only beside a frontend's key, one that holds `system.callerAddress.state`, in
 * `MH-Integration-Key`, and with no `Authorization` header. The caller is then the carried key, any
 * working key, with what it holds, and the frontend's key is kept on the request only as what vouches for
 * the address it states ({@see VerifiedIntegrationKey::keepAsVouchingForCallerKey()}), so the carried
 * key is held to its allowed networks against that address. Both keys are checked by the key verifier,
 * so each is stamped as having called, the carried key as its own call would be (HW-7), but with what its
 * own program last said of itself left as it was, since the `User-Agent` is the frontend's (INT-14, HW-15). Sent any other
 * way, or holding anything but a working key, the call is refused as `noCredential`, which the
 * identifying step counts as a refused credential; where a good key came in `MH-Integration-Key`, it is
 * kept beside the refusal, so the refusal is counted at the address that key may state.
 */
final readonly class CallerKeyBehindFrontend
{
    /**
     * @param  IntegrationKeyVerifier  $verifier  Checks each key.
     * @param  PermissionAnswer  $permissions  Whether the frontend's key may state an address.
     */
    public function __construct(
        private IntegrationKeyVerifier $verifier,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Whether a request sends a carried key in its own header.
     *
     * @param  Request  $request  The request.
     */
    public static function asked(Request $request): bool
    {
        return $request->headers->has(KeyOnlyCallerIdentifier::CALLER_KEY_HEADER);
    }

    /**
     * The caller of a request that sends a carried key in its own header.
     *
     * @param  Request  $request  The request, its connection read.
     * @return Caller|Refusal The carried key as the caller, or a refusal with code `noCredential`.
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
        $carried = $this->verifier->verifyCarried((string) $request->headers->get(KeyOnlyCallerIdentifier::CALLER_KEY_HEADER), $calledFrom);
        if ($carried === null) {
            $frontend->keepBesideRefusedToken($request);

            return StandardRefusals::noCredential();
        }
        $frontend->keepAsVouchingForCallerKey($request);

        return $carried->alone();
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
