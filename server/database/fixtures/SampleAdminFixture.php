<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\People\SignInAddressOutcome;
use App\Models\People\Person;
use App\Services\Permissions\RoleHoldings;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Database\RuntimeEnvironment;
use App\Support\People\NewPerson;
use App\Support\SignInPages\SampleAdmin;
use Illuminate\Database\ConnectionInterface;

/**
 * The sample admin of a development machine (docs/design.md OPS-37, D192): a system admin who signs in
 * with the sample address and the sample password ({@see SampleAdmin}), with no password to set up.
 *
 * The admin is the person who signs in with the address. When nobody does, a person is made with it as
 * their sign-in address and given the role the way `mh admin add` gives it, through the people part and
 * the permissions part, with no set-up link. Either way they are given a role carrying the global admin
 * permission if they hold none with no end, and the sample password if theirs is another, through the
 * one place a password is set, which applies no least length. What is already so is left as it is, so
 * loading the samples twice changes nothing. Refused in production, where nobody has a known password.
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class SampleAdminFixture
{
    /**
     * @param  RuntimeEnvironment  $environment  Where this runs.
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  SignInAccounts  $accounts  Who signs in with the address.
     * @param  SignInAddresses  $signInAddresses  Gives a person made here their sign-in address.
     * @param  PersonRecords  $people  Makes the person.
     * @param  SystemAdmins  $systemAdmins  Gives the role.
     * @param  RoleHoldings  $holdings  Who holds it now.
     * @param  Passwords  $passwords  Checks and sets the password.
     */
    public function __construct(
        private RuntimeEnvironment $environment,
        private ConnectionInterface $database,
        private SignInAccounts $accounts,
        private SignInAddresses $signInAddresses,
        private PersonRecords $people,
        private SystemAdmins $systemAdmins,
        private RoleHoldings $holdings,
        private Passwords $passwords,
    ) {}

    /**
     * The sample admin, signing in with the sample address.
     *
     * @throws \LogicException In production, or when the address is held by somebody who may not sign in.
     */
    public function sampleAdmin(): Person
    {
        return $this->signingInWith(SampleAdmin::ADDRESS);
    }

    /**
     * A sample admin signing in with an address, with the sample password: the person who signs in with
     * it, or a new one. {@see self::sampleAdmin()} is this at the sample address; a test that needs an address
     * nobody has yet gives one of its own.
     *
     * @param  string  $address  The sign-in address.
     *
     * @throws \LogicException In production, or when the address is held by somebody who may not sign in.
     */
    public function signingInWith(string $address): Person
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('The sample admin is made only in development and in a test run.');
        }

        return $this->database->transaction(function () use ($address): Person {
            $person = $this->accounts->byAddress($address) ?? $this->made($address);
            if (! in_array($person->id, $this->holdings->lastingSystemAdmins(), true)) {
                $this->systemAdmins->make($person);
            }
            if (! $this->passwords->matches($person, SampleAdmin::PASSWORD)) {
                $this->passwords->set($person, SampleAdmin::PASSWORD);
            }

            return $person;
        });
    }

    /**
     * A new person signing in with an address.
     *
     * @param  string  $address  The address, which nobody who may sign in holds.
     *
     * @throws \LogicException When a person merged or suspended holds the address.
     */
    private function made(string $address): Person
    {
        if ($this->signInAddresses->isTaken($address)) {
            throw new \LogicException('The sample admin\'s address is held by somebody who may not sign in.');
        }
        $person = $this->people->create(new NewPerson(legalName: SampleAdmin::NAME, email: $address));
        if ($this->signInAddresses->changeOwn($person, $address) !== SignInAddressOutcome::Changed) {
            throw new \LogicException('A new person is given a sign-in address nobody has.');
        }

        return $person;
    }
}
