<?php

declare(strict_types=1);

namespace App\Services\SecondFactorPages;

use App\Enums\Catalogue\RefusalCode;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\Refusal;
use App\Support\SecondFactor\NewAuthenticator;
use App\Support\SecondFactorPages\AuthenticatorSetUpOutcome;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\WaitingSetUp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * An authenticator app set up, on the server's own pages and through a first-party frontend alike
 * (docs/design.md SEC-2, SEC-59, R128, R270, API-13): the one home of its steps, which the pages' factors
 * and app pages and the operations beginAuthenticatorSetUp and confirmAuthenticatorSetUp all call. It is
 * begun once the reauthentication for it was given, and confirmed in the same browser, for the same sign-in session,
 * while the set-up waits there ({@see WaitingSetUp}).
 *
 * Beginning makes the app's new secret and notes it in the browser's session with whether the person had
 * a second factor then, replacing any set-up of either type that waited. Confirming takes the first code
 * the app makes: the second factor part counts it as an answer before it checks it, outside any
 * transaction, and stores the app with the person's new recovery codes in a transaction of its own.
 *
 * A confirm whose set-up a newer one replaced, one for which none waits, and one begun on the password
 * alone by a person who has a second factor now, read under their lock, are each answered not found, and
 * the set-up is begun again (SEC-59). A wrong code leaves the set-up waiting, with the seconds of any wait
 * after too many wrong answers. The same confirm pressed again once it went through, in the same browser
 * and sign-in session while the set-up would still have waited, is answered as the first with the app it
 * stored, checking and counting nothing (R128); the recovery codes are answered once, to the first press,
 * and never kept for an operation. An outcome carries the address a page goes to beside what an operation
 * answers ({@see AuthenticatorSetUpOutcome}); the return addresses, and the codes a page keeps to show
 * once, stay the page's. It keeps no state and is made anew for each request.
 */
