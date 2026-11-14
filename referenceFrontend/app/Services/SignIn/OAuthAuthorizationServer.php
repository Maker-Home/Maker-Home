<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\AuthorizationServer;
use App\Enums\SignInRefusal;
use App\Http\Middleware\TraceRequest;
use App\Services\Api\CallerAddress;
use App\Services\Api\HttpApiTransport;
use App\Services\Api\RequestDeadline;
use App\Support\Api\AddressFacts;
use App\Support\FrontendWiring;
use App\Support\SignIn\PendingSignIn;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The server's two OAuth 2 addresses, reached as the contract's `x-signInPages` describes them: the
 * authorization code flow with PKCE (RFC 6749 sections 4.1 and 6, RFC 7636; docs/design.md API-14).
 *
 * The browser is sent to the authorization address on the server's address as a browser reaches it.
 * The frontend itself calls the token address on the API's address, form-encoded, with its client id
 * and secret, and presents its integration key there too and states the browser's address, as on every
 * call to the API, so the server counts its limit there for each browser and not for the frontend as a
 * whole (API-17, R109). A refusal there is OAuth's (`error`) and is logged. Only `invalid_grant` (the
 * code or the renewal value is no longer good) is answered as Refused, which ends the sign-in. The
 * server's limit (status 429) is OverLimit, which signs nobody out. `invalid_client`, the refusal of the
 * frontend's own credentials, says nothing about the person's sign-in: it is logged as an error that
 * names the client and the key by their ids, never their secrets, and is Unavailable, so a renewal it
 * refuses ends nobody's sign-in, as while a key is being replaced. Every other error, a call that fails, and an answer that is not a token are
 * Unavailable, which keeps the token while it lasts.
 * A redirect is never followed, so the client secret, the code and the renewal value go only to the
 * token address (SEC-65): it is Unavailable, with its status in the log. No token, code or renewal value is ever logged.
 *
 * A call to the token address waits longer than the server lets a request run (config/frontend.php), so
 * it is answered with the tokens or with the server's rollback, and never cut off after the server has
 * spent the renewal value. It is made only while the request's deadline leaves that whole wait
 * ({@see RequestDeadline}); with less left it is not made and is Unavailable, which ends nothing.
 */
