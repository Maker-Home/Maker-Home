<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SecondFactor\SecondFactorType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SecondFactor\Guess;
use App\Support\SecondFactor\PasskeyCeremony;
use App\Support\SignIn\SignInSessionTypes;
use Illuminate\Database\ConnectionResolverInterface;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Psr\Log\LoggerInterface;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The checks of a second factor on the sign-in pages (docs/design.md SEC-2, SEC-7, SEC-21, SEC-63, D170,
 * R97, R98): the one implementation of {@see SecondFactorChecks}.
 *
 * Each answer is counted before it is checked ({@see WrongAnswers}), and the count is cleared when it is
 * right. An authenticator code is checked by Fortify's `TwoFactorAuthenticationProvider` against each of the person's apps, and
 * claimed once by the part ({@see SecondFactorService::codeMatches()}). A passkey's challenge is made with
 * the part's own options and its answer verified by the passkeys library's action, against a challenge
 * this server began for the same person as a check and has not had answered ({@see PasskeyCeremonies});
 * the library keeps the authenticator's counter. A recovery code is used up under its row's lock. The
 * count, the code's claim and the ceremony's claim are written before any transaction opens, so none is
 * undone by a rollback; a check therefore refuses to run inside an open transaction, and opens its own for
 * what it records: the passkey's counter, the recovery code's use, and for a session the reauthentication
 * ({@see SignInSessionRepository::verifyFactor()}). One made for a person whose sign-in no session holds yet records no
 * reauthentication. A passkey's answer to a challenge that no longer waits for it (gone, answered, or replaced by
 * the page drawn again) is no guess, and is refused before anything is counted, so the page is drawn
 * again with a new challenge. An answer whose signature the library cannot even read is a wrong answer,
 * as one it reads and rejects is.
 *
 * A passkey is offered, challenged and accepted only at the address it belongs to: the address of the
 * request in hand, a first-party frontend's or the server's own (R274). A person whose passkeys all
 * belong elsewhere is offered no passkey here, still has a second factor, and is told so
 * ({@see hasPasskeysElsewhere()}).
 */
