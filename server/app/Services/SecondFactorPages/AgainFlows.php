<?php

declare(strict_types=1);

namespace App\Services\SecondFactorPages;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\PasswordCheck;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\WrongAnswers;
use App\Services\SignIn\ClientService;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Services\SignInPages\PasswordChecks;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\SignIns;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SecondFactorPages\AgainOutcome;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SecondFactorPages\SetUpReturn;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The second factor given again (docs/design.md SEC-21, SEC-2, R127, R270): the one flow the server's
 * step page and a first-party frontend's operations both run, when a call was refused as
 * `secondFactorNeeded` because a role's powers lapsed. It answers an {@see AgainOutcome}: what is asked,
 * that it was given, or why not, and the page's next address beside it.
 *
 * It proves the sign-in session the browser is signed in to; a browser signed in to none is told that it
 * must sign in again. On the pages a client sent the browser with a return address it registered and its
 * state, kept in the browser's session ({@see AgainReturn}), and that way back is the page's gate: with
 * none waiting nothing is asked or proven, and once given the browser goes back by it. A call through a
 * first-party frontend (the request carries the frontend's address under
 * {@see Reauthenticating::FIRST_PARTY_ORIGIN}) has no way back, and nothing gates it but the sign-in.
 *
 * A right answer is recorded on the browser's sign-in session by the check, as on every step, and a
 * wrong one counted on that session's count (R98); a right one pressed twice within seconds is one answer
 * ({@see SecondPress}). A person who holds a role and has no second factor is told that one is to be set
 * up first, which proves it; one who holds no role and has none is asked nothing. On a development
 * machine no one is asked for a second factor: there, and only where {@see DevelopmentSignIns} says the
 * second factor is stood in for, the one way for every person is their password, whether or not they
 * have a second factor set up, and the password records the development sign-in on the session again,
 * which brings the powers back as the sign-in did.
 *
 * It keeps no state and is made anew for each request.
 */
