<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Api\AddressFacts;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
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
 * with ({@see KnownBrowsers}), even once it signs out. The browser then goes back where it was sent
 * from, which is the authorization address when a client sent it, or else to the security page.
 */
final readonly class SignIns
{
    /** The longest device text kept. */
    private const int DEVICE_LENGTH = 200;

    /** The name of the pages' guard, in config/auth.php. */
    public const string GUARD = 'signIn';

    /**
     * @param  SignInSessions  $sessions  Starts and ends sign-in sessions.
     * @param  SecondFactorStep  $secondFactor  The step after the first factor.
     * @param  AuthFactory  $auth  Laravel's guards.
     * @param  ClockInterface  $clock  The time now.
     * @param  SignInAddresses  $signInAddresses  The address a browser signs in with, to know it again.
     * @param  KnownBrowsers  $known  What a browser has signed in as.
     */
    public function __construct(
        private SignInSessions $sessions,
        private SecondFactorStep $secondFactor,
        private AuthFactory $auth,
        private ClockInterface $clock,
        private SignInAddresses $signInAddresses,
        private KnownBrowsers $known,
    ) {}

    /**
     * Go on from a first factor proven: the address to send the browser to.
     *
     * @param  Request  $request  The page's request, with its browser session.
     * @param  Person  $person  The person proven, who may sign in.
     * @param  SignInFactor  $factor  A password or an emailed link.
     */
    public function afterFirstFactor(Request $request, Person $person, SignInFactor $factor): string
    {
        $inProgress = new SignInInProgress($person->publicId(), $factor, CarbonImmutable::instance($this->clock->now())->utc());
        $step = $this->secondFactor->forSignIn($inProgress);
        if ($step !== null) {
            $inProgress->keepIn($request->session());

            return $step;
        }
        SignInInProgress::forget($request->session());
        $this->signIn($request, $this->sessions->start($person, $factor, $this->deviceOf($request), AddressFacts::of($request)->callerAddress()));

        return $this->returnAddress($request);
    }

    /**
     * Go on from the sample admin's password on a developer's machine ({@see DevelopmentSignIns}): the
     * browser's sign-in session, started with the password and recording the development sign-in, with no
     * second factor asked; the address to send the browser to.
     *
     * @param  Request  $request  The page's request, with its browser session.
     * @param  Person  $person  The sample admin, whose password was just checked.
     */
    public function afterDevelopmentSignIn(Request $request, Person $person): string
    {
        SignInInProgress::forget($request->session());
        $session = $this->sessions->start($person, SignInFactor::Password, $this->deviceOf($request), AddressFacts::of($request)->callerAddress());
        $this->signIn($request, $this->sessions->prove($session, SignInFactor::DevelopmentSignIn));

        return $this->returnAddress($request);
    }

    /**
     * Sign a browser in with a sign-in session, ending the one it held before.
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
        $address = $this->signInAddresses->of($session->person)?->value;
        if ($address !== null) {
            $this->known->remember($request->session(), $address);
        }
    }

    /**
     * Sign the browser out: end its sign-in session and start its browser session afresh.
     *
     * @param  Request  $request  The page's request.
     */
    public function signOut(Request $request): void
    {
        $session = $this->current();
        if ($session !== null) {
            $this->sessions->end($session, SignInSessionEnd::SignedOut);
        }
        $known = $this->known->kept($request->session());
        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(KnownBrowsers::SESSION_KEY, $known);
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
    public function returnAddress(Request $request): string
    {
        $intended = $request->session()->pull('url.intended');
        if (is_string($intended)) {
            $path = (string) parse_url($intended, PHP_URL_PATH);
            $host = parse_url($intended, PHP_URL_HOST);
            if (($host === null || $host === $request->getHost()) && ($path === '/oauth/authorize' || str_starts_with($path, SignInPagesAddresses::SIGN_IN.'/'))) {
                $query = parse_url($intended, PHP_URL_QUERY);

                return $path.(is_string($query) ? '?'.$query : '');
            }
        }

        return SignInPagesAddresses::SECURITY;
    }

    /**
     * A few words naming the device and browser: what the browser says it is, cut short.
     *
     * @param  Request  $request  The page's request.
     */
    public function deviceOf(Request $request): string
    {
        $agent = trim((string) $request->userAgent());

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
