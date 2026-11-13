<?php

declare(strict_types=1);

namespace App\Services\SecondFactorPages;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\FreshProofs;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\RoleHoldings;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Refusal;
use App\Support\SecondFactorPages\ChangeProof;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInInProgress;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Session\SessionManager;
use Psr\Clock\ClockInterface;

/**
 * The step after the first factor (docs/design.md SEC-2, SEC-21, SEC-59, API-13, D117): the one real
 * answer to {@see SecondFactorStep}, over the second factor part's checks.
 *
 * A person who has a second factor set up is sent to the step's page for a sign-in, for a fresh proof
 * and before a change on the security page; one who has none needs no step. A sign-in in progress is
 * finished only here: the person's answer is checked for them, and the browser's sign-in session is
 * started with the first factor and proven with the second in the same transaction, so no session exists
 * for them until both are given. A sign-in in progress waits a few minutes for its second factor and is
 * then refused. A fresh proof is given on the session that asked for it, proven there with the second
 * factor. A second factor given for a change is kept in the browser's session for that one change
 * ({@see ChangeProof}), which uses it up.
 */
final readonly class SecondFactorPagesStep implements SecondFactorStep
{
    /** How long a sign-in in progress waits for its second factor, in seconds. */
    public const int SIGN_IN_WAITS_SECONDS = 600;

    /**
     * @param  ConnectionInterface  $database  The transaction a sign-in is finished in.
     * @param  PersonRecords  $people  Finds the person of a sign-in in progress.
     * @param  SignInAccounts  $accounts  Whether they may sign in.
     * @param  SecondFactorStates  $factors  Whether a person has a second factor set up.
     * @param  SecondFactorChecks  $checks  Checks an answer.
     * @param  SignInSessions  $sessions  Starts and proves the sign-in session.
     * @param  FreshProofs  $proofs  Gives a fresh proof.
     * @param  RoleHoldings  $holdings  Whether a person holds a role.
     * @param  SessionManager  $browser  The browser's session on the sign-in pages, where a proof for a change is kept.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private PersonRecords $people,
        private SignInAccounts $accounts,
        private SecondFactorStates $factors,
        private SecondFactorChecks $checks,
        private SignInSessions $sessions,
        private FreshProofs $proofs,
        private RoleHoldings $holdings,
        private SessionManager $browser,
        private ClockInterface $clock,
    ) {}

    /**
     * The step's page for a person who has a second factor; nowhere for one who has none.
     *
     * @param  SignInInProgress  $signIn  The sign-in in progress.
     */
    #[\Override]
    public function forSignIn(SignInInProgress $signIn): ?string
    {
        $person = $this->people->find($signIn->personId->value);

        return $person !== null && ! $this->factors->isSetUp($person) ? null : SecondFactorPagesAddresses::SIGN_IN_STEP;
    }

    /**
     * The step's page for the proof, for a person who has a second factor; nowhere for one who has none.
     *
     * @param  FreshProof  $proof  The proof asked for.
     */
    #[\Override]
    public function forProof(FreshProof $proof): ?string
    {
        $person = SignInSession::query()->whereKey($proof->sign_in_session_id)->first()?->person;

        return $person instanceof Person && ! $person->isMerged() && ! $this->factors->isSetUp($person)
            ? null
            : SecondFactorPagesAddresses::PROOF_STEP.$proof->public_id;
    }

    /**
     * The step's page before a change, for a person who has a second factor and has not just given it in
     * this browser for this change; nowhere otherwise, the proof kept for the change being used up.
     *
     * @param  SignInSession  $session  The browser's live sign-in session.
     */
    #[\Override]
    public function forChange(SignInSession $session): ?string
    {
        $person = $session->person;
        if (! $person->isMerged() && ! $this->factors->isSetUp($person)) {
            return null;
        }

        return ChangeProof::take($this->browser->driver(), $session, $this->now()) ? null : SecondFactorPagesAddresses::CHANGE_STEP;
    }

    /**
     * The page of a person's second factors, for one who holds a role and has none.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function forSetUp(Person $person): ?string
    {
        return $this->holdings->of($person->id)->roles !== [] && ! $this->factors->isSetUp($person) ? SecondFactorPagesAddresses::FACTORS : null;
    }

    /**
     * Start the browser's sign-in session with both factors, once the second is proven.
     *
     * @param  SignInInProgress  $signIn  The sign-in the first factor began.
     * @param  SignInFactor  $secondFactor  The second factor proven.
     * @param  string  $device  The device and browser.
     * @param  string  $address  The caller's address.
     * @return SignInSession|Refusal A refusal with code `noCredential` when the sign-in has waited too long
     *                               or its person may no longer sign in.
     *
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

        return $this->database->transaction(fn (): SignInSession => $this->sessions->prove(
            $this->sessions->start($person, $signIn->firstFactor, $device, $address),
            $secondFactor,
        ));
    }

    /**
     * Give a fresh proof on the session that asked for it, with the second factor proven there.
     *
     * @param  FreshProof  $proof  The proof asked for, waiting to be given.
     * @param  SignInFactor  $secondFactor  The second factor proven.
     * @return FreshProof|Refusal A refusal with code `notFound` when the proof no longer waits.
     *
     * @throws \LogicException For a factor that is not a second factor.
     */
    #[\Override]
    public function finishProof(FreshProof $proof, SignInFactor $secondFactor): FreshProof|Refusal
    {
        if (! $secondFactor->isSecondFactor()) {
            throw new \LogicException('A proof is finished here with a second factor.');
        }
        $session = $this->sessions->live((string) SignInSession::query()->whereKey($proof->sign_in_session_id)->value('public_id'));
        if ($session === null) {
            return self::notWaiting();
        }

        return $this->proofs->give($proof, $session, $secondFactor);
    }

    /**
     * Check an answer and finish a sign-in in progress with it, in one transaction: the browser's
     * sign-in session when the answer is right.
     *
     * @param  SignInInProgress  $signIn  The sign-in the first factor began.
     * @param  SecondFactorKind  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's public-key credential as JSON.
     * @param  ?string  $ceremony  What the server kept of the passkey's challenge, for a passkey.
     * @param  string  $device  The device and browser.
     * @param  string  $address  The caller's address.
     * @return SignInSession|Refusal A refusal from the check, or with code `noCredential` as
     *                               {@see finishSignIn()} gives.
     */
    public function signInWith(SignInInProgress $signIn, SecondFactorKind $way, #[\SensitiveParameter] string $answer, ?string $ceremony, string $device, string $address): SignInSession|Refusal
    {
        $person = $this->personSigningIn($signIn);
        if ($person instanceof Refusal) {
            return $person;
        }

        return $this->database->transaction(function () use ($signIn, $person, $way, $answer, $ceremony, $device, $address): SignInSession|Refusal {
            $checked = $this->check($person, $way, $answer, $ceremony);

            return $checked instanceof Refusal ? $checked : $this->finishSignIn($signIn, $way->signInFactor(), $device, $address);
        });
    }

    /**
     * Check an answer, for a session or for a person signing in.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, or the person signing in.
     * @param  SecondFactorKind  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's public-key credential as JSON.
     * @param  ?string  $ceremony  What the server kept of the passkey's challenge, for a passkey.
     * @return true|Refusal The check's own answer; for a passkey answered with no challenge kept, a refusal
     *                      with code `malformed` naming `passkey`.
     */
    public function check(SignInSession|Person $prover, SecondFactorKind $way, #[\SensitiveParameter] string $answer, ?string $ceremony): true|Refusal
    {
        return match ($way) {
            SecondFactorKind::AuthenticatorCode => $this->checks->checkCode($prover, $answer),
            SecondFactorKind::RecoveryCode => $this->checks->checkRecoveryCode($prover, $answer),
            SecondFactorKind::PasskeyOrSecurityKey => $ceremony === null
                ? SecondFactorService::wrongAnswer('passkey', 'That did not work. Try your passkey again.')
                : $this->checks->checkPasskey($prover, $ceremony, $answer),
        };
    }

    /**
     * The person of a sign-in in progress, while it waits and they may sign in.
     *
     * @param  SignInInProgress  $signIn  The sign-in in progress.
     * @return Person|Refusal A refusal with code `noCredential` otherwise.
     */
    public function personSigningIn(SignInInProgress $signIn): Person|Refusal
    {
        $found = $this->people->find($signIn->personId->value);
        $person = $found === null ? null : $this->accounts->byKey($found->id);
        if ($person === null || ! $signIn->provenAt->addSeconds(self::SIGN_IN_WAITS_SECONDS)->greaterThan($this->now())) {
            return new Refusal(
                RefusalCode::NoCredential,
                'That sign-in has run out. Sign in again.',
                'A sign-in in progress is finished within its time, by a person who may still sign in.',
            );
        }

        return $person;
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }

    /**
     * The refusal for a proof that no longer waits.
     */
    private static function notWaiting(): Refusal
    {
        return new Refusal(RefusalCode::NotFound, 'That confirmation no longer works.', 'The proof\'s sign-in session is not live.');
    }
}
