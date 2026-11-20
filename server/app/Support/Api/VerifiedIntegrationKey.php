<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\IntegrationKeyVerifier;
use App\Support\PublicId;
use Illuminate\Http\Request;

/**
 * A live integration key, as {@see IntegrationKeyVerifier} found it: named by its public
 * id, never by the key.
 *
 * Where a key was good and the token beside it was not, the caller identifier keeps the key on the
 * request, so the refused token is counted against the address the key may state (docs/design.md
 * SEC-54, API-17) and not against the frontend's own; so too where a frontend's key was good and the
 * hardware's key it sent beside it was not (HW-13).
 *
 * Where a frontend calls for hardware that is a browser (HW-13), the caller is the hardware's key, and
 * the frontend's key is kept on the request only as what vouches for the address it states: the address
 * step asks it, and not the caller, whether it may state one, and the rule by network holds such a call
 * to that address.
 */
final readonly class VerifiedIntegrationKey
{
    /** The request attribute a key beside a refused token is kept under. */
    private const string ATTRIBUTE = 'mh.keyBesideRefusedToken';

    /** The request attribute a frontend's key that calls for hardware is kept under. */
    private const string VOUCHING = 'mh.keyVouchingForHardware';

    /**
     * @param  PublicId  $id  The key's id. It is not the key.
     */
    public function __construct(public PublicId $id) {}

    /**
     * Keep the key on a request whose token beside it was refused.
     *
     * @param  Request  $request  The request.
     */
    public function keepBesideRefusedToken(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * The good key that came beside a refused token, if one did.
     *
     * @param  Request  $request  The request.
     */
    public static function besideRefusedToken(Request $request): ?self
    {
        $key = $request->attributes->get(self::ATTRIBUTE);

        return $key instanceof self ? $key : null;
    }

    /**
     * Keep this key, a frontend's, on a request it makes for hardware that is a browser, as what vouches
     * for the address it states.
     *
     * @param  Request  $request  The request.
     */
    public function keepAsVouchingForHardware(Request $request): void
    {
        $request->attributes->set(self::VOUCHING, $this);
    }

    /**
     * The frontend's key that calls for hardware on a request, if one does.
     *
     * @param  Request  $request  The request.
     */
    public static function vouchingForHardware(Request $request): ?self
    {
        $key = $request->attributes->get(self::VOUCHING);

        return $key instanceof self ? $key : null;
    }
}
