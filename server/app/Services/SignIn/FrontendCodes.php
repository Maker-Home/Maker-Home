<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\SignIns;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SignIn\IssuedSignInCode;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Laravel\Passport\Bridge\User;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * The one-time code for a browser that is signed in (docs/design.md API-13, API-14, D167, D199): what
 * the authorization address would send back to a client, issued without sending the browser anywhere,
 * so that a first-party frontend that signed the person in on its own pages makes the same exchange at
 * the token address as any other client.
 *
 * The code is made by the library's own two calls, the check of an authorization request and its
 * completion for the sign-in session, exactly as the authorization address makes them, and by no code
 * written here: the token it is exchanged for names that sign-in session (API-15). It is the one place
 * those two calls are made outside the authorization address; the callers fixture asks it too.
 *
 * A code is issued only for a sign-in session that is live now (not ended, not idle or past its age,
 * its person neither suspended nor merged away), for a client a system admin registered and has not
 * removed, to one of that client's return addresses exactly, and for a challenge made with SHA-256: the
 * library would accept a plain one, and every client here uses S256 (R56). The code is asked for the
 * scopes the authorization address accepts, and no other. Nothing is written for a
 * refusal. The answer says too whether the person is to be led to set up a second factor first, by the
 * same question the sign-in pages ask after a sign-in ({@see SecondFactorStep::forSetUp()}), and as they do
 * not for the sample admin's development sign-in.
 *
 * The browser's sign-in session is the one the sign-in guard holds for the browser session of the
 * request: the session a browser's handle names, on a first-party call, as on the pages.
 */
