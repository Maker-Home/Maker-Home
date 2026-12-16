<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\FrontendSignInState;
use App\ApiClient\IssueSignInCodeRequest;
use App\ApiClient\Omitted;
use App\ApiClient\OpenedSignInLink;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SignInWithPasskeyRequest;
use App\ApiClient\SignInWithPasswordRequest;
use App\ApiClient\UnexpectedAnswer;
use App\Contracts\AuthorizationServer;
use App\Contracts\RandomSource;
use App\Contracts\SignInStore;
use App\Enums\SignInRefusal;
use App\Services\Api\BrowserHandle;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Support\Api\ShownRefusal;
use App\Support\FrontendWiring;
use App\Support\LocalPath;
use App\Support\SignIn\PendingSignIn;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * The frontend's half of signing a person in and out, on its own pages (docs/design.md API-13, API-14,
 * SEC-19, D199).
 *
 * The frontend decides nothing about a sign-in. What a person typed is passed on to the server's
 * first-party operations in the body of a call, under the frontend's key and the browser's handle, and
 * the server's flow answers where the sign-in stands. Nothing typed is kept, logged or put back.
 *
 * A passkey alone signs a person in too (SEC-70): the sign-in page asks the server for a challenge each
 * time it is drawn (`beginPasskeySignIn`), and the browser's answer is passed on as it came
 * (`signInWithPasskey`); signed in, the sign-in is finished as a password's is, with no second factor's
 * step after it.
 *
 * Finishing a sign-in is one request: for a browser the server says is signed in, the frontend makes a
 * PKCE secret, asks for the one-time code with its challenge (`issueSignInCode`) and exchanges the code
 * at the token address with the secret, as any client does. The token and its renewal value go into
 * the session store under a new session id and never to the browser. It then goes to the path kept
 * under `signIn.returnTo`, or to the member's home ({@see HOME}) where none was kept, or, where the server says a person who holds a role is to set up a second
 * factor first, keeps that path under `signIn.afterSetUp` and goes to the set-up page. The same finish
 * runs at `/sign-in/finish`, which the link's pages and the second factor's step send a browser to, and
 * silently when a page of a signed-in face is asked for by a browser with a handle and no token here.
 * A browser that holds no handle has nothing the server could have signed in, so the finish asks
 * nothing for it (SEC-7, SEC-55). And a handle the server has answered as not signed in is not asked
 * about silently again: its digest is kept in the session, so a visitor's every page does not spend a
 * call of the server's sign-in limits; a sign-in gives the browser a new handle, which is asked about.
 *
 * The return address stated to the server, for the code and its exchange, is built here and nowhere
 * else: the frontend's own address the browser used where MH_FRONTEND_ORIGINS lists it, and else the
 * first listed ({@see FrontendWiring::addressToState()}), joined to {@see RETURN_PATH}. So a request's
 * Host is never stated as it came (API-17).
 *
 * A password sent whose answer was lost (`unexpected`, which a write that may have gone through is
 * answered as) is not looked for: a sign-in it made gave the browser a new handle in that lost answer,
 * and the handle the browser still holds is never signed in to it, so the person is told to sign in
 * again, and the sign-in nobody holds ends by its idle time at the server. Only an answer that arrived,
 * with the new handle it gave, and could not be read is finished once under that handle, which is the
 * one a sign-in it made is held by. Signing out asks the server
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
    public const string SECOND_FACTOR_STEP = '/sign-in/second-factor?step=signIn';

    /** The page a person who holds a role and has no second factor sets one up on: How you sign in. */
    public const string SECOND_FACTOR_SET_UP = '/portal/security/sign-in';

    /** The page a new password is set on, after a link's second factor. */
    public const string NEW_PASSWORD = '/sign-in/new-password';

    /**
     * Where a sign-in goes when no page to go back to was kept: the member's home, for an admin too, since
     * a member's pages are the regular ones and the switch to the admin pages is in their header.
     */
    public const string HOME = '/portal';

    /** The path of the frontend's return address, which its client is registered with joined to each of its addresses: the path of the route `signIn.return`. */
    public const string RETURN_PATH = '/sign-in/return';

    /**
     * @param  SignInStore  $store  Where the token and the page to go back to are kept.
     * @param  AuthorizationServer  $server  The token address.
     * @param  RandomSource  $random  Where the secret comes from.
     * @param  ApiClient  $api  The server's sign-in operations.
     * @param  BrowserHandle  $handle  The browser's handle, forgotten when a sign-out could not be told.
     * @param  RefusalsForPeople  $refusals  A refusal as the form shows it.
     * @param  FrontendWiring  $wiring  The frontend's key, named by its id in the log when the key may not pass sign-ins on.
     * @param  LoggerInterface  $log  Where a step that did not finish is told.
     * @param  Request  $request  The request to the frontend, for the address the browser used.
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
        private Request $request,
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
     * Whether a silent finish may be tried: the browser holds a handle, and it is not one the server has
     * already answered as not signed in.
     */
    public function mayFinishSilently(): bool
    {
        $handle = $this->handle->current();

        return $handle !== null && $this->store->handleNotSignedIn() !== self::digestOf($handle);
    }

    /**
     * The return address stated to the server: the frontend's own address the browser used where it is
     * listed, else the first listed, joined to the return path.
     *
     * @throws \RuntimeException When MH_FRONTEND_ORIGINS is not set or holds what is not an address.
     */
    public function returnUrl(): string
    {
        return $this->wiring->addressToState($this->request->getSchemeAndHttpHost()).self::RETURN_PATH;
    }

    /**
     * Pass on the address and the password a person typed.
     *
     * @param  string  $address  The address typed, as typed.
     * @param  string  $password  The password typed.
     * @param  string|Omitted  $challengeAnswer  The answer to the check the form drew, as {@see ChallengePages::answer()} reads it; omitted for none.
     * @return string|OpenedSignInLink|ShownRefusal|SignInRefusal The path to go to next: the page asked for once signed
     *                                                            in, or the second factor's step. The link a temporary password
     *                                                            an admin set opened in the browser (SEC-69), whose new password
     *                                                            is asked next, for the caller to keep. The server's refusal,
     *                                                            in its own words, for the form to be drawn again empty
     *                                                            with it. A refusal of this page's own where the sign-in
     *                                                            could not be finished: AnswerLost where the server's
     *                                                            answer to the password was lost.
     */
    public function withPassword(string $address, #[\SensitiveParameter] string $password, string|Omitted $challengeAnswer): string|OpenedSignInLink|ShownRefusal|SignInRefusal
    {
        try {
            $result = $this->api->signInWithPassword(new SignInWithPasswordRequest($address, $password, $challengeAnswer));
        } catch (UnexpectedAnswer $failure) {
            return $this->handle->toWrite() !== null ? $this->finishUnderTheNewHandle($failure->getMessage()) : $this->answerLost($failure->getMessage());
        }
        if ($result instanceof Refusal) {
            return match ($result->error->code) {
                RefusalCode::PermissionMissing->value => $this->keyMayNotSignIn('signInWithPassword'),
                RefusalCode::Unexpected->value => $this->answerLost($result->error->devMessage),
                default => $this->refusals->forPerson($result, 'signInWithPassword'),
            };
        }

        if ($result->state === FrontendSignInState::NewPasswordNeeded && $result->link !== null) {
            return $result->link;
        }

        return match ($result->state) {
            FrontendSignInState::SignedIn => $this->finish(),
            FrontendSignInState::SecondFactorNeeded => self::SECOND_FACTOR_STEP,
            FrontendSignInState::NewPasswordNeeded => self::NEW_PASSWORD,
            default => $this->unknownState($result->state),
        };
    }

    /**
     * Ask the server for the challenge of a sign-in with a passkey alone, kept at the server for the
     * browser's one answer.
     *
     * @return ?array<string, mixed> The challenge's options for the browser's passkey call; null where the server gave none, which the page then does not offer.
     */
    public function beginPasskey(): ?array
    {
        try {
            $begun = $this->api->beginPasskeySignIn();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The server did not give a passkey challenge', ['reason' => $failure->getMessage()]);

            return null;
        }
        if ($begun instanceof Refusal) {
            $this->log->warning('The server did not give a passkey challenge', ['code' => $begun->error->code, 'devMessage' => $begun->error->devMessage]);

            return null;
        }

        return $begun->passkeyOptions;
    }

    /**
     * Pass on the browser's answer to the challenge of a sign-in with a passkey alone.
     *
     * @param  string  $answer  The browser's public-key credential, as JSON, as it came.
     * @return string|ShownRefusal|SignInRefusal The path to go to, now signed in. The server's refusal, in its own words,
     *                                           for the form to be drawn again with it. A refusal of this page's own where the
     *                                           sign-in could not be finished: AnswerLost where the server's answer was lost.
     */
    public function withPasskey(#[\SensitiveParameter] string $answer): string|ShownRefusal|SignInRefusal
    {
        try {
            $result = $this->api->signInWithPasskey(new SignInWithPasskeyRequest($answer));
        } catch (UnexpectedAnswer $failure) {
            return $this->handle->toWrite() !== null ? $this->finishUnderTheNewHandle($failure->getMessage()) : $this->answerLost($failure->getMessage());
        }
        if ($result instanceof Refusal) {
            return match ($result->error->code) {
                RefusalCode::PermissionMissing->value => $this->keyMayNotSignIn('signInWithPasskey'),
                RefusalCode::Unexpected->value => $this->answerLost($result->error->devMessage),
                default => $this->refusals->forPerson($result, 'signInWithPasskey'),
            };
        }

        return match ($result->state) {
            FrontendSignInState::SignedIn => $this->finish(),
            default => $this->unknownState($result->state instanceof FrontendSignInState ? $result->state->value : $result->state),
        };
    }

    /**
     * Finish the sign-in of a browser the server says is signed in: ask for its one-time code, exchange
     * it, keep the token, and answer where to go.
     *
     * @return string|SignInRefusal The path to go to, now signed in: the one kept, or the set-up page
     *                              when a second factor is to be set up first. NotSignedIn when the
     *                              browser is not signed in at the server, or holds no handle, which is
     *                              then asked nothing; KeyMayNotSignIn when the frontend's key may not
     *                              pass sign-ins on; OverLimit and Unavailable when the code or the
     *                              token could not be had now; Refused when the token address refused
     *                              the code.
     *
     * @throws \RuntimeException When MH_FRONTEND_ORIGINS is not set or holds what is not an address.
     */
    public function finish(): string|SignInRefusal
    {
        $handle = $this->handle->current();
        if ($handle === null) {
            return SignInRefusal::NotSignedIn;
        }
        $redirectUri = $this->returnUrl();
        $pending = PendingSignIn::start($this->random);
        try {
            $issued = $this->api->issueSignInCode(new IssueSignInCodeRequest($redirectUri, $pending->challenge()));
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The API answered the ask for a sign-in code with something unexpected', ['reason' => $failure->getMessage()]);

            return SignInRefusal::Unavailable;
        }
        if ($issued instanceof Refusal) {
            return match ($issued->error->code) {
                RefusalCode::SignInNeeded->value => $this->notSignedIn($handle),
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
     * Sign out: where a token is held here, end the sign-in session that token belongs to first, as any
     * client signs a person out (`readCurrentToken`, then `endSignInSession`), since the handle may no
     * longer name the browser that session was made in, as after the frontend's key was replaced or the
     * handle's cookie was lost; then ask the server to sign the handle's browser out, which ends its
     * sign-in session and every token issued under it and answers a new handle, and forget this
     * browser's session whatever the server said (SEC-21). The handle's browser is asked every time,
     * whether or not anyone is signed in here.
     *
     * @return bool Whether the server was told. False when it could not be (unreachable, over a limit,
     *              or refusing the frontend's key): the handle is then forgotten, so no silent finish
     *              follows, and the sign-in at the server lasts until it ends by itself.
     */
    public function signOut(): bool
    {
        if ($this->store->grant() !== null) {
            $this->endTokensSession();
        }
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
     * End the sign-in session the token held here belongs to, and every token issued under it. Where it
     * cannot be read or ended a warning says so, and the sign-out goes on.
     */
    private function endTokensSession(): void
    {
        try {
            $current = $this->api->readCurrentToken();
            $ended = $current instanceof CurrentToken && $current->signInSessionId !== null ? $this->api->endSignInSession($current->person->id, $current->signInSessionId) : $current;
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The API answered the end of the token\'s sign-in session with something unexpected', ['reason' => $failure->getMessage()]);

            return;
        }
        if ($ended instanceof Refusal) {
            $this->log->warning('The sign-in session of the token held here was not ended at the sign-out', ['code' => $ended->error->code]);
        }
    }

    /**
     * A password whose answer was lost: whatever it did at the server, this browser is not signed in to
     * it, so the person signs in again.
     *
     * @param  string  $reason  What was answered, for the log.
     */
    private function answerLost(string $reason): SignInRefusal
    {
        $this->log->warning('The answer to a password was lost, so the person is told to sign in again', ['reason' => $reason]);

        return SignInRefusal::AnswerLost;
    }

    /**
     * An answer to a password that arrived with a new handle and could not be read: the sign-in it may
     * have made is held by that handle, so it is finished once under it.
     *
     * @param  string  $reason  What could not be read, for the log.
     */
    private function finishUnderTheNewHandle(string $reason): string|SignInRefusal
    {
        $this->log->warning('The answer to a password came with a new handle and could not be read, so the sign-in is finished under that handle once', ['reason' => $reason]);
        $finished = $this->finish();

        return $finished === SignInRefusal::NotSignedIn ? SignInRefusal::AnswerLost : $finished;
    }

    /**
     * The server answered that the browser of this handle is not signed in: note it, so no silent finish
     * asks about it again.
     *
     * @param  string  $handle  The handle the code was asked for.
     */
    private function notSignedIn(#[\SensitiveParameter] string $handle): SignInRefusal
    {
        $this->store->noteHandleNotSignedIn(self::digestOf($handle));

        return SignInRefusal::NotSignedIn;
    }

    /**
     * The digest of a handle as the session keeps it, which gives nothing of the handle away.
     *
     * @param  string  $handle  The handle.
     */
    private static function digestOf(#[\SensitiveParameter] string $handle): string
    {
        return hash('sha256', $handle);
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
