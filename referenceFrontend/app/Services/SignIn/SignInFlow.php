<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\ApiClient\ApiClient;
use App\ApiClient\FrontendSignInState;
use App\ApiClient\IssueSignInCodeRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SignInWithPasswordRequest;
use App\ApiClient\UnexpectedAnswer;
use App\Contracts\AuthorizationServer;
use App\Contracts\RandomSource;
use App\Contracts\SignInStore;
use App\Enums\SignInRefusal;
use App\Services\Api\BrowserHandle;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\FrontendWiring;
use App\Support\LocalPath;
use App\Support\SignIn\PendingSignIn;
use Psr\Log\LoggerInterface;

/**
 * The frontend's half of signing a person in and out, on its own pages (docs/design.md API-13, API-14,
 * SEC-19, D199).
 *
 * The frontend decides nothing about a sign-in. What a person typed is passed on to the server's
 * first-party operations in the body of a call, under the frontend's key and the browser's handle, and
 * the server's flow answers where the sign-in stands. Nothing typed is kept, logged or put back.
 *
 * Finishing a sign-in is one request: for a browser the server says is signed in, the frontend makes a
 * PKCE secret, asks for the one-time code with its challenge (`issueSignInCode`) and exchanges the code
 * at the token address with the secret, as any client does. The token and its renewal value go into
 * the session store under a new session id and never to the browser. It then goes to the path kept
 * under `signIn.returnTo`, or to the member's home ({@see HOME}) where none was kept, or, where the server says a person who holds a role is to set up a second
 * factor first, keeps that path under `signIn.afterSetUp` and goes to the set-up page. The same finish
 * runs at `/signIn/finish`, which the link's pages and the second factor's step send a browser to, and
 * silently when a page of a signed-in face is asked for by a browser with a handle and no token here.
 *
 * A password sent whose answer was lost (`unexpected`, which a write that may have gone through is
 * answered as) may have signed the browser in, so the finish is tried once. Signing out asks the server
 * to sign the handle's browser out, every time, and forgets this browser's session whatever it said;
 * where the server could not be told, the handle is forgotten too, so no silent finish follows from a
 * sign-in that may live on there.
 *
 * Every path to go to is a path on the frontend ({@see LocalPath}), so a sign-in cannot be made to send a
 * person to another site.
 */