final readonly class AgainFlows
{
    /** The step's name, under which a second press is noted and a passkey's challenge kept. */
    public const string STEP = 'again';

    /**
     * @param  SecondFactorPagesStep  $step  Checks the answer, recording it on the session.
     * @param  SecondFactorStep  $setUp  Whether a person who has no second factor must set one up.
     * @param  SecondFactorStates  $factors  Whether the person has a second factor.
     * @param  SecondFactorChecks  $checks  The ways a person can give it.
     * @param  SignIns  $signIns  The session the browser is signed in to.
     * @param  ClientService  $clients  The registered clients.
     * @param  DevelopmentSignIns  $development  Whether the second factor is stood in for here.
     * @param  PasswordChecks  $passwords  Checks the password given in its place, counting guesses.
     * @param  SignInAddressRepository  $signInAddresses  What a wrong password counts against.
     * @param  SignInSessionRepository  $sessions  Records the development sign-in again.
     * @param  ClockInterface  $clock  The time now.
     * @param  WrongAnswers  $wrongAnswers  How long a wait after too many wrong answers still runs.
     */
    public function __construct(
        private SecondFactorPagesStep $step,
        private SecondFactorStep $setUp,
        private SecondFactorStates $factors,
        private SecondFactorChecks $checks,
        private SignIns $signIns,
        private ClientService $clients,
        private DevelopmentSignIns $development,
        private PasswordChecks $passwords,
        private SignInAddressRepository $signInAddresses,
        private SignInSessionRepository $sessions,
        private ClockInterface $clock,
        private WrongAnswers $wrongAnswers,
    ) {}

    /**
     * Keep the way back a client sent the browser with, for the browser's sign-in session.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $clientId  The client's id.
     * @param  string  $returnAddress  The address it gave to come back to.
     * @param  string  $state  Its state.
     * @return ?AgainOutcome Null once it is kept; otherwise not found, for a client that is not registered
     *                       or an address it did not register exactly, and `signInNeeded`, back to the
     *                       client with that error, for a browser not signed in at the pages.
     */
    public function keepWayBack(Request $request, string $clientId, string $returnAddress, string $state): ?AgainOutcome
    {
        $client = $this->clients->find($clientId);
        if ($client === null || ! $client->isRegistered() || ! in_array($returnAddress, $client->redirect_uris, true)) {
            return AgainOutcome::onTo(StandardRefusals::notFound(), SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $browser = $this->signIns->current();
        if ($browser === null) {
            return AgainOutcome::onTo(self::signInNeeded(), AgainReturn::to($returnAddress, ['state' => $state, 'error' => RefusalCode::SignInNeeded->value]));
        }
        AgainReturn::keep($request->session(), $browser, $returnAddress, $state, $this->now());

        return null;
    }

    /**
     * What is asked of the browser's person.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return AgainOutcome `ask` with the ways, the password alone for anyone on a development machine;
     *                      `setUpDue`, on to the set-up, for a person who holds a role or teaches a class with no second factor;
     *                      nothing asked, back by the way back, for anyone else with none; or a refusal on
     *                      to the page that says a link does not work.
     */
    public function begin(Request $request): AgainOutcome
    {
        $gate = $this->gate($request);
        if ($gate instanceof AgainOutcome) {
            return $gate;
        }
        $person = $gate[0]->signedInPerson();
        if ($this->development->standsInForSecondFactor()) {
            return AgainOutcome::ask([AuthenticationWay::Password]);
        }
        if (! $this->factors->isSetUp($person)) {
            $setUp = $this->setUp->getSetUpStep($person);
            if ($setUp !== null) {
                return AgainOutcome::setUpDue($setUp);
            }
            SetUpReturn::forget($request->session());

            return AgainOutcome::nothingAsked($this->takeWayBack($request, $gate[0]));
        }

        return AgainOutcome::ask(array_map(static fn (SecondFactorType $way): AuthenticationWay => AuthenticationWay::from($way->value), $this->checks->listFactors($person)));
    }

    /**
     * Give the second factor again.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's credential as JSON.
     * @param  ?string  $ceremony  What the server kept of the passkey's challenge, for a passkey.
     * @return AgainOutcome Given, by the way back where there is one, also for a second press of a right
     *                      answer within seconds; the check's own refusal, back at the step; or a refusal
     *                      on to the page that says a link does not work.
     *
     * @throws \LogicException When a transaction is open, since a guess is counted outside any.
     */
    public function give(Request $request, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony): AgainOutcome
    {
        $browser = $this->signIns->current();
        if ($browser === null) {
            return AgainOutcome::onTo(self::signInNeeded(), SignInPagesAddresses::LINK_NOT_WORKING);
        }
        if (SecondPress::pressed($request->session(), self::STEP, $browser->public_id, $this->now())) {
            return AgainOutcome::given(SecondPress::recall($request->session(), self::STEP, $browser->public_id, $this->now()));
        }
        $gate = $this->gate($request);
        if ($gate instanceof AgainOutcome) {
            return $gate;
        }
        [$session, $back] = $gate;
        $checked = $this->step->check($session, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return AgainOutcome::back($checked, SecondFactorPagesAddresses::AGAIN, $this->wrongAnswers->waitOf($checked, $session->signedInPerson(), $session));
        }
        $this->takeWayBack($request, $session);
        SetUpReturn::forget($request->session());
        SecondPress::note($request->session(), self::STEP, $session->public_id, $back, $this->now());

        return AgainOutcome::given($back);
    }

    /**
     * The password on a development machine, in place of the second factor, which is stood in for there
     * ({@see DevelopmentSignIns}) whether or not the person has one set up.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $password  The password as typed.
     * @return AgainOutcome Given, by the way back where there is one; back at the form, `overLimit` while
     *                      guesses are held and `invalidArgument` naming `password` for a wrong password or a
     *                      right one shorter than the account now asks; or not found, on to the page that
     *                      says a link does not work, anywhere but a development machine.
     *
     * @throws \LogicException When a transaction is open, since a guess is counted outside any.
     */
    public function byPassword(Request $request, #[\SensitiveParameter] string $password): AgainOutcome
    {
        $gate = $this->gate($request);
        if ($gate instanceof AgainOutcome) {
            return $gate;
        }
        $session = $gate[0];
        $person = $session->signedInPerson();
        if (! $this->development->standsInForSecondFactor()) {
            return AgainOutcome::onTo(StandardRefusals::notFound(), SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $countedAs = $this->signInAddresses->findForPerson($person)->value ?? '';
        $checked = $this->passwords->check($request, $person, $countedAs, $password);
        if ($checked === PasswordCheck::Held) {
            $words = $this->passwords->heldWords($request, $countedAs);

            return AgainOutcome::back(new Refusal(RefusalCode::OverLimit, $words, 'Guesses at this person\'s password are held for now (SEC-20).', ['password' => $words]), SecondFactorPagesAddresses::AGAIN);
        }
        if ($checked === PasswordCheck::Wrong) {
            return AgainOutcome::back(StandardRefusals::invalidArgument(['password' => 'That is not your password.'], 'The password is not the person\'s.'), SecondFactorPagesAddresses::AGAIN);
        }
        if ($checked === PasswordCheck::TooShort) {
            return AgainOutcome::back(StandardRefusals::invalidArgument(['password' => PasswordChecks::TOO_SHORT], 'The password is shorter than the account now asks; a reset link sets a new one.'), SecondFactorPagesAddresses::AGAIN);
        }
        $this->sessions->verifyFactor($session, SignInFactor::DevelopmentSignIn);
        SetUpReturn::forget($request->session());

        return AgainOutcome::given($this->takeWayBack($request, $session));
    }

    /**
     * The browser's sign-in session and the way back, where the step may go on: on the pages only while a
     * way back a client sent waits for that session, through a first-party frontend with none.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @return AgainOutcome|array{0: SignInSession, 1: ?string} The session and the way back; otherwise a
     *                                                          refusal on to the page that says a link does not work.
     */
    private function gate(Request $request): AgainOutcome|array
    {
        $browser = $this->signIns->current();
        if ($browser === null) {
            return AgainOutcome::onTo(self::signInNeeded(), SignInPagesAddresses::LINK_NOT_WORKING);
        }
        if ($this->isFirstParty($request)) {
            return [$browser, null];
        }
        $back = AgainReturn::waiting($request->session(), $browser, $this->now());

        return $back === null ? AgainOutcome::onTo(StandardRefusals::notFound(), SignInPagesAddresses::LINK_NOT_WORKING) : [$browser, $back];
    }

    /**
     * Take out the way back a client sent, to use it; null through a first-party frontend, which has none.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     */
    private function takeWayBack(Request $request, SignInSession $session): ?string
    {
        return $this->isFirstParty($request) ? null : AgainReturn::take($request->session(), $session, $this->now());
    }

    /**
     * Whether the call came through a first-party frontend, whose step kept its address on the request.
     *
     * @param  Request  $request  The request.
     */
    private function isFirstParty(Request $request): bool
    {
        return $request->attributes->has(Reauthenticating::FIRST_PARTY_ORIGIN);
    }

    /**
     * The refusal for a browser not signed in at all.
     */
    private static function signInNeeded(): Refusal
    {
        return new Refusal(RefusalCode::SignInNeeded, 'Sign in again in this browser to continue.', 'The browser is not signed in to a live sign-in session (R91).');
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