final readonly class AuthenticatorSetUpFlows
{
    /** Where the note of a confirm that went through is kept in the browser's session. */
    private const string CONFIRMED_KEY = 'secondFactorPages.authenticatorConfirmed';

    /** What a person whose set-up no longer waits is told. */
    public const string NOT_WAITING = 'That set-up is no longer waiting. Begin setting up the app again.';

    /** What a person whose set-up began before they had a second factor, and who has one now, is told. */
    public const string BEGUN_WITHOUT_FACTOR = 'You have set up a second factor since this set-up began. Begin setting up the app again.';

    /**
     * @param  SecondFactorService  $factors  Makes the secret, and stores the app.
     * @param  WrongAnswers  $wrongAnswers  How long a wait after too many wrong answers still runs.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private SecondFactorService $factors,
        private WrongAnswers $wrongAnswers,
        private ClockInterface $clock,
    ) {}

    /**
     * Begin a set-up in the browser the request names, for the sign-in session it is signed in to: the
     * app's new secret, noted there with whether the person has a second factor now. A set-up that waited
     * there before, of either type, is replaced.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SignInSession  $session  The sign-in session the browser is signed in to.
     */
    public function begin(Request $request, SignInSession $session): NewAuthenticator
    {
        $new = $this->factors->newAuthenticator($session->signedInPerson());
        WaitingSetUp::authenticator($request->session(), $session, $new, $this->factors->isSetUp($session->signedInPerson()), $this->now());

        return $new;
    }

    /**
     * Confirm the app that waits with its first code, and say where a page goes next.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SignInSession  $session  The sign-in session the browser is signed in to.
     * @param  string  $setUpId  The set-up the form or the call names.
     * @param  string  $name  What the person calls the app.
     * @param  string  $code  The code the app made, as typed.
     * @return AuthenticatorSetUpOutcome Confirmed; pressed again; not waiting, the set-up named replaced by
     *                                   a newer one or none waiting, with code `notFound`; the factor to be
     *                                   given first, for a set-up begun on the password alone by a person
     *                                   who has one now, with code `notFound`; or refused, `invalidArgument`
     *                                   naming `name` or `code`, or `overLimit` with the seconds to wait.
     *
     * @throws \LogicException When a transaction is open, since the code is counted before one, or when
     *                         the app just stored cannot be read back.
     */
    public function confirm(Request $request, SignInSession $session, string $setUpId, string $name, #[\SensitiveParameter] string $code): AuthenticatorSetUpOutcome
    {
        $browser = $request->session();
        $now = $this->now();
        $again = $this->confirmedBefore($request, $session, $setUpId);
        if ($again !== null) {
            return $again;
        }
        $other = WaitingSetUp::otherThan($browser, $session, $setUpId, $now);
        if ($other !== null) {
            return AuthenticatorSetUpOutcome::notWaiting(self::notWaiting($other === SecondFactorPagesAddresses::FACTORS ? self::NOT_WAITING : WaitingSetUp::REPLACED), $other, $other === SecondFactorPagesAddresses::FACTORS ? null : WaitingSetUp::REPLACED);
        }
        $hadSecondFactor = ! WaitingSetUp::begunWithoutSecondFactor($browser, $session, $now);
        $waiting = WaitingSetUp::authenticatorOf($browser, $session, $now);
        if ($waiting === null) {
            return AuthenticatorSetUpOutcome::notWaiting(self::notWaiting(self::NOT_WAITING), SecondFactorPagesAddresses::FACTORS, null);
        }
        $setUp = $this->factors->setUpAuthenticator($session->signedInPerson(), $name, $waiting->secret, $code, $session, $hadSecondFactor);
        if ($setUp instanceof Refusal && $setUp->code === RefusalCode::ReauthenticationNeeded) {
            WaitingSetUp::forget($browser);

            return AuthenticatorSetUpOutcome::factorFirst(self::notWaiting(self::BEGUN_WITHOUT_FACTOR));
        }
        if ($setUp instanceof Refusal) {
            return AuthenticatorSetUpOutcome::wrong($setUp, $this->wrongAnswers->waitOf($setUp, $session->signedInPerson(), $session));
        }
        WaitingSetUp::forget($browser);
        $authenticator = $this->factors->findAuthenticator($session->signedInPerson(), $setUp->id->value) ?? throw new \LogicException('The app just stored is read back.');
        $browser->put(self::CONFIRMED_KEY, [
            'session' => $session->public_id,
            'setUp' => $setUpId,
            'authenticator' => $authenticator->public_id,
            'until' => $now->addSeconds(WaitingSetUp::LIFE_SECONDS)->getTimestamp(),
        ]);

        return AuthenticatorSetUpOutcome::confirmed($authenticator, $setUp, ! $hadSecondFactor);
    }

    /**
     * The answer to a confirm of a set-up this browser's sign-in session confirmed already, while no
     * set-up waits for it and the set-up would still have waited; null otherwise.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SignInSession  $session  The sign-in session the browser is signed in to.
     * @param  string  $setUpId  The set-up the press names.
     */
    private function confirmedBefore(Request $request, SignInSession $session, string $setUpId): ?AuthenticatorSetUpOutcome
    {
        $browser = $request->session();
        $kept = $browser->get(self::CONFIRMED_KEY);
        if (! is_array($kept) || ($kept['session'] ?? null) !== $session->public_id || ($kept['setUp'] ?? null) !== $setUpId
            || ! is_int($kept['until'] ?? null) || $this->now()->getTimestamp() >= $kept['until']
            || WaitingSetUp::idOf($browser, $session, $this->now()) !== null || ! is_string($kept['authenticator'] ?? null)) {
            return null;
        }
        $authenticator = $this->factors->findAuthenticator($session->signedInPerson(), $kept['authenticator']);

        return $authenticator === null ? null : AuthenticatorSetUpOutcome::pressedAgain($authenticator);
    }

    /**
     * The refusal of a confirm for which no set-up waits: not found, as the set-up is a thing the browser
     * no longer holds, and begun again.
     *
     * @param  string  $words  What the person is told.
     */
    private static function notWaiting(string $words): Refusal
    {
        return new Refusal(RefusalCode::NotFound, $words, 'No set-up of an authenticator app waits under this setUpId for this browser and sign-in session: none was begun, it ran out, a newer one replaced it, or it began before the person had the second factor they have now. Begin it again with beginAuthenticatorSetUp.');
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
