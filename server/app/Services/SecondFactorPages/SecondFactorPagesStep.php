<?php

declare(strict_types=1);

namespace App\Services\SecondFactorPages;

use App\Contracts\Events\Teaching;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\Permissions\RoleGrantReader;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Refusal;
use App\Support\SecondFactorPages\ChangeReauthentication;
use App\Support\SecondFactorPages\LinkReauthentication;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\SetUpReturn;
use App\Support\SignInPages\SignInInProgress;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Session\SessionManager;
use Psr\Clock\ClockInterface;

/**
 * The step after the first factor (docs/design.md SEC-2, SEC-21, SEC-59, API-13, D117): the one real
 * answer to {@see SecondFactorStep}, over the second factor part's checks.
 *
 * A person who has a second factor set up is sent to the step's page for a sign-in, for a reauthentication
 * and before a change on the security page; one who has none needs no step. On a development machine no
 * one is asked for a second factor, nor led to set one up, whether or not they have one set up: there
 * every one of those answers nowhere, as {@see DevelopmentSignIns} decides (OPS-37). A sign-in in progress is
 * finished only here: the person's answer is checked for them, and the browser's sign-in session is
 * started with the first factor and proven with the second in the same transaction, so no session exists
 * for them until both are given. A sign-in in progress waits a few minutes for its second factor and is
 * then refused. A reauthentication is given on the session that asked for it, proven there with the second
 * factor, and only by the browser the pages' guard holds for that session. A second factor given for a
 * change is kept in the browser's session for that one change ({@see ChangeReauthentication}), which uses it up; one
 * given before a set-up or reset link sets a password is kept there for that link ({@see LinkReauthentication}), and
 * the sign-in the link then finishes starts with both factors.
 *
 * A check counts and claims before any transaction opens ({@see SecondFactorChecks}), so an answer is
 * checked first and only then is the transaction opened that starts the session; the sign-in step's flow
 * ({@see StepFlows}) opens it around the finish and the browser's sign-in, and the finish takes the person's lock on their
 * factors in it and reads again under the lock whether they still have one.
 */
