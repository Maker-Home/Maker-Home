<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\CallerAddress;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialKind;
use App\Models\SignIn\SignInSession;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The limits of the token address, under the sign-in rate limit class (docs/design.md SEC-7, SEC-54,
 * SEC-55, API-14, API-17, R109): counted by the browser a call is made for, never by the frontend that
 * makes it, so one browser cannot spend what everyone signed in through that frontend shares.
 *
 * A frontend presents its integration key there, beside its client secret, and states the browser's
 * address in `MH-Caller-Address`. The address a call is counted by is the caller's, as the one
 * caller-address function works it out for that key, as for every operation: the stated address where a
 * live frontend's key vouches for it, and otherwise the connection's own. Every call is counted by that
 * address and the sign-in class's number for a source, whoever makes it: naming a client buys nothing,
 * since a client's id is public. That count is kept apart from the sign-in pages' ({@see COUNTED_AS}),
 * and a call the library answers with tokens is taken back from it, so what a stranger at a shared
 * address spends, on the pages or here with values that are not right, does not stop a browser there
 * from exchanging its code or renewing its token.
 *
 * Nothing about the address is checked before the credential (R203): a key that is presented and is not
 * live is answered `invalid_client` (OAuth's word for a credential refused) and counted as a refused
 * credential against the connection's address, and a call the library answers `invalid_client`, a client
 * secret that is not right among them, is counted the same way against the caller's address
 * ({@see countRefusedClient()}). Past the number of refused credentials such a refusal is answered
 * `overLimit` instead, so a wrong secret cannot be tried at the rate of the class, while a right one
 * still goes through. Once the library has read a code or a renewal value, its sign-in session is
 * counted too, by the sign-in class's number for a target, as one person's brake: nobody but the client
 * can present that session's values.
 */
final readonly class TokenAddressLimiter
{
    /** OAuth's error for a client, or a key, it could not take (RFC 6749 section 5.2). */
    public const string INVALID_CLIENT = 'invalid_client';

    /** The name the token address's count by address is kept under, apart from the sign-in pages'. */
    public const string COUNTED_AS = 'tokenAddress';

    /**
     * @param  SourceLimiter  $limiter  Counts, and answers a call over a limit.
     * @param  SettingsReader  $settings  The numbers.
     * @param  IntegrationKeyVerifier  $keys  Checks a frontend's key.
     * @param  CallerAddress  $addresses  The address a frontend's key may state.
     * @param  RefusedCredentialLimit  $refusedCredentials  Counts a refused key or client.
     */
    public function __construct(
        private SourceLimiter $limiter,
        private SettingsReader $settings,
        private IntegrationKeyVerifier $keys,
        private CallerAddress $addresses,
        private RefusedCredentialLimit $refusedCredentials,
    ) {}

    /**
     * Work out the address a call to the token address is counted by, keep it on the request, and count
     * the call against it.
     *
     * @param  Request  $request  The call, whose connection the layer has read.
     * @return ?RefusalResponse The answer when the call goes no further: `noCredential` for a key that is
     *                          not live, `malformed` for a stated address that is not one, `addressBlocked`
     *                          for a blocked one, and `overLimit` with `Retry-After` for a key that is not
     *                          live from an address past the number of refused credentials, or for an
     *                          address over the limit; null when it may go on, already counted.
     */
    public function limitCall(Request $request): ?RefusalResponse
    {
        $facts = $this->addressOf($request);
        if ($facts instanceof RefusalResponse) {
            return $facts;
        }
        $facts->keepOn($request);
        $answer = $this->limiter->limitCounts(RateLimitClass::SignIn, [
            [CountedBy::Address, SourceLimiter::countedAs($facts->callerAddress()), $this->settings->integer(RateLimitSettings::perSource(RateLimitClass::SignIn))],
        ], self::COUNTED_AS);

        return $answer instanceof RefusalResponse ? $answer : null;
    }

    /**
     * Take the call back from its address's count when the token address issued tokens.
     *
     * @param  Request  $request  The call, which {@see limitCall()} let go on.
     * @param  Response  $answer  What the token address answered.
     */
    public function takeBackIssued(Request $request, Response $answer): Response
    {
        if ($answer->getStatusCode() === 200) {
            $this->limiter->takeBack(RateLimitClass::SignIn, [
                [CountedBy::Address, SourceLimiter::countedAs(AddressFacts::of($request)->callerAddress())],
            ], self::COUNTED_AS);
        }

        return $answer;
    }

    /**
     * Count the library's `invalid_client` as a refused credential against the caller's address.
     *
     * @param  Request  $request  The call, which {@see limitCall()} let go on.
     * @param  Response  $answer  What the token address answered.
     * @return Response The answer, or `overLimit` with `Retry-After` once the address is over the number.
     */
    public function countRefusedClient(Request $request, Response $answer): Response
    {
        if ($answer->getStatusCode() !== 401 || ! self::isInvalidClient($answer)) {
            return $answer;
        }

        return $this->refusedCredentials->refusedCredential(AddressFacts::of($request)->callerAddress()) ?? $answer;
    }

    /**
     * The facts of the call: the connection's, with the address a live frontend's key states.
     *
     * @param  Request  $request  The call.
     */
    private function addressOf(Request $request): AddressFacts|RefusalResponse
    {
        $connection = AddressFacts::of($request);
        if (! $request->headers->has(KeyOnlyCallerIdentifier::KEY_HEADER)) {
            return $connection;
        }
        $key = $this->keys->verify((string) $request->headers->get(KeyOnlyCallerIdentifier::KEY_HEADER), $connection->callerAddress());
        if ($key === null) {
            return $this->refusedCredentials->refusedCredential($connection->callerAddress()) ?? new RefusalResponse(StandardRefusals::noCredential());
        }
        $facts = $this->addresses->ofCaller($request, $connection, new Caller(CredentialKind::IntegrationKey, integrationKeyId: $key->id));

        return $facts instanceof Refusal ? new RefusalResponse($facts) : $facts;
    }

    /**
     * Whether an answer of the token address is OAuth's `invalid_client`.
     *
     * @param  Response  $answer  The answer.
     */
    private static function isInvalidClient(Response $answer): bool
    {
        $body = json_decode((string) $answer->getContent(), true);

        return is_array($body) && ($body['error'] ?? null) === self::INVALID_CLIENT;
    }

    /**
     * Count a code or a renewal value against its sign-in session.
     *
     * @param  SignInSession  $session  The session the value was issued under.
     * @return ?RefusalResponse The answer `overLimit` with `Retry-After` when the session is over its
     *                          brake; null when it may go on, already counted.
     */
    public function limitSession(SignInSession $session): ?RefusalResponse
    {
        $answer = $this->limiter->limitCounts(RateLimitClass::SignIn, [[
            CountedBy::Target,
            'signInSession:'.$session->public_id,
            $this->settings->integer(RateLimitSettings::perTarget(RateLimitClass::SignIn)),
        ]]);

        return $answer instanceof RefusalResponse ? $answer : null;
    }
}
