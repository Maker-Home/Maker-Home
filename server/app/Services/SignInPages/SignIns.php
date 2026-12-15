<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Api\AddressDetails;
use App\Support\Database\TransactionTry;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesUrls;
use Carbon\CarbonImmutable;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Where a browser goes once a person has proven a factor on the sign-in pages, and the browser's sign-in
 * (docs/design.md API-13, API-14, SEC-2, SEC-20, SEC-21, D167): the one place the pages sign a browser
 * in or out.
 *
 * Once a password or an emailed link has proven the person, the step after the first factor is asked:
 * where it names a page, the sign-in in progress is kept in the browser's session and the browser goes
 * there, and nothing is signed in. Otherwise the browser's sign-in session is started with that factor
 * and the pages' session guard signs it in, which gives the browser a new session id; a sign-in session
 * the browser held before is ended, and the browser keeps a fingerprint of the address it signed in
 * with ({@see KnownBrowsers}), even once it signs out. A browser that had not signed in with that
 * address before announces `signIn.newDevice`, which tells the person (MSG-2), in the transaction that
 * starts the session. The browser then goes back where it was sent from, which is the authorization
 * address when a client sent it, or else to the security page; but a person who holds a role and has
 * no second factor is led first to set one up, since the role's powers are live only with one (SEC-2),
 * and the address they were sent from is kept by the step for that set-up's end, for that sign-in
 * session and a few minutes.
 */