final readonly class SecondFactorPagesStep implements SecondFactorStep
{
    /** How long a sign-in in progress waits for its second factor, in seconds. */
    public const int SIGN_IN_WAITS_SECONDS = 600;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a sign-in is finished in. Its default connection is asked at each call.
     * @param  PersonRepository  $people  Finds the person of a sign-in in progress.
     * @param  SignInAccounts  $accounts  Whether they may sign in.
     * @param  SecondFactorStates  $factors  Whether a person has a second factor set up.
     * @param  SecondFactorService  $factorChanges  Takes the person's lock on their factors at the finish.
     * @param  SecondFactorChecks  $checks  Checks an answer.
     * @param  SignInSessionRepository  $sessions  Starts and proves the sign-in session.
     * @param  ReauthenticationRepository  $reauthentications  Gives a reauthentication.
     * @param  RoleGrantReader  $holdings  Whether a person holds a role.
     * @param  Teaching  $teaching  Whether a person teaches a class.
     * @param  SessionManager  $browser  The browser's session on the sign-in pages, where a reauthentication for a change is kept.
     * @param  ClockInterface  $clock  The time now.
     * @param  DevelopmentSignIns  $development  Whether the second factor is stood in for here.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PersonRepository $people,
        private SignInAccounts $accounts,
        private SecondFactorStates $factors,
        private SecondFactorService $factorChanges,
        private SecondFactorChecks $checks,
        private SignInSessionRepository $sessions,
        private ReauthenticationRepository $reauthentications,
        private RoleGrantReader $holdings,
        private Teaching $teaching,
        private SessionManager $browser,
        private ClockInterface $clock,
        private DevelopmentSignIns $development,
    ) {}

    /**
     * The step's page for a person who has a second factor; nowhere for one who has none, and nowhere on a
     * development machine.
     *
     * @param  SignInInProgress  $signIn  The sign-in in progress.
     */
    #[\Override]
    public function getSignInStep(SignInInProgress $signIn): ?string
    {
        if ($this->development->standsInForSecondFactor()) {
            return null;
        }
        $person = $this->people->find($signIn->personId->value);

        return $person !== null && ! $this->factors->isSetUp($person) ? null : SecondFactorPagesAddresses::SIGN_IN_STEP;
    }

    /**
     * The step's page for the reauthentication, for a person who has a second factor; nowhere for one who has
     * none, and nowhere on a development machine, so the password proves them there.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication asked for.
     */
    #[\Override]
    public function getReauthenticationStep(Reauthentication $reauthentication): ?string
    {
        if ($this->development->standsInForSecondFactor()) {
            return null;
        }
        $person = SignInSession::query()->whereKey($reauthentication->sign_in_session_id)->first()?->signedInPerson();

        return $person instanceof Person && ! $person->isMerged() && ! $this->factors->isSetUp($person)
            ? null
            : SecondFactorPagesAddresses::REAUTHENTICATION_STEP.$reauthentication->public_id;
    }

    /**
     * The step's page before a change, for a person who has a second factor and has not just given it in
     * this browser for this change, the change noted for the page to name; nowhere otherwise, the reauthentication
     * kept for the change being used up, and nowhere on a development machine.
     *
     * @param  SignInSession  $session  The browser's live sign-in session.
     * @param  string  $change  The address of the form that makes the change.
     */
    #[\Override]
    public function getChangeStep(SignInSession $session, string $change): ?string
    {
        $person = $session->signedInPerson();
        if ($this->development->standsInForSecondFactor() || (! $person->isMerged() && ! $this->factors->isSetUp($person))) {
            return null;
        }
        $browser = $this->browser->driver();
        if (ChangeReauthentication::take($browser, $session, $change, $this->now())) {
            return null;
        }
        ChangeReauthentication::ask($browser, $session, $change, $this->now());

        return SecondFactorPagesAddresses::CHANGE_STEP;
    }

    /**
     * The step's page before a set-up or reset link sets a password, for a person who has a second factor
     * and has not just given it in this browser for this link; nowhere otherwise, and nowhere on a
     * development machine.
     *
     * @param  SignInLink  $link  The link the browser opened.
     */
    #[\Override]
    public function getLinkStep(SignInLink $link): ?string
    {
        if ($this->development->standsInForSecondFactor()) {
            return null;
        }
        $person = $this->accounts->byKey($link->person_id);
        if ($person !== null && ! $this->factors->isSetUp($person)) {
            return null;
        }

        return LinkReauthentication::kept($this->browser->driver(), $link, $this->now()) !== null ? null : SecondFactorPagesAddresses::LINK_STEP;
    }

    /**
     * The second factor given in this browser for a link, used up.
     *
     * @param  SignInLink  $link  The link the browser opened.
     */
    #[\Override]
    public function pullLinkReauthentication(SignInLink $link): ?SignInFactor
    {
        return LinkReauthentication::take($this->browser->driver(), $link, $this->now());
    }

    /**
     * Whether a second factor is kept in this browser for a link, left in place.
     *
     * @param  SignInLink  $link  The link the browser opened.
     */
    public function linkReauthenticationKept(SignInLink $link): bool
    {
        return LinkReauthentication::kept($this->browser->driver(), $link, $this->now()) !== null;
    }

    /**
     * Keep in this browser the second factor a person gave for a link, for a few minutes.
     *
     * @param  SignInLink  $link  The link the browser opened.
     * @param  SignInFactor  $secondFactor  The second factor proven.
     */
    public function keepLinkReauthentication(SignInLink $link, SignInFactor $secondFactor): void
    {
        LinkReauthentication::keep($this->browser->driver(), $link, $secondFactor, $this->now());
    }

    /**
     * The page of a person's second factors, for one who holds a permission through a role or a
     * certification, or teaches a class, and has none (SEC-2). A certification that carries nothing leads
     * nobody there, and nobody is led there on a development machine.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getSetUpStep(Person $person): ?string
    {
        return ! $this->development->standsInForSecondFactor() && ! $this->factors->isSetUp($person) && ($this->holdings->of($person->id)->holdsAnySource() || $this->teaching->isInstructor($person)) ? SecondFactorPagesAddresses::FACTORS : null;
    }

    /**
     * Keep in this browser where the person goes once their first second factor is set up.
     *
     * @param  SignInSession  $session  The sign-in session the browser was just signed in to.
     * @param  string  $address  An address on the sign-in pages, with its query.
     */
    #[\Override]
    public function storeSetUpReturn(SignInSession $session, string $address): void
    {
        SetUpReturn::keep($this->browser->driver(), $session, $address, $this->now());
    }

    /**
     * Start the browser's sign-in session with both factors, once the second is proven.
     *
     * @param  SignInInProgress  $signIn  The sign-in the first factor began.
     * @param  SignInFactor  $secondFactor  The second factor proven.
     * @param  string  $device  The device and browser.
     * @param  string  $address  The caller's address.
     * @return SignInSession|Refusal A refusal with code `noCredential` when the sign-in has waited too long,
     *                               its person may no longer sign in, or their factors were reset: whether
     *                               they still have one is read again under their lock, in the transaction
     *                               that starts the session, so a reset that commits first ends it here.
     *
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     * @throws \LogicException For a factor that is not a second factor.
     */
    #[\Override]
    public function finishSignIn(SignInInProgress $signIn, SignInFactor $secondFactor, string $device, string $address): SignInSession|Refusal
    {
        if (! $secondFactor->isSecondFactor()) {
            throw new \LogicException('A sign-in is finished with a second factor.');
        }
        $person = $this->personSigningIn($signIn);
        if ($person instanceof Refusal) {
            return $person;
        }

        return $this->connections->connection()->transaction(function () use ($person, $signIn, $secondFactor, $device, $address): SignInSession|Refusal {
            $this->factorChanges->lockFor($person);
            if (! $this->factors->isSetUp($person)) {
                return self::ranOut();
            }

            return $this->sessions->verifyFactor($this->sessions->start($person, $signIn->firstFactor, $device, $address), $secondFactor);
        });
    }

    /**
     * Give a reauthentication on the session that asked for it, with the second factor proven there, by the
     * browser signed in to that session.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication asked for, waiting to be given.
     * @param  SignInSession  $browser  The session the pages' guard holds for the browser.
     * @param  SignInFactor  $secondFactor  The second factor proven.
     * @return Reauthentication|Refusal A refusal with code `notFound` when the reauthentication no longer waits or the
     *                                  browser is not signed in to its session.
     *
     * @throws \LogicException For a factor that is not a second factor.
     */
    #[\Override]
    public function finishReauthentication(Reauthentication $reauthentication, SignInSession $browser, SignInFactor $secondFactor): Reauthentication|Refusal
    {
        if (! $secondFactor->isSecondFactor()) {
            throw new \LogicException('A reauthentication is finished here with a second factor.');
        }
        $session = $this->sessions->findLive($browser->public_id);
        if ($session === null || $session->id !== $reauthentication->sign_in_session_id) {
            return self::notWaiting();
        }

        return $this->reauthentications->grant($reauthentication, $session, $secondFactor);
    }

    /**
     * Check an answer, for a session or for a person signing in.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, or the person signing in.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's public-key credential as JSON.
     * @param  ?string  $ceremony  What the server kept of the passkey's challenge, for a passkey.
     * @return true|Refusal The check's own answer; for a passkey answered with no challenge kept, a refusal
     *                      with code `invalidArgument` naming `passkey`.
     */
    public function check(SignInSession|Person $prover, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony): true|Refusal
    {
        return match ($way) {
            SecondFactorType::AuthenticatorCode => $this->checks->checkCode($prover, $answer),
            SecondFactorType::RecoveryCode => $this->checks->checkRecoveryCode($prover, $answer),
            SecondFactorType::PasskeyOrSecurityKey => $ceremony === null
                ? SecondFactorService::wrongAnswer('passkey', 'That did not work. Try your passkey again.')
                : $this->checks->checkPasskey($prover, $ceremony, $answer),
        };
    }

    /**
     * The person of a sign-in in progress, while it waits, they may sign in and they still have a second
     * factor: one whose factors were reset meanwhile signs in again from the start.
     *
     * @param  SignInInProgress  $signIn  The sign-in in progress.
     * @return Person|Refusal A refusal with code `noCredential` otherwise.
     */
    public function personSigningIn(SignInInProgress $signIn): Person|Refusal
    {
        $found = $this->people->find($signIn->personId->value);
        $person = $found === null ? null : $this->accounts->byKey($found->id);
        if ($person === null || ! $this->factors->isSetUp($person) || ! $signIn->provenAt->addSeconds(self::SIGN_IN_WAITS_SECONDS)->greaterThan($this->now())) {
            return self::ranOut();
        }

        return $person;
    }

    /**
     * The refusal for a sign-in in progress that can no longer be finished.
     */
    private static function ranOut(): Refusal
    {
        return new Refusal(
            RefusalCode::NoCredential,
            'That sign-in has expired. Sign in again.',
            'A sign-in in progress is finished within its time, by a person who may still sign in.',
        );
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }

    /**
     * The refusal for a reauthentication that no longer waits.
     */
    private static function notWaiting(): Refusal
    {
        return new Refusal(RefusalCode::NotFound, 'That confirmation no longer works.', 'The reauthentication\'s sign-in session is not live, or is not the browser\'s.');
    }
}
