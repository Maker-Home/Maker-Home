<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\Catalogue\TokenScope;
use App\Models\SignIn\SignInSession;
use App\Support\Api\Caller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * The token a call was made with, as the caller identifier found it (docs/design.md API-15, SSO-14):
 * Passport's record of it and the live sign-in session it names. Kept on the request beside the
 * {@see Caller}, for the operations about the token in use. Its id is Passport's and
 * never leaves the server.
 */
final readonly class CurrentAccessToken
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.signIn.currentAccessToken';

    /**
     * @param  string  $id  Passport's id of the token.
     * @param  ?string  $clientId  The public id of the registered client it was issued to; null for a
     *                             personal token.
     * @param  list<TokenScope>  $scopes  Its scopes.
     * @param  CarbonImmutable  $issuedAt  When it was issued.
     * @param  CarbonImmutable  $expiresAt  When it runs out.
     * @param  SignInSession  $session  The live sign-in session it names, with its person loaded.
     */
    public function __construct(
        public string $id,
        public ?string $clientId,
        public array $scopes,
        public CarbonImmutable $issuedAt,
        public CarbonImmutable $expiresAt,
        public SignInSession $session,
    ) {}

    /**
     * The token kept on a request, or null when the call came with none.
     *
     * @param  Request  $request  A request that has passed the API layer's first step.
     */
    public static function of(Request $request): ?self
    {
        $token = $request->attributes->get(self::ATTRIBUTE);

        return $token instanceof self ? $token : null;
    }

    /**
     * Keep this token on a request.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }
}