final readonly class FrontendCodes
{
    /** The one challenge method accepted. */
    private const string METHOD = 'S256';

    /** The length of an S256 challenge: a SHA-256 digest, base64url-encoded with no padding. */
    private const int DIGEST_BYTES = 32;

    /**
     * @param  AuthorizationServer  $server  The library's authorization server.
     * @param  SignIns  $signIns  The browser's sign-in, as the sign-in guard holds it.
     * @param  SignInSessions  $sessions  Judges a session live now.
     * @param  SecondFactorStep  $secondFactor  Whether a set-up of a second factor is due.
     */
    public function __construct(
        private AuthorizationServer $server,
        private SignIns $signIns,
        private SignInSessions $sessions,
        private SecondFactorStep $secondFactor,
    ) {}

    /**
     * A code for the browser of this request, signed in to a live sign-in session.
     *
     * @param  Client  $client  The client the code is for.
     * @param  string  $returnAddress  One of the client's return addresses, which the exchange names again.
     * @param  string  $codeChallenge  The challenge, made with S256 from the verifier the exchange sends.
     * @return IssuedSignInCode|Refusal A refusal with code `signInNeeded` when the browser is not signed in
     *                                  to a live sign-in session; `returnAddressRefused` when the client is
     *                                  removed or not a registered one, or the address is not exactly one
     *                                  it registered; `malformed` naming `codeChallenge` when the challenge
     *                                  is not one made with S256.
     */
    public function issue(Client $client, string $returnAddress, string $codeChallenge): IssuedSignInCode|Refusal
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return self::signInNeeded();
        }

        return $this->issueFor($session, $client, $returnAddress, $codeChallenge);
    }

    /**
     * A code for a sign-in session the caller already holds, as a browser signed in to it would get it:
     * for a fixture that signs a person in as the sign-in pages do and then plays the client.
     *
     * @param  SignInSession  $session  A browser's sign-in session.
     * @param  Client  $client  The client the code is for.
     * @param  string  $returnAddress  One of the client's return addresses.
     * @param  string  $codeChallenge  The challenge, made with S256.
     * @return IssuedSignInCode|Refusal The refusals of {@see issue()}; `signInNeeded` when the session is
     *                                  not live now.
     *
     * @throws \LogicException When the library refuses a request this class judged good, or gives back no code.
     */
    public function issueFor(SignInSession $session, Client $client, string $returnAddress, string $codeChallenge): IssuedSignInCode|Refusal
    {
        if (! $this->sessions->isLive($session)) {
            return self::signInNeeded();
        }
        if ($client->revoked || ! $client->isRegistered() || ! in_array($returnAddress, $client->redirect_uris, true)) {
            return self::returnAddressRefused('The redirectUri is not exactly one of the addresses the key\'s client registered, or that client is removed.');
        }
        if (! self::isS256($codeChallenge)) {
            return StandardRefusals::malformed(['codeChallenge' => 'A challenge is the SHA-256 digest of the verifier, base64url-encoded with no padding: 43 characters.']);
        }

        $code = $this->code($session, $client, $returnAddress, $codeChallenge);
        if ($code instanceof Refusal) {
            return $code;
        }

        return new IssuedSignInCode($code, $this->setUpDue($session));
    }

    /**
     * The refusal of a code for a return address the client did not register, or for a client that is
     * removed: the same words for each, since the frontend's person can do nothing about either, and the
     * one answer wherever the client is found gone, before a code is asked or while it is made.
     *
     * @param  string  $devMessage  What the developer who called is told.
     */
    public static function returnAddressRefused(string $devMessage): Refusal
    {
        return new Refusal(
            RefusalCode::ReturnAddressRefused,
            'That address to come back to is not one this app registered.',
            $devMessage,
            ['redirectUri' => 'This is not an address the client registered.'],
        );
    }

    /**
     * Whether the person is to be led to set up a second factor first, as the sign-in pages lead them
     * after a sign-in: a person who holds a role or teaches a class and has none, but for the sample admin's development sign-in on a
     * developer's machine, which the pages send straight on (OPS-37).
     *
     * @param  SignInSession  $session  The live sign-in session.
     */
    private function setUpDue(SignInSession $session): bool
    {
        return $session->provenAt(SignInFactor::DevelopmentSignIn) === null && $this->secondFactor->forSetUp($session->signedInPerson()) !== null;
    }

    /**
     * The library's two calls: the check of the authorization request, and its completion for the
     * session, approved, since a registered client is never asked to be approved (API-14).
     *
     * @param  SignInSession  $session  The live sign-in session.
     * @param  Client  $client  The client.
     * @param  string  $returnAddress  The return address.
     * @param  string  $codeChallenge  The S256 challenge.
     * @return string|Refusal A refusal with code `returnAddressRefused` when the library finds the client
     *                        gone between the check above and its own.
     *
     * @throws \LogicException When the session has no public id, the library refuses for any other
     *                         reason, or it gives back no code.
     */
    private function code(SignInSession $session, Client $client, string $returnAddress, string $codeChallenge): string|Refusal
    {
        $request = (new ServerRequest('GET', '/oauth/authorize'))->withQueryParams([
            'response_type' => 'code',
            'client_id' => $client->public_id,
            'redirect_uri' => $returnAddress,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => self::METHOD,
            'scope' => self::scopes(),
        ]);
        $subject = $session->public_id;
        if ($subject === '') {
            throw new \LogicException('A sign-in session has a public id once it is saved.');
        }
        try {
            $authorization = $this->server->validateAuthorizationRequest($request);
            $authorization->setUser(new User($subject));
            $authorization->setAuthorizationApproved(true);
            $location = $this->server->completeAuthorizationRequest($authorization, new Response)->getHeaderLine('Location');
        } catch (OAuthServerException $refused) {
            if ($refused->getErrorType() === 'invalid_client') {
                return self::returnAddressRefused('The key\'s client is no longer registered.');
            }

            throw new \LogicException('The authorization server refused a request judged good: '.$refused->getErrorType().'.', 0, $refused);
        }
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = $query['code'] ?? null;
        if (! is_string($code) || $code === '') {
            throw new \LogicException('The authorization server gave back no code.');
        }

        return $code;
    }

    /**
     * The scopes a code is asked for: those the authorization address accepts from a client, read from
     * the one list of them ({@see TokenScope::grantedAtAuthorizationAddress()}), so a code issued here
     * grants what the authorization address would and no more.
     */
    private static function scopes(): string
    {
        $granted = array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope->grantedAtAuthorizationAddress());

        return implode(' ', array_map(static fn (TokenScope $scope): string => $scope->value, $granted));
    }

    /**
     * Whether a challenge is one made with S256: exactly a SHA-256 digest, base64url-encoded with no
     * padding, in the one spelling that encoding gives it.
     *
     * @param  string  $challenge  The challenge sent.
     */
    private static function isS256(string $challenge): bool
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $challenge) !== 1) {
            return false;
        }
        $digest = base64_decode(strtr($challenge, '-_', '+/'), true);

        return is_string($digest)
            && strlen($digest) === self::DIGEST_BYTES
            && rtrim(strtr(base64_encode($digest), '+/', '-_'), '=') === $challenge;
    }

    /**
     * The browser is not signed in to a live sign-in session.
     */
    private static function signInNeeded(): Refusal
    {
        return new Refusal(
            RefusalCode::SignInNeeded,
            'Sign in again to continue.',
            'The browser is not signed in to a live sign-in session.',
        );
    }
}
