<?php

declare(strict_types=1);

namespace Tests\Support\FrontendSecondFactorAgain;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SecondFactor\SecondFactorType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Refusal;
use App\Support\SecondFactor\PasskeyCeremony;

/**
 * The second factor's checks with a check of a code that fails as a broken store would, so a test sees
 * what is reported of a failure that happens while a typed code is in hand. Everything else is the real
 * checks'.
 */
final readonly class ThrowingSecondFactorChecks implements SecondFactorChecks
{
    /**
     * @param  SecondFactorChecks  $checks  The real checks.
     */
    public function __construct(private SecondFactorChecks $checks) {}

    /**
     * The real ways.
     *
     * @param  Person  $person  The person.
     * @return list<SecondFactorType>
     */
    #[\Override]
    public function listFactors(Person $person): array
    {
        return $this->checks->listFactors($person);
    }

    /**
     * The real answer.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function hasPasskeysElsewhere(Person $person): bool
    {
        return $this->checks->hasPasskeysElsewhere($person);
    }

    /**
     * The real challenge.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function beginPasskeyCheck(Person $person): PasskeyCeremony
    {
        return $this->checks->beginPasskeyCheck($person);
    }

    /**
     * Fail, as a store that cannot be reached would.
     *
     * @param  SignInSession|Person  $prover  The session or the person.
     * @param  string  $code  The code as typed.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function checkCode(SignInSession|Person $prover, #[\SensitiveParameter] string $code): true|Refusal
    {
        throw new \RuntimeException('The store of authenticator apps cannot be reached.');
    }

    /**
     * The real check.
     *
     * @param  SignInSession|Person  $prover  The session or the person.
     * @param  string  $challenge  The challenge as kept.
     * @param  string  $answer  The browser's answer.
     */
    #[\Override]
    public function checkPasskey(SignInSession|Person $prover, string $challenge, string $answer): true|Refusal
    {
        return $this->checks->checkPasskey($prover, $challenge, $answer);
    }

    /**
     * Fail, as a store that cannot be reached would.
     *
     * @param  SignInSession|Person  $prover  The session or the person.
     * @param  string  $code  The code as typed.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function checkRecoveryCode(SignInSession|Person $prover, #[\SensitiveParameter] string $code): true|Refusal
    {
        throw new \RuntimeException('The store of recovery codes cannot be reached.');
    }
}