final readonly class SecondFactorCheckService implements SecondFactorChecks
{
    /** What a person is told whose passkey answered a challenge that is gone, used or replaced. */
    public const string DRAW_AGAIN = 'That took too long, or the page was opened again since. Try your passkey again.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a check's records are written in. Its default connection is asked at each call.
     * @param  SecondFactorService  $factors  The person's factors.
     * @param  SignInSessionRepository  $sessions  Records the reauthentication on the session.
     * @param  SecondFactorVerificationOptions  $verificationOptions  The challenge.
     * @param  VerifyPasskeyForOrigin  $verifyPasskey  The library's check of an answer, for the request's address.
     * @param  PasskeyCeremonies  $ceremonies  The challenges this server began.
     * @param  WrongAnswers  $wrong  Counts each answer for the person.
     * @param  SignInSessionTypes  $types  Whether a factor is ever proven in a session of each type.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SecondFactorService $factors,
        private SignInSessionRepository $sessions,
        private SecondFactorVerificationOptions $verificationOptions,
        private VerifyPasskeyForOrigin $verifyPasskey,
        private PasskeyCeremonies $ceremonies,
        private WrongAnswers $wrong,
        private SignInSessionTypes $types,
        private LoggerInterface $log,
    ) {}

    /**
     * The ways the person can prove a second factor now: a passkey only where one belongs to the
     * request's address.
     *
     * @param  Person  $person  The person.
     * @return list<SecondFactorType>
     */
    #[\Override]
    public function listFactors(Person $person): array
    {
        $ways = [];
        if ($this->factors->passkeysHere($person) !== []) {
            $ways[] = SecondFactorType::PasskeyOrSecurityKey;
        }
        if ($this->factors->authenticatorsOf($person) !== []) {
            $ways[] = SecondFactorType::AuthenticatorCode;
        }
        if ($this->factors->isSetUp($person) && $this->factors->unusedRecoveryCodes($person) > 0) {
            $ways[] = SecondFactorType::RecoveryCode;
        }

        return $ways;
    }

    /**
     * Whether the person has a passkey and none of the request's address.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function hasPasskeysElsewhere(Person $person): bool
    {
        return $this->factors->passkeysOf($person) !== [] && $this->factors->passkeysHere($person) === [];
    }

    /**
     * Make the challenge the person's passkey answers.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function beginPasskeyCheck(Person $person): PasskeyCeremony
    {
        return $this->ceremonies->begin(($this->verificationOptions)($this->factors->ownerOf($person)), $person);
    }

    /**
     * Check a code from an authenticator app.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, or the person signing in.
     * @param  string  $code  The code as typed.
     */
    #[\Override]
    public function checkCode(SignInSession|Person $prover, #[\SensitiveParameter] string $code): true|Refusal
    {
        $person = $this->personProving($prover);
        if ($person instanceof Refusal) {
            return $person;
        }
        $guess = $this->wrong->guess($person, $prover instanceof SignInSession ? $prover : null);
        if ($guess instanceof Refusal) {
            return $guess;
        }
        $code = (string) preg_replace('/\s+/', '', $code);
        if (preg_match('/^[0-9]{6}$/', $code) !== 1 || ! $this->factors->codeMatches($person, $code)) {
            return $this->wrong($person, 'code', 'That code is not right, or was used already. Type the code your app shows now.');
        }
        $this->connections->connection()->transaction(fn (): true => $this->proven($prover, $person, SecondFactorType::AuthenticatorCode));

        return $this->right($guess);
    }

    /**
     * Check a passkey's answer to a challenge.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, or the person signing in.
     * @param  string  $challenge  What the server kept of the challenge.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     */
    #[\Override]
    public function checkPasskey(SignInSession|Person $prover, string $challenge, #[\SensitiveParameter] string $answer): true|Refusal
    {
        $person = $this->personProving($prover);
        if ($person instanceof Refusal) {
            return $person;
        }
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A passkey answer is checked outside any transaction (R97): check first, then open the transaction.');
        }
        if (! $this->ceremonies->waitsFor($challenge, PublicKeyCredentialRequestOptions::class, $person, $answer)) {
            $this->log->info('Passkey answer to a challenge that no longer waits', ['personId' => $person->public_id]);

            return SecondFactorService::wrongAnswer('passkey', self::DRAW_AGAIN);
        }
        $guess = $this->wrong->guess($person, $prover instanceof SignInSession ? $prover : null);
        if ($guess instanceof Refusal) {
            return $guess;
        }
        $options = $this->ceremonies->take($challenge, PublicKeyCredentialRequestOptions::class, $person);
        $credential = $options === null ? null : SecondFactorService::credentialOf($answer);
        if ($options === null || $credential === null) {
            return $this->wrong($person, 'passkey', 'That did not work. Try your passkey again.');
        }
        try {
            $this->connections->connection()->transaction(function () use ($prover, $person, $credential, $options): true {
                ($this->verifyPasskey)($credential, $options, $this->factors->ownerOf($person));

                return $this->proven($prover, $person, SecondFactorType::PasskeyOrSecurityKey);
            });
        } catch (InvalidPasskeyException|WebauthnException|\InvalidArgumentException) {
            return $this->wrong($person, 'passkey', 'That did not work. Try your passkey again.');
        }

        return $this->right($guess);
    }

    /**
     * Check a recovery code, and use it up.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, or the person signing in.
     * @param  string  $code  The code as typed.
     */
    #[\Override]
    public function checkRecoveryCode(SignInSession|Person $prover, #[\SensitiveParameter] string $code): true|Refusal
    {
        $person = $this->personProving($prover);
        if ($person instanceof Refusal) {
            return $person;
        }
        $guess = $this->wrong->guess($person, $prover instanceof SignInSession ? $prover : null);
        if ($guess instanceof Refusal) {
            return $guess;
        }
        $used = $this->connections->connection()->transaction(fn (): bool => $this->factors->useRecoveryCode($person, $code)
            && $this->proven($prover, $person, SecondFactorType::RecoveryCode));

        return $used ? $this->right($guess) : $this->wrong($person, 'recoveryCode', 'That recovery code is not right, or was used already.');
    }

    /**
     * The person proving, unless their session is not live; asked before any guess is counted.
     *
     * @param  SignInSession|Person  $prover  The session, or the person signing in.
     * @return Person|Refusal A refusal with code `noCredential` for a session that is not live.
     *
     * @throws \LogicException For a session of a type whose rule proves no factor, a personal token's,
     *                         a link's or a hand-over's, or a type with no rule: no factor is ever proven
     *                         there, and no operation that checks one is in such a token's scope.
     */
    private function personProving(SignInSession|Person $prover): Person|Refusal
    {
        if ($prover instanceof Person) {
            return $prover;
        }
        if (! $prover->isBrowser() || $this->types->ruleOf($prover->type)?->provesFactors !== true) {
            throw new \LogicException("No factor is ever proven in a session of the type {$prover->type->value} (API-18, API-19).");
        }

        return $this->sessions->isLive($prover) ? $prover->signedInPerson() : StandardRefusals::noCredential();
    }

    /**
     * Record the reauthentication on the session, inside the check's transaction; for a person whose sign-in no
     * session holds yet, only log it.
     *
     * @param  SignInSession|Person  $prover  The session, or the person signing in.
     * @param  Person  $person  The person.
     * @param  SecondFactorType  $type  What they proved with.
     */
    private function proven(SignInSession|Person $prover, Person $person, SecondFactorType $type): true
    {
        if ($prover instanceof SignInSession) {
            $this->sessions->verifyFactor($prover, $type->signInFactor());
        }
        $this->log->info('Second factor proven', ['personId' => $person->public_id, 'signInSessionId' => $prover instanceof SignInSession ? $prover->public_id : null, 'factor' => $type->value]);

        return true;
    }

    /**
     * Clear the count of an answer that was right, once what it proved is committed.
     *
     * @param  Guess  $guess  The answer's place.
     */
    private function right(Guess $guess): true
    {
        $this->wrong->right($guess);

        return true;
    }

    /**
     * Give the refusal of a wrong answer, which was counted before it was checked.
     *
     * @param  Person  $person  The person it was meant for.
     * @param  string  $field  What was answered.
     * @param  string  $message  What the person is told.
     */
    private function wrong(Person $person, string $field, string $message): Refusal
    {
        $this->log->warning('Second factor refused', ['personId' => $person->public_id, 'factor' => $field]);

        return SecondFactorService::wrongAnswer($field, $message);
    }
}
