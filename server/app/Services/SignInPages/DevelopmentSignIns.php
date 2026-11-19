<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\People\SignInAddresses;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\SignInPages\SampleAdmin;

/**
 * The development sign-in (docs/design.md OPS-37): the one decider of whether a sign-in is a sample
 * admin's on a developer's machine, which there makes the role's powers live with no second factor, so a
 * developer reaches the admin screens of the sample admin's roles straight after installing. It is the
 * one path for both sample admins ({@see SampleAdmin}): the system admin and the second sample sign-in.
 *
 * It is a person who signs in with a sample address, typing that address's sample password, where the short
 * sign-in is offered ({@see SampleAdmin::isOffered()}, the one check of the environment), while they have
 * no second factor set up. Such a sign-in is recorded on its session as a development sign-in
 * ({@see SignInFactor::DevelopmentSignIn}), never as a second factor, and a session counts it only while
 * all of that still holds: once a sample admin sets up a second factor, or anywhere else, they are as
 * anyone else. The two timers of a role's powers run from it as from a second factor (SEC-21), so signing
 * in again brings the powers back. A reauthentication needs nothing of its own here: a person with no second
 * factor proves with their password (SEC-59).
 */
final readonly class DevelopmentSignIns
{
    /**
     * @param  SampleAdmin  $sampleAdmin  Where the sample admin's short sign-in is offered.
     * @param  SignInAddresses  $addresses  The address a person signs in with.
     * @param  SecondFactorStates  $factors  Whether a person has a second factor set up.
     */
    public function __construct(
        private SampleAdmin $sampleAdmin,
        private SignInAddresses $addresses,
        private SecondFactorStates $factors,
    ) {}

    /**
     * Whether a sign-in by a person whose password was just checked is a development sign-in.
     *
     * @param  Person  $person  The person the password proved.
     * @param  string  $password  The password typed.
     */
    public function appliesTo(Person $person, #[\SensitiveParameter] string $password): bool
    {
        if (! $this->isSampleAdminHere($person)) {
            return false;
        }
        $sample = SampleAdmin::passwordOf($this->addresses->of($person)?->value);

        return $sample !== null && hash_equals($sample, $password);
    }

    /**
     * Whether a session's development sign-in makes its role's powers live now: it is a browser's, one was
     * recorded on it, and its person is still a sample admin with no second factor, on a developer's
     * machine. A session of any other type proves nothing.
     *
     * @param  SignInSession  $session  A browser's live session, with its person.
     */
    public function counts(SignInSession $session): bool
    {
        return $session->isBrowser()
            && $session->provenAt(SignInFactor::DevelopmentSignIn) !== null
            && $this->isSampleAdminHere($session->signedInPerson());
    }

    /**
     * Whether a person is a sample admin, with no second factor set up, where the short sign-in is
     * offered: the one question the step that gives the second factor again asks, where a sample admin
     * gives their password in its place (R127).
     *
     * @param  Person  $person  The person.
     */
    public function isSampleAdminHere(Person $person): bool
    {
        if (! $this->sampleAdmin->isOffered()) {
            return false;
        }

        return SampleAdmin::passwordOf($this->addresses->of($person)?->value) !== null && ! $this->factors->isSetUp($person);
    }
}
