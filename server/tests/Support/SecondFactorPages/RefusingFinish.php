<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactorPages;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Support\Refusal;
use App\Support\SignInPages\SignInInProgress;

/**
 * The real step after the first factor, but for one answer: it refuses every sign-in it is asked to
 * finish, as the real one does for a person suspended between the factor and the finish. A page that
 * finishes a sign-in inside its own transaction is tested with it.
 */
final readonly class RefusingFinish implements SecondFactorStep
{
    /**
     * @param  SecondFactorStep  $real  The step that answers everything else.
     */
    public function __construct(private SecondFactorStep $real) {}

    /**
     * As the real step.
     *
     * @param  SignInInProgress  $signIn  The sign-in in progress.
     */
    #[\Override]
    public function getSignInStep(SignInInProgress $signIn): ?string
    {
        return $this->real->getSignInStep($signIn);
    }

    /**
     * As the real step.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     */
    #[\Override]
    public function getReauthenticationStep(Reauthentication $reauthentication): ?string
    {
        return $this->real->getReauthenticationStep($reauthentication);
    }

    /**
     * As the real step.
     *
     * @param  SignInSession  $session  The browser's session.
     * @param  string  $change  The change.
     */
    #[\Override]
    public function getChangeStep(SignInSession $session, string $change): ?string
    {
        return $this->real->getChangeStep($session, $change);
    }

    /**
     * As the real step.
     *
     * @param  SignInLink  $link  The link.
     */
    #[\Override]
    public function getLinkStep(SignInLink $link): ?string
    {
        return $this->real->getLinkStep($link);
    }

    /**
     * As the real step.
     *
     * @param  SignInLink  $link  The link.
     */
    #[\Override]
    public function pullLinkReauthentication(SignInLink $link): ?SignInFactor
    {
        return $this->real->pullLinkReauthentication($link);
    }

    /**
     * As the real step.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getSetUpStep(Person $person): ?string
    {
        return $this->real->getSetUpStep($person);
    }

    /**
     * As the real step.
     *
     * @param  SignInSession  $session  The browser's session.
     * @param  string  $address  The address.
     */
    #[\Override]
    public function storeSetUpReturn(SignInSession $session, string $address): void
    {
        $this->real->storeSetUpReturn($session, $address);
    }

    /**
     * Refused, as for a person who may no longer sign in.
     *
     * @param  SignInInProgress  $signIn  The sign-in.
     * @param  SignInFactor  $secondFactor  The factor.
     * @param  string  $device  The device.
     * @param  string  $address  The address.
     */
    #[\Override]
    public function finishSignIn(SignInInProgress $signIn, SignInFactor $secondFactor, string $device, string $address): Refusal
    {
        return new Refusal(RefusalCode::NoCredential, 'That sign-in has expired. Sign in again.', 'Refused by the test.');
    }

    /**
     * As the real step.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     * @param  SignInSession  $browser  The browser's session.
     * @param  SignInFactor  $secondFactor  The factor.
     */
    #[\Override]
    public function finishReauthentication(Reauthentication $reauthentication, SignInSession $browser, SignInFactor $secondFactor): Reauthentication|Refusal
    {
        return $this->real->finishReauthentication($reauthentication, $browser, $secondFactor);
    }
}
