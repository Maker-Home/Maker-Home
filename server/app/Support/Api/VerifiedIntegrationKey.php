<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\IntegrationKeyVerifier;
use App\Enums\CredentialType;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Support\PublicId;
use Illuminate\Http\Request;

/**
 * A live integration key, as {@see IntegrationKeyVerifier} found it: named by its public
 * id, never by the key.
 *
 * Where a key was good and the token beside it was not, the caller identifier keeps the key on the
 * request, so the refused token is counted against the address the key may state (docs/design.md
 * SEC-54, API-17) and not against the frontend's own; so too where a frontend's key was good and the
 * key it carried beside it was not (HW-13).
 *
 * Where a frontend carries another key for a browser (HW-13), the caller is the carried key, and the
 * frontend's key is kept on the request only as what vouches for the address it states: the address
 * step asks it, and not the caller, whether it may state one, and the rule by network holds the carried
 * key to that address.
 */
final readonly class VerifiedIntegrationKey
{
    /** The request attribute a key beside a refused token is kept under. */
    private const string ATTRIBUTE = 'mh.keyBesideRefusedToken';

    /** The request attribute a frontend's key that carries another key is kept under. */
    private const string VOUCHING = 'mh.keyVouchingForCallerKey';

    /**
     * @param  PublicId  $id  The key's id. It is not the key.
     * @param  ?IntegrationKeyType  $type  The key's type, read with it; null where its permissions fit no type.
     */
    public function __construct(public PublicId $id, public ?IntegrationKeyType $type = null) {}

    /**
     * The caller this key is when it comes alone.
     */
    public function alone(): Caller
    {
        return new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->id, keyType: $this->type);
    }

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
     * Keep this key, a frontend's, on a request on which it carries another key for a browser, as what
     * vouches for the address it states.
     *
     * @param  Request  $request  The request.
     */
    public function keepAsVouchingForCallerKey(Request $request): void
    {
        $request->attributes->set(self::VOUCHING, $this);
    }

    /**
     * The frontend's key that carries another key on a request, if one does.
     *
     * @param  Request  $request  The request.
     */
    public static function vouchingForCallerKey(Request $request): ?self
    {
        $key = $request->attributes->get(self::VOUCHING);

        return $key instanceof self ? $key : null;
    }
}
