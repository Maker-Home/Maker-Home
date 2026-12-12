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
 * A step after the first factor that fails at every question, for a test that follows a secret through
 * a failure that is not the caller's doing: the exception is thrown while the secret is still in the
 * calls below it.
 */
final readonly class BrokenSecondFactorStep implements SecondFactorStep
{
    /** What every question throws. */
    public const string FAILURE = 'The step after the first factor is not answering.';

    /**
     * Throws.
     *
     * @param  SignInInProgress  $signIn  The sign-in.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function getSignInStep(SignInInProgress $signIn): ?string
    {
        throw new \RuntimeException(self::FAILURE);
    }

    /**
     * Throws.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function getReauthenticationStep(Reauthentication $reauthentication): ?string
    {
        throw new \RuntimeException(self::FAILURE);
    }

    /**
     * Throws.
     *
     * @param  SignInSession  $session  The session.
     * @param  string  $change  The change.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function getChangeStep(SignInSession $session, string $change): ?string
    {
        throw new \RuntimeException(self::FAILURE);
    }

    /**
     * Throws.
     *
     * @param  SignInLink  $link  The link.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function getLinkStep(SignInLink $link): ?string
    {
        throw new \RuntimeException(self::FAILURE);
    }

    /**
     * Throws.
     *
     * @param  SignInLink  $link  The link.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function pullLinkReauthentication(SignInLink $link): ?SignInFactor
    {
        throw new \RuntimeException(self::FAILURE);
    }

    /**
     * Throws.
     *
     * @param  Person  $person  The person.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function getSetUpStep(Person $person): ?string
    {
        throw new \RuntimeException(self::FAILURE);
    }

    /**
     * Throws.
     *
     * @param  SignInSession  $session  The session.
     * @param  string  $address  The address.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function storeSetUpReturn(SignInSession $session, string $address): void
    {
        throw new \RuntimeException(self::FAILURE);
    }

    /**
     * Throws.
     *
     * @param  SignInInProgress  $signIn  The sign-in.
     * @param  SignInFactor  $secondFactor  The factor.
     * @param  string  $device  The device.
     * @param  string  $address  The address.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function finishSignIn(SignInInProgress $signIn, SignInFactor $secondFactor, string $device, string $address): SignInSession|Refusal
    {
        throw new \RuntimeException(self::FAILURE);
    }

    /**
     * Throws.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     * @param  SignInSession  $browser  The browser's session.
     * @param  SignInFactor  $secondFactor  The factor.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function finishReauthentication(Reauthentication $reauthentication, SignInSession $browser, SignInFactor $secondFactor): Reauthentication|Refusal
    {
        throw new \RuntimeException(self::FAILURE);
    }
}
