<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\CallerAddress;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\SettingsReader;
use App\Enums\AddressVoucher;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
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
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The limits of the token address, under the sign-in rate limit class (docs/design.md SEC-7, SEC-54,
 * SEC-55, API-14, API-17, R109): counted by the browser a call is made for, never by the frontend that
 * makes it, so one browser cannot spend what everyone signed in through that frontend shares.
 *
 * A frontend presents its integration key there, beside its client secret, and states the browser's
 * address in `MH-Caller-Address`. The address a call is counted by is the caller's, as the one
 * caller-address function works it out for that key, as for every operation: the stated address where a
 * live frontend's key vouches for it, and otherwise the connection's own. Naming a client buys nothing,
 * since a client's id is public.
 *
 * Nothing about the address is checked before the credential, nor before the library has judged the
 * call (R203). A call the library answers with tokens is counted against no address and is never
 * refused by one, so what a stranger at a shared address spends, on the pages or here, does not stop a
 * browser there from exchanging its code or renewing its token. A call answered without tokens is
 * counted against its address by the sign-in class's number for a source, under a name of its own apart
 * from the sign-in pages' ({@see COUNTED_AS}). A key that is presented and is not live is answered
 * `invalid_client` (OAuth's word for a credential refused) and counted as a refused credential against
 * the connection's address, and a call the library answers `invalid_client`, a client secret that is not
 * right among them, is counted the same way against the caller's address. Once the address is past the
 * sign-in class's number, or past the number of refused credentials, every answer without tokens is
 * replaced by `overLimit`, so junk is limited at the rate of the class and a client secret gets the
 * smaller of the two numbers of visible tries, a right one with a grant that is not being told apart from
 * a wrong one only by the tokens it is given. The one answer never replaced is `invalid_grant` to a call
 * whose address a live frontend's key vouched for and whose client secret the library took: it is still
 * counted, and it is how the frontend learns that a sign-in has ended, which a stranger holding neither
 * the key nor the secret cannot ask for (SEC-63).
 *
 * Once the library has read a code or a renewal value, its sign-in session is counted too, by the
 * sign-in class's number for a target, as one person's brake: nobody but the client can present that
 * session's values. That count is written once the call's one transaction has ended, after the tokens
 * are committed; a failure to write it is logged at error and throws nothing, so the tokens committed
 * are always given and the renewal value they replaced is never left spent with no answer.
 */
final readonly class TokenAddressLimiter
{
    /** OAuth's error for a client, or a key, it could not take (RFC 6749 section 5.2). */
    public const string INVALID_CLIENT = 'invalid_client';

    /** OAuth's error for a code or a renewal value it could not take (RFC 6749 section 5.2). */
    public const string INVALID_GRANT = 'invalid_grant';

    /** The name the token address's count by address is kept under, apart from the sign-in pages'. */
    public const string COUNTED_AS = 'tokenAddress';

    /**
     * @param  SourceLimiter  $limiter  Counts, and answers a call over a limit.
     * @param  SettingsReader  $settings  The numbers.
     * @param  IntegrationKeyVerifier  $keys  Checks a frontend's key.
     * @param  CallerAddress  $addresses  The address a frontend's key may state.
     * @param  RefusedCredentialLimit  $refusedCredentials  Counts a refused key or client.
     * @param  LoggerInterface  $log  Says a count could not be written after the tokens were committed.
     */
    public function __construct(
        private SourceLimiter $limiter,
        private SettingsReader $settings,
        private IntegrationKeyVerifier $keys,
        private CallerAddress $addresses,
        private RefusedCredentialLimit $refusedCredentials,
        private LoggerInterface $log,
    ) {}

    /**
     * Work out the address a call to the token address is counted by, and keep it on the request; nothing
     * is counted against the address yet.
     *
     * @param  Request  $request  The call, whose connection the layer has read.
     * @return ?RefusalResponse The answer when the call goes no further: `noCredential` for a key that is
     *                          not live, `malformed` for a stated address that is not one, `addressBlocked`
     *                          for a blocked one, and `overLimit` with `Retry-After` for a key that is not
     *                          live from an address past the number of refused credentials; null when it
     *                          may go on to the library.
     */
    public function prepareCall(Request $request): ?RefusalResponse
    {
        $facts = $this->addressOf($request);
        if ($facts instanceof RefusalResponse) {
            return $facts;
        }
        $facts->keepOn($request);

        return null;
    }

    /**
     * Count what the library answered against the call's address, and give the answer the caller gets.
     * Tokens are given as they are and counted against nothing; any other answer is counted, a refused
     * client as a refused credential too.
     *
     * @param  Request  $request  The call, which {@see prepareCall()} let go on.
     * @param  Response  $answer  What the token address answered.
     * @return Response The answer, or `overLimit` with `Retry-After` in place of an answer without tokens
     *                  once the address is past the sign-in class's number or the number of refused
     *                  credentials; `invalid_grant` to a call a live frontend's key vouched for is given
     *                  as it is.
     */
    public function judgeAnswer(Request $request, Response $answer): Response
    {
        if ($answer->getStatusCode() === 200) {
            return $answer;
        }
        $facts = AddressFacts::of($request);
        $address = $facts->callerAddress();
        $error = self::errorOf($answer);
        $refused = $answer->getStatusCode() === 401 && $error === self::INVALID_CLIENT
            ? $this->refusedCredentials->refusedCredential($address)
            : $this->refusedCredentials->overLimit($address);
        $limited = $this->limiter->limitCounts(RateLimitClass::SignIn, [
            [CountedBy::Address, SourceLimiter::countedAs($address), $this->settings->integer(RateLimitSettings::perSource(RateLimitClass::SignIn))],
        ], self::COUNTED_AS);
        if ($error === self::INVALID_GRANT && $facts->vouchedBy === AddressVoucher::FrontendKey) {
            return $answer;
        }

        return $refused ?? ($limited instanceof RefusalResponse ? $limited : $answer);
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
        $key = $this->keys->verify((string) $request->headers->get(KeyOnlyCallerIdentifier::KEY_HEADER), $connection->callerAddress(), $request->headers->get('User-Agent'));
        if ($key === null) {
            return $this->refusedCredentials->refusedCredential($connection->callerAddress()) ?? new RefusalResponse(StandardRefusals::noCredential());
        }
        $facts = $this->addresses->ofCaller($request, $connection, new Caller(CredentialType::IntegrationKey, integrationKeyId: $key->id));

        return $facts instanceof Refusal ? new RefusalResponse($facts) : $facts;
    }

    /**
     * OAuth's error in an answer of the token address; null for an answer that names none.
     *
     * @param  Response  $answer  The answer.
     */
    private static function errorOf(Response $answer): ?string
    {
        $body = json_decode((string) $answer->getContent(), true);
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        return is_string($error) ? $error : null;
    }

    /**
     * Count a code or a renewal value against its sign-in session.
     *
     * @param  SignInSession  $session  The session the value was issued under.
     *                                  The count is written once the call's transaction has ended; a failure to write it is logged and
     *                                  throws nothing, so tokens already committed are still given.
     * @return ?RefusalResponse The answer `overLimit` with `Retry-After` when the session is over its
     *                          brake; null when it may go on, already counted.
     */
    public function limitSession(SignInSession $session): ?RefusalResponse
    {
        $answer = $this->limiter->limitCounts(RateLimitClass::SignIn, [[
            CountedBy::Target,
            'signInSession:'.$session->public_id,
            $this->settings->integer(RateLimitSettings::perTarget(RateLimitClass::SignIn)),
        ]], whenNotWritten: function (\Throwable $failure) use ($session): void {
            $this->log->error('A count of the token address could not be written after its tokens were committed; the tokens are given', ['signInSessionId' => $session->public_id, 'exception' => $failure]);
        });

        return $answer instanceof RefusalResponse ? $answer : null;
    }
}