final readonly class SignInFlow
{
    /** The second factor's step for a sign-in, a page of its own package. */
    public const string SECOND_FACTOR_STEP = '/signIn/secondFactor?step=signIn';

    /** The page a person who holds a role and has no second factor sets one up on. */
    public const string SECOND_FACTOR_SET_UP = '/portal/security/secondFactors';

    /** The page a new password is set on, after a link's second factor. */
    public const string NEW_PASSWORD = '/signIn/newPassword';

    /**
     * Where a sign-in goes when no page to go back to was kept: the member's home, for an admin too, since
     * a member's pages are the regular ones and the switch to the admin pages is in their header.
     */
    public const string HOME = '/portal';

    /**
     * @param  SignInStore  $store  Where the token and the page to go back to are kept.
     * @param  AuthorizationServer  $server  The token address.
     * @param  RandomSource  $random  Where the secret comes from.
     * @param  ApiClient  $api  The server's sign-in operations.
     * @param  BrowserHandle  $handle  The browser's handle, forgotten when a sign-out could not be told.
     * @param  RefusalsForPeople  $refusals  A refusal as the form shows it.
     * @param  FrontendWiring  $wiring  The frontend's key, named by its id in the log when the key may not pass sign-ins on.
     * @param  LoggerInterface  $log  Where a step that did not finish is told.
     */
    public function __construct(
        private SignInStore $store,
        private AuthorizationServer $server,
        private RandomSource $random,
        private ApiClient $api,
        private BrowserHandle $handle,
        private RefusalsForPeople $refusals,
        private FrontendWiring $wiring,
        private LoggerInterface $log,
    ) {}

    /**
     * Keep the page to go to once signed in.
     *
     * @param  string  $returnTo  The path asked for; anything that is not a path on the frontend is its home page.
     */
    public function keepReturnTo(string $returnTo): void
    {
        $this->store->keepReturnTo(LocalPath::orHome($returnTo));
    }

    /**
     * Whether the browser holds a handle, from which a silent finish could follow.
     */
    public function browserHasHandle(): bool
    {
        return $this->handle->current() !== null;
    }

    /**
     * Pass on the address and the password a person typed.
     *
     * @param  string  $address  The address typed, as typed.
     * @param  string  $password  The password typed.
     * @param  string  $redirectUri  The frontend's return address, exactly as its client registered it.
     * @return string|ShownRefusal|SignInRefusal The path to go to next: the page asked for once signed
     *                                           in, or the second factor's step. The server's refusal,
     *                                           in its own words, for the form to be drawn again empty
     *                                           with it. A refusal of this page's own where the sign-in
     *                                           could not be finished.
     */
    public function withPassword(string $address, #[\SensitiveParameter] string $password, string $redirectUri): string|ShownRefusal|SignInRefusal
    {
        try {
            $answer = $this->api->signInWithPassword(new SignInWithPasswordRequest($address, $password));
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The API answered a password with something unexpected, so the sign-in is looked for once', ['reason' => $failure->getMessage()]);

            return $this->finishOrUnavailable($redirectUri);
        }
        if ($answer instanceof Refusal) {
            return match ($answer->error->code) {
                RefusalCode::PermissionMissing->value => $this->keyMayNotSignIn('signInWithPassword'),
                RefusalCode::Unexpected->value => $this->finishOrUnavailable($redirectUri),
                default => $this->refusals->forPerson($answer, 'signInWithPassword'),
            };
        }

        return match ($answer->state) {
            FrontendSignInState::SignedIn => $this->finish($redirectUri),
            FrontendSignInState::SecondFactorNeeded => self::SECOND_FACTOR_STEP,
            FrontendSignInState::NewPasswordNeeded => self::NEW_PASSWORD,
            default => $this->unknownState($answer->state),
        };
    }

    /**
     * Finish the sign-in of a browser the server says is signed in: ask for its one-time code, exchange
     * it, keep the token, and answer where to go.
     *
     * @param  string  $redirectUri  The frontend's return address, exactly as its client registered it.
     * @return string|SignInRefusal The path to go to, now signed in: the one kept, or the set-up page
     *                              when a second factor is to be set up first. NotSignedIn when the
     *                              browser is not signed in at the server; KeyMayNotSignIn when the
     *                              frontend's key may not pass sign-ins on; OverLimit and Unavailable
     *                              when the code or the token could not be had now; Refused when the
     *                              token address refused the code.
     */
    public function finish(string $redirectUri): string|SignInRefusal
    {
        $pending = PendingSignIn::start($this->random);
        try {
            $issued = $this->api->issueSignInCode(new IssueSignInCodeRequest($redirectUri, $pending->challenge()));
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The API answered the ask for a sign-in code with something unexpected', ['reason' => $failure->getMessage()]);

            return SignInRefusal::Unavailable;
        }
        if ($issued instanceof Refusal) {
            return match ($issued->error->code) {
                RefusalCode::SignInNeeded->value => SignInRefusal::NotSignedIn,
                RefusalCode::PermissionMissing->value => $this->keyMayNotSignIn('issueSignInCode'),
                RefusalCode::OverLimit->value => SignInRefusal::OverLimit,
                default => $this->notIssued($issued),
            };
        }
        $grant = $this->server->exchange($issued->code, $pending->verifier, $redirectUri);
        if ($grant instanceof SignInRefusal) {
            return $grant;
        }
        $returnTo = LocalPath::orHome($this->store->takeReturnTo() ?? self::HOME);
        $this->store->signIn($grant);
        if ($issued->secondFactorSetUpDue) {
            $this->store->keepAfterSetUp($returnTo);

            return self::SECOND_FACTOR_SET_UP;
        }

        return $returnTo;
    }

    /**
     * Sign out: ask the server to sign the handle's browser out, which ends its sign-in session and
     * every token issued under it and answers a new handle, then forget this browser's session whatever
     * the server said (SEC-21). It is asked every time, whether or not anyone is signed in here.
     *
     * @return bool Whether the server was told. False when it could not be (unreachable, over a limit,
     *              or refusing the frontend's key): the handle is then forgotten, so no silent finish
     *              follows, and the sign-in at the server lasts until it ends by itself.
     */
    public function signOut(): bool
    {
        try {
            $told = $this->api->signOutFrontendBrowser();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The API answered the sign-out with something unexpected', ['reason' => $failure->getMessage()]);
            $told = null;
        }
        if ($told instanceof Refusal) {
            $this->log->warning('The server was not told of a sign-out', ['code' => $told->error->code]);
        }
        if ($told !== true) {
            $this->handle->forget();
        }
        $this->store->signOut();

        return $told === true;
    }

    /**
     * After a password whose answer was lost, look once for the sign-in it may have made.
     *
     * @param  string  $redirectUri  The frontend's return address.
     */
    private function finishOrUnavailable(string $redirectUri): string|SignInRefusal
    {
        $finished = $this->finish($redirectUri);

        return $finished === SignInRefusal::NotSignedIn ? SignInRefusal::Unavailable : $finished;
    }

    /**
     * The frontend's key may not pass sign-ins on: an admin of the site has to replace it.
     *
     * @param  string  $operation  The operation that was refused, for the log.
     */
    private function keyMayNotSignIn(string $operation): SignInRefusal
    {
        $this->log->error('The frontend\'s key may not pass sign-ins on, so nobody can sign in here until it is replaced by a key that holds system.signIn.pass', [
            'operation' => $operation,
            'keyId' => $this->wiring->frontendKeyId(),
        ]);

        return SignInRefusal::KeyMayNotSignIn;
    }

    /**
     * The code was not issued for a reason a person cannot act on: the return address refused, the
     * server unavailable, or anything else.
     *
     * @param  Refusal  $refusal  The server's refusal.
     */
    private function notIssued(Refusal $refusal): SignInRefusal
    {
        $this->log->warning('The server did not give a sign-in code', ['code' => $refusal->error->code, 'devMessage' => $refusal->error->devMessage]);

        return SignInRefusal::Unavailable;
    }

    /**
     * A state of a sign-in this frontend does not know, which a newer server may answer.
     *
     * @param  string  $state  The state.
     */
    private function unknownState(string $state): SignInRefusal
    {
        $this->log->warning('The server answered a sign-in state this frontend does not know', ['state' => $state]);

        return SignInRefusal::Unavailable;
    }
}
