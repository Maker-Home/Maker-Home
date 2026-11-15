<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Support\Refusal;
use App\Support\SignInPages\SignInInProgress;

/**
 * The real step after the first factor, with something done meanwhile once a link's proof has been asked
 * for: for a test of a change that another request commits while a password is being set from a link,
 * between the questions asked before the press's transaction and the transaction itself. Every question
 * is the real step's.
 */
final readonly class FactorSetUpMeanwhile implements SecondFactorStep
{
    /**
     * @param  SecondFactorStep  $step  The real step.
     * @param  \Closure(): void  $meanwhile  What another request does, once.
     */
    public function __construct(
        private SecondFactorStep $step,
        private \Closure $meanwhile,
    ) {}

    /**
     * The real step's answer.
     *
     * @param  SignInInProgress  $signIn  The sign-in.
     */
    #[\Override]
    public function forSignIn(SignInInProgress $signIn): ?string
    {
        return $this->step->forSignIn($signIn);
    }

    /**
     * The real step's answer.
     *
     * @param  FreshProof  $proof  The proof.
     */
    #[\Override]
    public function forProof(FreshProof $proof): ?string
    {
        return $this->step->forProof($proof);
    }

    /**
     * The real step's answer.
     *
     * @param  SignInSession  $session  The session.
     * @param  string  $change  The change.
     */
    #[\Override]
    public function forChange(SignInSession $session, string $change): ?string
    {
        return $this->step->forChange($session, $change);
    }

    /**
     * The real step's answer.
     *
     * @param  SignInLink  $link  The link.
     */
    #[\Override]
    public function forLink(SignInLink $link): ?string
    {
        return $this->step->forLink($link);
    }

    /**
     * The real step's answer, and then what another request does meanwhile.
     *
     * @param  SignInLink  $link  The link.
     */
    #[\Override]
    public function linkProof(SignInLink $link): ?SignInFactor
    {
        $proof = $this->step->linkProof($link);
        ($this->meanwhile)();

        return $proof;
    }

    /**
     * The real step's answer.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function forSetUp(Person $person): ?string
    {
        return $this->step->forSetUp($person);
    }

    /**
     * The real step's.
     *
     * @param  SignInSession  $session  The session.
     * @param  string  $address  The address.
     */
    #[\Override]
    public function keepSetUpReturn(SignInSession $session, string $address): void
    {
        $this->step->keepSetUpReturn($session, $address);
    }

    /**
     * The real step's answer.
     *
     * @param  SignInInProgress  $signIn  The sign-in.
     * @param  SignInFactor  $secondFactor  The factor.
     * @param  string  $device  The device.
     * @param  string  $address  The address.
     */
    #[\Override]
    public function finishSignIn(SignInInProgress $signIn, SignInFactor $secondFactor, string $device, string $address): SignInSession|Refusal
    {
        return $this->step->finishSignIn($signIn, $secondFactor, $device, $address);
    }

    /**
     * The real step's answer.
     *
     * @param  FreshProof  $proof  The proof.
     * @param  SignInSession  $browser  The browser's session.
     * @param  SignInFactor  $secondFactor  The factor.
     */
    #[\Override]
    public function finishProof(FreshProof $proof, SignInSession $browser, SignInFactor $secondFactor): FreshProof|Refusal
    {
        return $this->step->finishProof($proof, $browser, $secondFactor);
    }
}
