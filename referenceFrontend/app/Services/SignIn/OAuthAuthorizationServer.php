<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\AuthorizationServer;
use App\Enums\SignInRefusal;
use App\Http\Middleware\TraceRequest;
use App\Services\Api\ApiCallLog;
use App\Services\Api\CallerAddress;
use App\Services\Api\HttpApiTransport;
use App\Services\Api\RequestDeadline;
use App\Support\Api\AddressDetails;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The server's token address, reached as the contract's `x-signInPages` describes it: the exchange of
 * an authorization code with PKCE and the renewal of a token (RFC 6749 sections 4.1.3 and 6, RFC 7636;
 * docs/design.md API-14). The code comes from an operation of the API, for a browser signed in on the
 * frontend's own pages, and never back through a browser (D199).
 *
 * The frontend calls the token address on the API's address, form-encoded, with its client id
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
 *
 * A renewal is a call of the development bar's (docs/design.md section 5.4), written to the request's log
 * of calls as a call sent alone is ({@see ApiCallLog::recordAlone()}): the operation `renewToken`, its
 * status, time and the server's account of it, and what the bar opens of it, masked. A renewal that was not
 * asked or not answered is written with status 0, failed. The sign-in's own exchange of a code is not
 * written.
 */
final readonly class OAuthAuthorizationServer implements AuthorizationServer
{
    /** The token address's path. */
    public const string TOKEN_PATH = '/oauth/token';

    /** OAuth's errors that mean the grant is no longer good, which end the sign-in. */
    private const array ENDING_ERRORS = ['invalid_grant'];

    /** OAuth's refusal of the client's own credentials (RFC 6749 section 5.2). */
    private const string INVALID_CLIENT = 'invalid_client';

    /** OAuth's grant that renews a token. */
    private const string RENEWAL_GRANT = 'refresh_token';

    /** The name the development bar gives a renewal of the token. */
    public const string RENEWAL_OPERATION = 'renewToken';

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
     * @param  ApiCallLog  $calls  The request's log of calls, where a renewal is written.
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
        private ApiCallLog $calls,
    ) {}

    /**
     * Exchange a one-time code at the token address.
     *
     * @param  string  $code  The code the server gave.
     * @param  string  $verifier  The sign-in's secret.
     * @param  string  $redirectUri  The same return address the code was asked for.
     *
     * @throws \RuntimeException When the API's address or the client's credentials are not set.
     */
    #[\Override]
    public function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): TokenGrant|SignInRefusal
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
    public function renew(#[\SensitiveParameter] string $refreshToken): TokenGrant|SignInRefusal
    {
        return $this->askForToken(self::RENEWAL_GRANT, ['refresh_token' => $refreshToken]);
    }

    /**
     * One call to the token address.
     *
     * @param  string  $grantType  OAuth's `grant_type`.
     * @param  array<string, string>  $fields  The grant's own fields.
     */
    private function askForToken(string $grantType, #[\SensitiveParameter] array $fields): TokenGrant|SignInRefusal
    {
        $headers = [HttpApiTransport::KEY_HEADER => $this->wiring->frontendKey()];
        $details = $this->addresses->of($this->request);
        $stated = $details instanceof AddressDetails ? $details->addressToState() : null;
        if ($stated !== null) {
            $headers[HttpApiTransport::ADDRESS_HEADER] = $stated;
        }
        $requestId = $this->context->get(TraceRequest::CONTEXT_KEY);
        if (is_string($requestId)) {
            $headers[TraceRequest::HEADER] = $requestId;
        }
        $madeBefore = $this->calls->madeCount();
        $startedAt = microtime(true);
        $started = hrtime(true);
        $form = [
            'grant_type' => $grantType,
            ...$fields,
            'client_id' => $this->wiring->clientId(),
            'client_secret' => $this->wiring->clientSecret(),
        ];
        $record = function (?Response $response) use ($grantType, $form, $headers, $startedAt, $started, $madeBefore): void {
            if ($grantType === self::RENEWAL_GRANT) {
                $this->calls->recordAlone(self::RENEWAL_OPERATION, 'POST', self::TOKEN_PATH, [], http_build_query($form), [...$headers, 'Content-Type' => 'application/x-www-form-urlencoded'], $response, $startedAt, $started, $madeBefore);
            }
        };
        if (! $this->deadline->hasRoomFor($this->waitSeconds)) {
            $this->log->warning('The request has too little time left to wait for the token address, so it is not asked', ['grantType' => $grantType]);
            $record(null);

            return SignInRefusal::Unavailable;
        }
        try {
            $response = $this->http->timeout($this->waitSeconds)->withoutRedirecting()->acceptJson()->asForm()->withHeaders($headers)
                ->post($this->wiring->apiUrl().self::TOKEN_PATH, $form);
        } catch (ConnectionException $failure) {
            $this->log->warning('The token address could not be reached', ['grantType' => $grantType, 'reason' => $failure->getMessage()]);
            $record(null);

            return SignInRefusal::Unavailable;
        } catch (RequestException $failure) {
            // An error status whose body was cut off: read by its status alone, which ends nothing.
            $this->log->warning('The token address failed', ['grantType' => $grantType, 'status' => $failure->response->status()]);
            $record($failure->response);

            return SignInRefusal::Unavailable;
        }
        $record($response);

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
