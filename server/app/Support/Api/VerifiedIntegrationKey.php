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
 * SEC-54, API-17) and not against the frontend's own.
 */
final readonly class VerifiedIntegrationKey
{
    /** The request attribute a key beside a refused token is kept under. */
    private const string ATTRIBUTE = 'mh.keyBesideRefusedToken';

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
}
