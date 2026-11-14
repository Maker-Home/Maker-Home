<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Contracts\AuthorizationServer;
use App\Contracts\RandomSource;
use App\Contracts\SignInStore;
use App\Enums\SignInRefusal;
use App\Support\LocalPath;
use App\Support\SignIn\PendingSignIn;
use Psr\Log\LoggerInterface;

/**
 * The frontend's half of signing a person in and out (docs/design.md API-13, API-14, SEC-19).
 *
 * Nothing here asks a person for a password or a second factor: those are typed only on the server's
 * own sign-in pages. Starting a sign-in makes a secret and a state, keeps them in the session store and
 * answers the authorization address to send the browser to. The browser comes back to the return
 * address with a code and the same state: the state must be the one kept, which is taken so it is used
 * once, and the code is exchanged at the token address with the secret. The token and its renewal value
 * go into the session store under a new session id and never to the browser. Signing out ends the
 * token's sign-in session at the API and forgets the session, and says whether that session was ended:
 * where it was not, the browser is still signed in at the sign-in pages, and the person is told so.
 *
 * The page to go back to is always a path on the frontend ({@see LocalPath}), so a sign-in cannot be
 * made to send a person to another site.
 */
final readonly class SignInFlow
{
    /**
     * @param  SignInStore  $store  Where the sign-in is kept.
     * @param  AuthorizationServer  $server  The server's two OAuth addresses.
     * @param  RandomSource  $random  Where the secret and the state come from.
     * @param  ApiClient  $api  The API, to end the sign-in session at sign-out.
     * @param  LoggerInterface  $log  Where a refused step is told.
     */
    public function __construct(
        private SignInStore $store,
        private AuthorizationServer $server,
        private RandomSource $random,
        private ApiClient $api,
        private LoggerInterface $log,
    ) {}

    /**
     * Start a sign-in.
     *
     * @param  string  $redirectUri  The frontend's return address, exactly as the client registered it.
     * @param  string  $returnTo  The path on the frontend to go to once signed in; anything that is not a
     *                            path on the frontend is its home page.
     * @return string The authorization address to send the browser to.
     */
    public function start(string $redirectUri, string $returnTo): string
    {
        $pending = PendingSignIn::start($this->random, LocalPath::orHome($returnTo));
        $this->store->keepPending($pending);

        return $this->server->authorizationAddress($pending, $redirectUri);
    }

    /**
     * Finish a sign-in when the browser comes back.
     *
     * @param  string  $redirectUri  The return address the sign-in was started with.
     * @param  array<array-key, mixed>  $query  The query the browser came back with.
     * @return string|SignInRefusal The path to go to, now signed in; NothingPending when no sign-in was
     *                              started here, StateMismatch when the state is not the one sent,
     *                              NotSignedIn when the server sent back an error or no code, and the
     *                              token address's refusal when the code was not exchanged.
     */
    public function complete(string $redirectUri, array $query): string|SignInRefusal
    {
        $pending = $this->store->takePending();
        if ($pending === null) {
            return SignInRefusal::NothingPending;
        }
        $state = $query['state'] ?? null;
        if (! is_string($state) || ! $pending->matches($state)) {
            $this->log->info('A sign-in came back with a state that is not the one sent');

            return SignInRefusal::StateMismatch;
        }
        $code = $query['code'] ?? null;
        if (isset($query['error']) || ! is_string($code) || $code === '') {
            $this->log->info('A sign-in came back without a code', ['error' => is_string($query['error'] ?? null) ? $query['error'] : null]);

            return SignInRefusal::NotSignedIn;
        }
        $grant = $this->server->exchange($code, $pending->verifier, $redirectUri);
        if ($grant instanceof SignInRefusal) {
            return $grant;
        }
        $this->store->signIn($grant);

        return $pending->returnTo;
    }

    /**
     * Sign out: end the token's sign-in session at the API, then forget this browser's session whatever
     * the API said. Ending the session ends its token and renewal value too, and signs the browser out of
     * the sign-in pages, so the next sign-in asks for the person again (SEC-21). Where the session cannot
     * be read or ended, the token alone is revoked.
     *
     * @return bool Whether nothing of the sign-in is left at the server: true when its session was ended
     *              or nobody was signed in here; false when the session could not be ended (the API
     *              unavailable, over a limit or past the request's deadline, or the token ended and not
     *              renewable now), so the browser is still signed in at the sign-in pages until it signs
     *              out there.
     */
    public function signOut(): bool
    {
        $ended = true;
        if ($this->store->grant() !== null) {
            $ended = false;
            try {
                $ended = $this->endSession();
                if (! $ended) {
                    $revoked = $this->api->revokeCurrentToken();
                    if ($revoked instanceof Refusal) {
                        $this->log->info('The token was not revoked at sign-out', ['code' => $revoked->error->code]);
                    }
                }
            } catch (UnexpectedAnswer $failure) {
                $this->log->warning('The API answered the sign-out with something unexpected', ['reason' => $failure->getMessage()]);
            }
        }
        $this->store->signOut();

        return $ended;
    }

    /**
     * End the sign-in session the token in use belongs to.
     *
     * @return bool Whether it was ended.
     *
     * @throws UnexpectedAnswer When the API answers with something its contract does not declare.
     */
    private function endSession(): bool
    {
        $current = $this->api->readCurrentToken();
        if ($current instanceof Refusal) {
            $this->log->info('The token was not read at sign-out', ['code' => $current->error->code]);

            return false;
        }
        if ($current->signInSessionId === null) {
            return false;
        }
        $ended = $this->api->endSignInSession($current->personId, $current->signInSessionId);
        if ($ended instanceof Refusal) {
            $this->log->info('The sign-in session was not ended at sign-out', ['code' => $ended->error->code]);

            return false;
        }

        return true;
    }
}
