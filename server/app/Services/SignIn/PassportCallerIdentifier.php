<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\CallerIdentifier;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Models\SignIn\SignInSession;
use App\Services\Audit\WorkingStore;
use App\Services\IntegrationKeys\CallerKeyBehindFrontend;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Api\OpaqueBodyOperation;
use App\Support\Api\ReadAgain;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;
use App\Support\SignIn\SignInSessionTypes;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Guards\TokenGuard;

/**
 * Who is calling (docs/design.md SSO-14, API-15, API-17, API-24, R54): the one check of a credential.
 *
 * A bearer token is checked by Passport's token guard, which verifies its signature and its end, asks
 * Passport's record whether it was revoked, refuses one whose client was removed, and finds the sign-in
 * session it names through the user provider over live sessions; so a token whose session has ended, or
 * whose person is suspended, is refused at once although its signature is good. The session gives the
 * person, or for a link's session that stands for an address, no person (R56). A token's scopes must be
 * exactly what its session's type issues ({@see SignInSessionTypes}): everything for a browser's session
 * and for a personal token's, the link's type's scope alone for a link's, so a token that carries a scope no
 * type issues now, such as one made before its type's scope changed, is refused;
 * and the type gives the credential the caller came with. A key in `MH-Integration-Key` is the key
 * verifier's to check, alone or beside a token. Only the Authorization header is read for a token,
 * and only a bearer token that is there: the guard is never asked about a request without one, an
 * empty one included, so the cookie Passport's guard would accept names nobody (API-16). A plugin's
 * outside system calling in is nobody, and neither header is read for it: what it sends there is its own
 * proof, for the plugin's code (INT-9, SEC-26). Each good call stamps its session as used, but one marked
 * as no person's ({@see ReadAgain}), which is checked and answered alike and stamps nothing (SEC-21). A good key
 * beside a refused token is kept on the request, so the refusal is counted where the key's caller is.
 */
final readonly class PassportCallerIdentifier implements CallerIdentifier
{
    /** The guard that checks a bearer token, in config/auth.php. */
    public const string GUARD = 'api';

    /**
     * @param  AuthFactory  $auth  Laravel's guards.
     * @param  IntegrationKeyVerifier  $keys  Checks a key.
     * @param  SignInSessions  $sessions  Stamps the session.
     * @param  WorkingStore  $working  Reads Passport's record of the token.
     * @param  SignInSessionTypes  $types  What each type of session's tokens are and carry.
     * @param  CallerKeyBehindFrontend  $carried  The caller of a frontend's call that carries another key for a browser.
     */
    public function __construct(
        private AuthFactory $auth,
        private IntegrationKeyVerifier $keys,
        private SignInSessions $sessions,
        private WorkingStore $working,
        private SignInSessionTypes $types,
        private CallerKeyBehindFrontend $carried,
    ) {}

    /**
     * The caller of a request, with its token kept on the request.
     *
     * @param  Request  $request  The request.
     * @return Caller|Refusal A refusal with code `noCredential` for a credential that is not good, an
     *                        Authorization header that carries no bearer token among them.
     */
    #[\Override]
    public function identify(Request $request): Caller|Refusal
    {
        if (OpaqueBodyOperation::is($request)) {
            return Caller::nobody();
        }
        if (CallerKeyBehindFrontend::asked($request)) {
            return $this->carried->identify($request);
        }
        $key = null;
        if ($request->headers->has(KeyOnlyCallerIdentifier::KEY_HEADER)) {
            $key = $this->keys->verify((string) $request->headers->get(KeyOnlyCallerIdentifier::KEY_HEADER), AddressFacts::of($request)->callerAddress(), $request->headers->get('User-Agent'));
            if ($key === null) {
                return StandardRefusals::noCredential();
            }
        }
        $keyId = $key?->id;
        if (! $request->headers->has('Authorization')) {
            return $keyId === null ? Caller::nobody() : new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId);
        }
        $bearer = $request->bearerToken();
        // `Bearer ,` gives an empty token, and the guard would then read its cookie.
        $token = $bearer === null || $bearer === '' ? null : $this->tokenOf($request);
        if ($token === null) {
            $key?->keepBesideRefusedToken($request);

            return StandardRefusals::noCredential();
        }
        if (! ReadAgain::marks($request)) {
            $this->sessions->touch($token->session);
        }
        $token->keepOn($request);

        return new Caller(
            $this->types->ruleOf($token->session->type)->credential ?? throw new \LogicException('A live session\'s type has a rule.'),
            $token->session->person?->publicId(),
            $token->session->publicId(),
            $token->scopes,
            $keyId,
        );
    }

    /**
     * The token a request's bearer token is, when the guard accepts it and it fits its session.
     *
     * @param  Request  $request  A request with a bearer token.
     */
    private function tokenOf(Request $request): ?CurrentAccessToken
    {
        $guard = $this->auth->guard(self::GUARD);
        if (! $guard instanceof TokenGuard) {
            throw new \LogicException('The api guard is Passport\'s token guard (config/auth.php).');
        }
        // One guard serves every request of the application, and keeps the last one it found.
        $guard->setRequest($request);
        $guard->forgetUser();
        $session = $guard->user();
        $accessToken = $session instanceof SignInSession ? $session->currentAccessToken() : null;
        if (! $session instanceof SignInSession || ! $accessToken instanceof AccessToken) {
            return null;
        }
        $scopes = $this->scopesOf($accessToken, $session);
        $tokenId = $accessToken->oauth_access_token_id;
        /** @var ?object{client_id: string, created_at: ?string, expires_at: ?string} $row */
        $row = $this->working->table(WorkingTable::OauthAccessTokens)->where('id', $tokenId)->first(['client_id', 'created_at', 'expires_at']);
        if ($scopes === null || $row === null || $row->expires_at === null) {
            return null;
        }

        return new CurrentAccessToken(
            $tokenId,
            $session->isBrowser() ? $row->client_id : null,
            $scopes,
            CarbonImmutable::parse($row->created_at ?? $row->expires_at)->utc(),
            CarbonImmutable::parse($row->expires_at)->utc(),
            $session,
        );
    }

    /**
     * The token's scopes, when they are exactly what its session's type issues; null otherwise, and for a
     * type with no rule.
     *
     * @param  AccessToken<mixed>  $accessToken  The token as the guard found it.
     * @param  SignInSession  $session  Its session.
     * @return ?list<TokenScope>
     */
    private function scopesOf(AccessToken $accessToken, SignInSession $session): ?array
    {
        $issued = $this->types->ruleOf($session->type)?->scopesOf($session);
        if ($issued === null || $issued === []) {
            return null;
        }

        return $accessToken->oauth_scopes === array_map(static fn (TokenScope $scope): string => $scope->value, $issued) ? $issued : null;
    }
}
