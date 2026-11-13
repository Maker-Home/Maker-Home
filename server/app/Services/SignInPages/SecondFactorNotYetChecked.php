<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Support\Refusal;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesAddresses;

/**
 * The step after the first factor, until the second factor's pages bind their own (docs/design.md
 * SEC-2, SEC-59): it fails closed.
 *
 * A person with no second factor needs no step. A person who has one, as their record shows it, is sent
 * to a page that says the second factor cannot be checked here yet, and nothing finishes their sign-in
 * or their proof: so nobody who has a second factor is let through on one factor. A person the step
 * cannot find is sent there too.
 */
final readonly class SecondFactorNotYetChecked implements SecondFactorStep
{
    /**
     * @param  PersonRecords  $people  Finds the person signing in.
     * @param  SecondFactorStates  $secondFactors  Whether they have a second factor.
     */
    public function __construct(
        private PersonRecords $people,
        private SecondFactorStates $secondFactors,
    ) {}

    /**
     * Nowhere for a person with no second factor; the page that says it is not available for one with.
     *
     * @param  SignInInProgress  $signIn  The sign-in in progress.
     */
    #[\Override]
    public function forSignIn(SignInInProgress $signIn): ?string
    {
        return $this->stepFor($this->people->find($signIn->personId->value));
    }

    /**
     * Nowhere for a person with no second factor; the page that says it is not available for one with.
     *
     * @param  FreshProof  $proof  The proof asked for.
     */
    #[\Override]
    public function forProof(FreshProof $proof): ?string
    {
        $person = SignInSession::query()->whereKey($proof->sign_in_session_id)->first()?->person;

        return $this->stepFor($person instanceof Person && ! $person->isMerged() ? $person : null);
    }

    /**
     * Nowhere for a person with no second factor; the page that says it is not available for one with.
     *
     * @param  SignInSession  $session  The browser's live sign-in session.
     */
    #[\Override]
    public function forChange(SignInSession $session): ?string
    {
        $person = $session->person;

        return $this->stepFor($person->isMerged() ? null : $person);
    }

    /**
     * Refused: no second factor can be checked here.
     *
     * @param  SignInInProgress  $signIn  The sign-in in progress.
     * @param  SignInFactor  $secondFactor  The factor said to be proven.
     * @param  string  $device  The device.
     * @param  string  $address  The caller's address.
     */
    #[\Override]
    public function finishSignIn(SignInInProgress $signIn, SignInFactor $secondFactor, string $device, string $address): Refusal
    {
        return self::unavailable();
    }

    /**
     * Refused: no second factor can be checked here.
     *
     * @param  FreshProof  $proof  The proof asked for.
     * @param  SignInFactor  $secondFactor  The factor said to be proven.
     */
    #[\Override]
    public function finishProof(FreshProof $proof, SignInFactor $secondFactor): Refusal
    {
        return self::unavailable();
    }

    /**
     * Where to send a person.
     *
     * @param  ?Person  $person  The person, if found.
     */
    private function stepFor(?Person $person): ?string
    {
        return $person !== null && ! $this->secondFactors->isSetUp($person) ? null : SignInPagesAddresses::SECOND_FACTOR_UNAVAILABLE;
    }

    /**
     * The refusal of a finish.
     */
    private static function unavailable(): Refusal
    {
        return new Refusal(
            RefusalCode::Unavailable,
            'A second factor cannot be checked here yet.',
            'No second factor step is installed on this server, so a sign-in or a proof that needs one cannot be finished.',
        );
    }
}