final readonly class OAuthAuthorizationServer implements AuthorizationServer
{
    /** The authorization address's path. */
    public const string AUTHORIZE_PATH = '/oauth/authorize';

    /** The token address's path. */
    public const string TOKEN_PATH = '/oauth/token';

    /** The scope a registered client's tokens carry (API-24). */
    public const string SCOPE = 'everything';

    /** OAuth's errors that mean the grant is no longer good, which end the sign-in. */
    private const array ENDING_ERRORS = ['invalid_grant'];

    /** OAuth's refusal of the client's own credentials (RFC 6749 section 5.2). */
    private const string INVALID_CLIENT = 'invalid_client';

    /**
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  FrontendWiring  $wiring  The server's addresses, the client's id and secret, and the frontend's key.
     * @param  ClockInterface  $clock  When an answer came, from which a token's end is reckoned.
     * @param  Repository  $context  Laravel's context, which holds the request's id.
     * @param  LoggerInterface  $log  Where a refusal or a failure is told.
     * @param  CallerAddress  $addresses  The function for the browser's address.
     * @param  Request  $request  The browser's request to the frontend that the call serves.
     * @param  RequestDeadline  $deadline  The deadline of the request's calls.
     * @param  int  $waitSeconds  How long a call to the token address may wait, in seconds.
     */
    public function __construct(
        private Factory $http,
        private FrontendWiring $wiring,
        private ClockInterface $clock,
        private Repository $context,
        private LoggerInterface $log,
        private CallerAddress $addresses,
        private Request $request,
        private RequestDeadline $deadline,
        private int $waitSeconds,
    ) {}

    /**
     * The authorization address with the standard's values.
     *
     * @param  PendingSignIn  $pending  The sign-in: its state and the challenge of its secret.
     * @param  string  $redirectUri  The frontend's return address, exactly as the client registered it.
     *
     * @throws \RuntimeException When the server's address or the client's id is not set.
     */
    #[\Override]
    public function authorizationAddress(PendingSignIn $pending, string $redirectUri): string
    {
        return $this->wiring->signInUrl().self::AUTHORIZE_PATH.'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->wiring->clientId(),
            'redirect_uri' => $redirectUri,
            'code_challenge' => $pending->challenge(),
            'code_challenge_method' => 'S256',
            'state' => $pending->state,
            'scope' => self::SCOPE,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchange a one-time code at the token address.
     *
     * @param  string  $code  The code the browser came back with.
     * @param  string  $verifier  The sign-in's secret.
     * @param  string  $redirectUri  The same return address the browser was sent with.
     *
     * @throws \RuntimeException When the API's address or the client's credentials are not set.
     */
    #[\Override]
    public function exchange(string $code, string $verifier, string $redirectUri): TokenGrant|SignInRefusal
    {
        return $this->askForToken('authorization_code', [
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ]);
    }

    /**
     * Renew a token at the token address.
     *
     * @param  string  $refreshToken  The renewal value.
     *
     * @throws \RuntimeException When the API's address or the client's credentials are not set.
     */
    #[\Override]
    public function renew(string $refreshToken): TokenGrant|SignInRefusal
    {
        return $this->askForToken('refresh_token', ['refresh_token' => $refreshToken]);
    }

    /**
     * One call to the token address.
     *
     * @param  string  $grantType  OAuth's `grant_type`.
     * @param  array<string, string>  $fields  The grant's own fields.
     */
    private function askForToken(string $grantType, array $fields): TokenGrant|SignInRefusal
    {
        $headers = [HttpApiTransport::KEY_HEADER => $this->wiring->frontendKey()];
        $facts = $this->addresses->of($this->request);
        $stated = $facts instanceof AddressFacts ? $facts->addressToState() : null;
        if ($stated !== null) {
            $headers[HttpApiTransport::ADDRESS_HEADER] = $stated;
        }
        $requestId = $this->context->get(TraceRequest::CONTEXT_KEY);
        if (is_string($requestId)) {
            $headers[TraceRequest::HEADER] = $requestId;
        }
        if (! $this->deadline->hasRoomFor($this->waitSeconds)) {
            $this->log->warning('The request has too little time left to wait for the token address, so it is not asked', ['grantType' => $grantType]);

            return SignInRefusal::Unavailable;
        }
        try {
            $response = $this->http->timeout($this->waitSeconds)->withoutRedirecting()->acceptJson()->asForm()->withHeaders($headers)
                ->post($this->wiring->apiUrl().self::TOKEN_PATH, [
                    'grant_type' => $grantType,
                    ...$fields,
                    'client_id' => $this->wiring->clientId(),
                    'client_secret' => $this->wiring->clientSecret(),
                ]);
        } catch (ConnectionException $failure) {
            $this->log->warning('The token address could not be reached', ['grantType' => $grantType, 'reason' => $failure->getMessage()]);

            return SignInRefusal::Unavailable;
        }

        return $this->read($response, $grantType);
    }

    /**
     * What the token address answered.
     *
     * @param  Response  $response  Its answer.
     * @param  string  $grantType  The grant that was asked for, for the log.
     */
    private function read(Response $response, string $grantType): TokenGrant|SignInRefusal
    {
        $answer = $response->json();
        if (! is_array($answer)) {
            $answer = [];
        }
        if ($response->successful()) {
            $grant = TokenGrant::fromAnswer($answer, $this->clock->now()->getTimestamp());
            if ($grant !== null) {
                return $grant;
            }
            $this->log->warning('The token address answered something that is not a token', ['grantType' => $grantType]);

            return SignInRefusal::Unavailable;
        }
        if ($response->redirect()) {
            $this->log->warning('The token address answered a redirect, which is not followed', ['grantType' => $grantType, 'status' => $response->status()]);

            return SignInRefusal::Unavailable;
        }
        if ($response->status() === 429) {
            $this->log->warning('The token address is over its limit for this browser', ['grantType' => $grantType, 'retryAfter' => $response->header('Retry-After')]);

            return SignInRefusal::OverLimit;
        }
        if ($response->clientError() && ($answer['error'] ?? null) === self::INVALID_CLIENT) {
            $this->log->error('The token address refused the frontend\'s own credentials: its client id and secret, or its integration key, are not the server\'s live ones', [
                'grantType' => $grantType,
                'clientId' => $this->wiring->clientId(),
                'keyId' => $this->wiring->frontendKeyId(),
            ]);

            return SignInRefusal::Unavailable;
        }
        if (is_string($answer['error'] ?? null)) {
            $this->log->info('The token address refused', [
                'grantType' => $grantType,
                'status' => $response->status(),
                'error' => $answer['error'],
                'description' => is_string($answer['error_description'] ?? null) ? $answer['error_description'] : null,
            ]);

            return $response->clientError() && in_array($answer['error'], self::ENDING_ERRORS, true) ? SignInRefusal::Refused : SignInRefusal::Unavailable;
        }
        $this->log->warning('The token address failed', ['grantType' => $grantType, 'status' => $response->status()]);

        return SignInRefusal::Unavailable;
    }
}
