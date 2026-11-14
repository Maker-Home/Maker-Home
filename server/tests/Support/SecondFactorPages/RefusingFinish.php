<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactorPages;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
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
    public function forSignIn(SignInInProgress $signIn): ?string
    {
        return $this->real->forSignIn($signIn);
    }

    /**
     * As the real step.
     *
     * @param  FreshProof  $proof  The proof.
     */
    #[\Override]
    public function forProof(FreshProof $proof): ?string
    {
        return $this->real->forProof($proof);
    }

    /**
     * As the real step.
     *
     * @param  SignInSession  $session  The browser's session.
     * @param  string  $change  The change.
     */
    #[\Override]
    public function forChange(SignInSession $session, string $change): ?string
    {
        return $this->real->forChange($session, $change);
    }

    /**
     * As the real step.
     *
     * @param  SignInLink  $link  The link.
     */
    #[\Override]
    public function forLink(SignInLink $link): ?string
    {
        return $this->real->forLink($link);
    }

    /**
     * As the real step.
     *
     * @param  SignInLink  $link  The link.
     */
    #[\Override]
    public function linkProof(SignInLink $link): ?SignInFactor
    {
        return $this->real->linkProof($link);
    }

    /**
     * As the real step.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function forSetUp(Person $person): ?string
    {
        return $this->real->forSetUp($person);
    }

    /**
     * As the real step.
     *
     * @param  SignInSession  $session  The browser's session.
     * @param  string  $address  The address.
     */
    #[\Override]
    public function keepSetUpReturn(SignInSession $session, string $address): void
    {
        $this->real->keepSetUpReturn($session, $address);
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
        return new Refusal(RefusalCode::NoCredential, 'That sign-in has run out. Sign in again.', 'Refused by the test.');
    }

    /**
     * As the real step.
     *
     * @param  FreshProof  $proof  The proof.
     * @param  SignInSession  $browser  The browser's session.
     * @param  SignInFactor  $secondFactor  The factor.
     */
    #[\Override]
    public function finishProof(FreshProof $proof, SignInSession $browser, SignInFactor $secondFactor): FreshProof|Refusal
    {
        return $this->real->finishProof($proof, $browser, $secondFactor);
    }
}
