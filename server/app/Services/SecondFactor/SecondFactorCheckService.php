<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SecondFactor\PasskeyCeremony;
use Illuminate\Database\ConnectionInterface;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Psr\Log\LoggerInterface;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The checks of a second factor on the sign-in pages (docs/design.md SEC-2, SEC-7, SEC-21, D170): the one
 * implementation of {@see SecondFactorChecks}.
 *
 * An authenticator code is checked by Fortify's provider against each of the person's apps, and its guard
 * refuses a code accepted once. A passkey's challenge is made and its answer verified by the passkeys
 * library's actions, against a challenge this server began and has not had answered
 * ({@see PasskeyCeremonies}); the library keeps the authenticator's counter. A recovery code is used up
 * under its row's lock. A check that succeeds in a session records the factor on it through the sign-in
 * part ({@see SignInSessions::prove()}), in the same transaction as the use; one made for a person whose
 * sign-in no session holds yet records nothing. A wrong answer is counted against the person
 * ({@see WrongAnswers}).
 */
final readonly class SecondFactorCheckService implements SecondFactorChecks
{
    /**
     * @param  ConnectionInterface  $database  The transaction a check's writes run in.
     * @param  SecondFactorService  $factors  The person's factors.
     * @param  SignInSessions  $sessions  Records the proof on the session.
     * @param  GenerateVerificationOptions  $verificationOptions  The library's challenge.
     * @param  VerifyPasskey  $verifyPasskey  The library's check of an answer.
     * @param  PasskeyCeremonies  $ceremonies  The challenges this server began.
     * @param  WrongAnswers  $wrong  Counts a wrong answer against the person.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private SecondFactorService $factors,
        private SignInSessions $sessions,
        private GenerateVerificationOptions $verificationOptions,
        private VerifyPasskey $verifyPasskey,
        private PasskeyCeremonies $ceremonies,
        private WrongAnswers $wrong,
        private LoggerInterface $log,
    ) {}

    /**
     * The ways the person can prove a second factor now.
     *
     * @param  Person  $person  The person.
     * @return list<SecondFactorKind>
     */
    #[\Override]
    public function waysFor(Person $person): array
    {
        $ways = [];
        if ($this->factors->passkeysOf($person) !== []) {
            $ways[] = SecondFactorKind::PasskeyOrSecurityKey;
        }
        if ($this->factors->authenticatorsOf($person) !== []) {
            $ways[] = SecondFactorKind::AuthenticatorCode;
        }
        if ($ways !== [] && $this->factors->unusedRecoveryCodes($person) > 0) {
            $ways[] = SecondFactorKind::RecoveryCode;
        }

        return $ways;
    }

    /**
     * Make the challenge the person's passkey answers.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function beginPasskeyCheck(Person $person): PasskeyCeremony
    {
        return $this->ceremonies->begin(($this->verificationOptions)($this->factors->ownerOf($person)));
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
        $code = (string) preg_replace('/\s+/', '', $code);
        if (preg_match('/^[0-9]{6}$/', $code) !== 1 || ! $this->factors->codeMatches($person, $code)) {
            return $this->wrong($person, 'code', 'That code is not right, or was used already. Type the code your app shows now.');
        }

        return $this->proven($prover, $person, SecondFactorKind::AuthenticatorCode);
    }

    /**
     * Check a passkey's answer to a challenge.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, or the person signing in.
     * @param  string  $challenge  What the server kept of the challenge.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     */
    #[\Override]
    public function checkPasskey(SignInSession|Person $prover, string $challenge, string $answer): true|Refusal
    {
        $person = $this->personProving($prover);
        if ($person instanceof Refusal) {
            return $person;
        }
        $options = $this->ceremonies->take($challenge, PublicKeyCredentialRequestOptions::class);
        $credential = $options === null ? null : SecondFactorService::credentialOf($answer);
        if ($options === null || $credential === null) {
            return $this->wrong($person, 'passkey', 'That did not work. Try your passkey again.');
        }
        try {
            return $this->database->transaction(function () use ($prover, $person, $credential, $options): true {
                ($this->verifyPasskey)($credential, $options, $this->factors->ownerOf($person));

                return $this->proven($prover, $person, SecondFactorKind::PasskeyOrSecurityKey);
            });
        } catch (InvalidPasskeyException|WebauthnException) {
            return $this->wrong($person, 'passkey', 'That did not work. Try your passkey again.');
        }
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

        return $this->database->transaction(function () use ($prover, $person, $code): true|Refusal {
            if (! $this->factors->useRecoveryCode($person, $code)) {
                return $this->wrong($person, 'recoveryCode', 'That recovery code is not right, or was used already.');
            }

            return $this->proven($prover, $person, SecondFactorKind::RecoveryCode);
        });
    }

    /**
     * The person proving, unless their session is not live or they are over the limit.
     *
     * @param  SignInSession|Person  $prover  The session, or the person signing in.
     * @return Person|Refusal A refusal with code `noCredential` for a session that is not live, or
     *                        `overLimit`.
     *
     * @throws \LogicException For a personal token's session, where no factor is ever proven.
     */
    private function personProving(SignInSession|Person $prover): Person|Refusal
    {
        if ($prover instanceof Person) {
            return $this->wrong->overLimit($prover) ?? $prover;
        }
        $session = $prover;
        if ($session->isPersonalToken()) {
            throw new \LogicException('No factor is ever proven in a personal token\'s session (API-18).');
        }
        if (! $this->sessions->isLive($session)) {
            return StandardRefusals::noCredential();
        }

        return $this->wrong->overLimit($session->person) ?? $session->person;
    }

    /**
     * Record the proof on the session, inside the check's transaction; for a person whose sign-in no
     * session holds yet, only log it.
     *
     * @param  SignInSession|Person  $prover  The session, or the person signing in.
     * @param  Person  $person  The person.
     * @param  SecondFactorKind  $kind  What they proved with.
     */
    private function proven(SignInSession|Person $prover, Person $person, SecondFactorKind $kind): true
    {
        if ($prover instanceof SignInSession) {
            $this->sessions->prove($prover, $kind->signInFactor());
        }
        $this->log->info('Second factor proven', ['personId' => $person->public_id, 'signInSessionId' => $prover instanceof SignInSession ? $prover->public_id : null, 'factor' => $kind->value]);

        return true;
    }

    /**
     * Count a wrong answer and give its refusal.
     *
     * @param  Person  $person  The person it was meant for.
     * @param  string  $field  What was answered.
     * @param  string  $message  What the person is told.
     */
    private function wrong(Person $person, string $field, string $message): Refusal
    {
        $this->wrong->count($person);
        $this->log->warning('Second factor refused', ['personId' => $person->public_id, 'factor' => $field]);

        return SecondFactorService::wrongAnswer($field, $message);
    }
}