final readonly class SignIns
{
    /** The longest device text kept. */
    private const int DEVICE_LENGTH = 200;

    /** Where Laravel keeps the address a browser was sent to the pages from. */
    public const string INTENDED = 'url.intended';

    /**
     * The request attribute that holds what a browser says it is, as a first-party frontend stated it
     * for the browser it calls for: a string, set by the step that passes such a call.
     */
    public const string CALLER_DEVICE = 'mh.callerDevice';

    /** The name of the pages' guard, in config/auth.php. */
    public const string GUARD = 'signIn';

    /**
     * @param  SignInSessionRepository  $sessions  Starts and ends sign-in sessions.
     * @param  SecondFactorStep  $secondFactor  The step after the first factor.
     * @param  AuthFactory  $auth  Laravel's guards.
     * @param  ClockInterface  $clock  The time now.
     * @param  SignInAddressRepository  $signInAddresses  The address a browser signs in with, to know it again.
     * @param  KnownBrowsers  $known  What a browser has signed in as.
     * @param  HookAnnouncer  $hooks  Announces a sign-in from a new device.
     * @param  ConnectionResolverInterface  $connections  The transaction a session is started and announced in. Its default connection is asked at each call.
     * @param  TransactionTry  $tries  The try of an API write open now, marked by a sign-out made in it.
     */
    public function __construct(
        private SignInSessionRepository $sessions,
        private SecondFactorStep $secondFactor,
        private AuthFactory $auth,
        private ClockInterface $clock,
        private SignInAddressRepository $signInAddresses,
        private KnownBrowsers $known,
        private HookAnnouncer $hooks,
        private ConnectionResolverInterface $connections,
        private TransactionTry $tries,
    ) {}

    /**
     * Go on from a first factor proven: the address to send the browser to ({@see firstFactor()}).
     *
     * @param  Request  $request  The page's request, with its browser session.
     * @param  Person  $person  The person proven, who may sign in.
     * @param  SignInFactor  $factor  A password or an emailed link.
     */
    public function afterFirstFactor(Request $request, Person $person, SignInFactor $factor): string
    {
        return $this->firstFactor($request, $person, $factor)->next;
    }

    /**
     * Go on from a first factor proven, for a page and an operation alike: where the person has a second
     * factor, the sign-in in progress is kept in the browser's session and the step comes next, with
     * nothing signed in; otherwise the browser is signed in with that factor, and goes where it was on its
     * way to, or first to set up a second factor where the person holds a role and has none.
     *
     * @param  Request  $request  The request, with its browser session.
     * @param  Person  $person  The person proven, who may sign in.
     * @param  SignInFactor  $factor  A password or an emailed link.
     */
    public function firstFactor(Request $request, Person $person, SignInFactor $factor): SignInOutcome
    {
        $inProgress = new SignInInProgress($person->publicId(), $factor, CarbonImmutable::instance($this->clock->now())->utc());
        $step = $this->secondFactor->getSignInStep($inProgress);
        if ($step !== null) {
            $inProgress->keepIn($request->session());

            return new SignInOutcome(FrontendSignInState::SecondFactorNeeded, $step);
        }
        SignInInProgress::forget($request->session());
        $session = $this->connections->connection()->transaction(function () use ($request, $person, $factor): SignInSession {
            $session = $this->sessions->start($person, $factor, $this->deviceOf($request), AddressDetails::of($request)->callerAddress());
            $this->signIn($request, $session);

            return $session;
        });
        $next = $this->returnUrl($request);
        $setUp = $this->secondFactor->getSetUpStep($person);
        if ($setUp === null) {
            return new SignInOutcome(FrontendSignInState::SignedIn, $next);
        }
        if ($next !== SignInPagesUrls::SECURITY) {
            $this->secondFactor->storeSetUpReturn($session, $next);
        }

        return new SignInOutcome(FrontendSignInState::SignedIn, $setUp);
    }

    /**
     * Start the browser's sign-in session with a factor that stands for both, a passkey that signed the
     * person in by itself (SEC-70), and sign the browser in, in the caller's transaction where one is open:
     * no second factor is asked and no one is led to set one up, since the factor is one.
     *
     * @param  Request  $request  The request, with its browser session.
     * @param  Person  $person  The person proven, who may sign in.
     * @param  SignInFactor  $factor  A second factor that signed the person in by itself.
     *
     * @throws \LogicException For a factor that is not a second factor.
     */
    public function startWith(Request $request, Person $person, SignInFactor $factor): SignInSession
    {
        if (! $factor->isSecondFactor()) {
            throw new \LogicException('Only a second factor signs a person in by itself.');
        }

        return $this->connections->connection()->transaction(function () use ($request, $person, $factor): SignInSession {
            $session = $this->sessions->start($person, $factor, $this->deviceOf($request), AddressDetails::of($request)->callerAddress());
            $this->signIn($request, $session);

            return $session;
        });
    }

    /**
     * Go on from a password just checked on a development machine ({@see DevelopmentSignIns}), for a page
     * and an operation alike: the browser's sign-in session, started with the password and recording the
     * development sign-in, which stands for the second factor there, whether or not the person has one set
     * up; no second factor is asked and no one is led to set one up; signed in, and on to where it was on
     * its way.
     *
     * @param  Request  $request  The request, with its browser session.
     * @param  Person  $person  The person whose password was just checked, who may sign in.
     */
    public function developmentSignIn(Request $request, Person $person): SignInOutcome
    {
        SignInInProgress::forget($request->session());
        $this->connections->connection()->transaction(function () use ($request, $person): void {
            $session = $this->sessions->start($person, SignInFactor::Password, $this->deviceOf($request), AddressDetails::of($request)->callerAddress());
            $this->signIn($request, $this->sessions->verifyFactor($session, SignInFactor::DevelopmentSignIn));
        });

        return new SignInOutcome(FrontendSignInState::SignedIn, $this->returnUrl($request));
    }

    /**
     * Sign a browser in with a sign-in session, ending the one it held before. A browser new to the
     * address announces it in the caller's transaction, which a caller that starts the session opens
     * around both, so no sign-in from a new browser is kept unannounced (MSG-2).
     *
     * @param  Request  $request  The page's request.
     * @param  SignInSession  $session  The session just started.
     */
    public function signIn(Request $request, SignInSession $session): void
    {
        $previous = $this->current();
        if ($previous !== null && $previous->id !== $session->id) {
            $this->sessions->end($previous, SignInSessionEnd::SignedOut);
        }
        $this->guard()->login($session);
        $request->session()->regenerateToken();
        $address = $this->signInAddresses->findForPerson($session->signedInPerson())?->value;
        if ($address === null) {
            return;
        }
        if (! $this->known->hasSignedInAs($request, $address)) {
            $this->connections->connection()->transaction(function () use ($session): void {
                $this->hooks->announce(HookName::SignInNewDevice, ['personId' => $session->signedInPerson()->public_id]);
            });
        }
        $this->known->remember($request->session(), $address);
    }

    /**
     * Sign a browser in again to the sign-in session a press it made moments ago started, when that
     * session is still live and the browser is not signed in to it already (R96). The browser is known to
     * have signed in with that session's address, since the first press did, even where it came with a
     * browser session the first press ended.
     *
     * @param  Request  $request  The page's request.
     * @param  ?int  $sessionKey  The row key of the session the first press started; null when it started none.
     * @return bool Whether the browser is signed in to that session now.
     */
    public function signInAgain(Request $request, ?int $sessionKey): bool
    {
        $session = $sessionKey === null ? null : $this->sessions->findByRowKey($sessionKey);
        if ($session === null || ! $this->sessions->isLive($session)) {
            return false;
        }
        if ($this->current()?->id !== $session->id) {
            $this->guard()->login($session);
            $request->session()->regenerateToken();
        }
        $address = $this->signInAddresses->findForPerson($session->signedInPerson())?->value;
        if ($address !== null) {
            $this->known->remember($request->session(), $address);
        }

        return true;
    }

    /**
     * Note that this browser, signed in as a person, is known to their sign-in address as it is now, before
     * a guess at their password is counted on a signed-in page: a browser that changed the address is
     * then counted apart from strangers at the new one, as at the old (SEC-20, SEC-63).
     *
     * @param  Request  $request  The page's request, with its browser session.
     * @param  Person  $person  The person the browser is signed in as.
     */
    public function knowAsSignedIn(Request $request, Person $person): void
    {
        $address = $this->signInAddresses->findForPerson($person)?->value;
        if ($address !== null) {
            $this->known->remember($request->session(), $address);
        }
    }

    /**
     * Sign the browser out: end its sign-in session and start its browser session afresh. The browser's session
     * and Laravel's guard are changed in memory, which a rollback does not undo, so the try of an API write this is
     * done in is never run again (API-28): a second would find the browser signed out and end nothing.
     *
     * @param  Request  $request  The page's request.
     */
    public function signOut(Request $request): void
    {
        $this->tries->markUnrepeatable();
        $session = $this->current();
        if ($session !== null) {
            $this->sessions->end($session, SignInSessionEnd::SignedOut);
        }
        $carried = $this->known->carried($request->session());
        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $this->known->carryInto($request->session(), $carried);
    }

    /**
     * The browser's live sign-in session, with its person; null when it is not signed in.
     */
    public function current(): ?SignInSession
    {
        $session = $this->guard()->user();

        return $session instanceof SignInSession ? $session : null;
    }

    /**
     * Where the browser goes once signed in: the address the pages were sent from, when it is the
     * authorization address or another sign-in page, or else the security page.
     *
     * @param  Request  $request  The page's request.
     */
    public function returnUrl(Request $request): string
    {
        $intended = $request->session()->pull(self::INTENDED);
        if (is_string($intended)) {
            $path = (string) parse_url($intended, PHP_URL_PATH);
            $host = parse_url($intended, PHP_URL_HOST);
            if (($host === null || $host === $request->getHost()) && ($path === '/oauth/authorize' || str_starts_with($path, SignInPagesUrls::SIGN_IN.'/'))) {
                $query = parse_url($intended, PHP_URL_QUERY);

                return $path.(is_string($query) ? '?'.$query : '');
            }
        }

        return SignInPagesUrls::SECURITY;
    }

    /**
     * A few words naming the device and browser, cut short: what the browser says it is, as a first-party
     * frontend states it for the browser it calls for ({@see CALLER_DEVICE}), or else as the browser says
     * it to the pages itself. On a call that came through the first-party step the request's own
     * User-Agent is the frontend's server and is never read: a browser the frontend stated nothing for is
     * one that did not say what it is. Shown to the person as text, and used for nothing else.
     *
     * @param  Request  $request  The request.
     */
    public function deviceOf(Request $request): string
    {
        $stated = $request->attributes->get(self::CALLER_DEVICE);
        $throughFrontend = FirstPartyCall::isFirstParty($request);
        $agent = trim(is_string($stated) ? $stated : ($throughFrontend ? '' : (string) $request->userAgent()));

        return $agent === '' ? 'A browser that did not say what it is' : mb_substr($agent, 0, self::DEVICE_LENGTH);
    }

    /**
     * The pages' session guard.
     *
     * @throws \LogicException When the guard is not a session guard.
     */
    private function guard(): SessionGuard
    {
        $guard = $this->auth->guard(self::GUARD);
        if (! $guard instanceof SessionGuard) {
            throw new \LogicException('The sign-in pages\' guard is a session guard.');
        }

        return $guard;
    }
}
