<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Support\Refusal;
use App\Support\SignInPages\SignInInProgress;

/**
 * The real step after the first factor, with something done meanwhile once a link's reauthentication has been asked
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
    public function getSignInStep(SignInInProgress $signIn): ?string
    {
        return $this->step->getSignInStep($signIn);
    }

    /**
     * The real step's answer.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     */
    #[\Override]
    public function getReauthenticationStep(Reauthentication $reauthentication): ?string
    {
        return $this->step->getReauthenticationStep($reauthentication);
    }

    /**
     * The real step's answer.
     *
     * @param  SignInSession  $session  The session.
     * @param  string  $change  The change.
     */
    #[\Override]
    public function getChangeStep(SignInSession $session, string $change): ?string
    {
        return $this->step->getChangeStep($session, $change);
    }

    /**
     * The real step's answer.
     *
     * @param  SignInLink  $link  The link.
     */
    #[\Override]
    public function getLinkStep(SignInLink $link): ?string
    {
        return $this->step->getLinkStep($link);
    }

    /**
     * The real step's answer, and then what another request does meanwhile.
     *
     * @param  SignInLink  $link  The link.
     */
    #[\Override]
    public function pullLinkReauthentication(SignInLink $link): ?SignInFactor
    {
        $reauthentication = $this->step->pullLinkReauthentication($link);
        ($this->meanwhile)();

        return $reauthentication;
    }

    /**
     * The real step's answer.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getSetUpStep(Person $person): ?string
    {
        return $this->step->getSetUpStep($person);
    }

    /**
     * The real step's.
     *
     * @param  SignInSession  $session  The session.
     * @param  string  $address  The address.
     */
    #[\Override]
    public function storeSetUpReturn(SignInSession $session, string $address): void
    {
        $this->step->storeSetUpReturn($session, $address);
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
     * @param  Reauthentication  $reauthentication  The reauthentication.
     * @param  SignInSession  $browser  The browser's session.
     * @param  SignInFactor  $secondFactor  The factor.
     */
    #[\Override]
    public function finishReauthentication(Reauthentication $reauthentication, SignInSession $browser, SignInFactor $secondFactor): Reauthentication|Refusal
    {
        return $this->step->finishReauthentication($reauthentication, $browser, $secondFactor);
    }
}
