<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\SignInAddressResult;
use App\Models\Documents\Document;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Database\RuntimeEnvironment;
use App\Support\People\NewPerson;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use App\Support\SignInPages\SampleAdmin;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The sample admins of a development machine (docs/design.md OPS-37): a system admin, and a second sample
 * sign-in who holds the Membership role alone, each signing in with their sample address and sample
 * password ({@see SampleAdmin}), with no password to set up. The one place either is made.
 *
 * The admin is the person who signs in with the address. When nobody does, a person is made with it as
 * their sign-in address and given the role the way `mh admin add` gives it, through the people part and
 * the permissions part, with no set-up link. Either way they are given a role carrying the global admin
 * permission if they hold none with no end, and the sample password if theirs is another, through the
 * one place a password is set, which applies no least length. What is already so is left as it is, so
 * loading the samples twice changes nothing. Refused in production, where nobody has a known password.
 * The caller sets who is acting, as with {@see PersonFixture}.
 *
 * The second sample sign-in is made the same way, under the same refusal, as an adult member in good
 * standing: given the Membership starting role with no limit and no end, and no other, a membership the
 * system admin assigns at no charge where none covers them, and the agreements the caller names signed
 * where they are not current in them.
 */
final readonly class SampleAdminFixture
{
    /**
     * @param  RuntimeEnvironment  $environment  Where this runs.
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  SignInAccounts  $accounts  Who signs in with the address.
     * @param  SignInAddressRepository  $signInAddresses  Gives a person made here their sign-in address.
     * @param  PersonRepository  $people  Makes the person.
     * @param  SystemAdmins  $systemAdmins  Gives the role.
     * @param  RoleGrantReader  $roleGrants  Who holds it now.
     * @param  Passwords  $passwords  Checks and sets the password.
     * @param  RoleGrantService  $grants  Gives the second sample sign-in their role.
     * @param  MembershipRepository  $memberships  Assigns their membership.
     * @param  MembershipStatuses  $statuses  Whether a membership covers them.
     * @param  AgreementDocuments  $agreements  The current version of each agreement.
     * @param  AgreementSignatures  $signatures  Records their signatures.
     * @param  PersonFixture  $personFixture  The day an adult was born on.
     * @param  ClockInterface  $clock  Now.
     */
    public function __construct(
        private RuntimeEnvironment $environment,
        private ConnectionInterface $database,
        private SignInAccounts $accounts,
        private SignInAddressRepository $signInAddresses,
        private PersonRepository $people,
        private SystemAdmins $systemAdmins,
        private RoleGrantReader $roleGrants,
        private Passwords $passwords,
        private RoleGrantService $grants,
        private MembershipRepository $memberships,
        private MembershipStatuses $statuses,
        private AgreementDocuments $agreements,
        private AgreementSignatures $signatures,
        private PersonFixture $personFixture,
        private ClockInterface $clock,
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
        $this->refuseInProduction();

        return $this->database->transaction(function () use ($address): Person {
            $person = $this->accounts->byAddress($address) ?? $this->made($address, new NewPerson(legalName: SampleAdmin::NAME, email: $address));
            if (! in_array($person->id, $this->roleGrants->lastingSystemAdmins(), true)) {
                $this->systemAdmins->grant($person);
            }
            if (! $this->passwords->matches($person, SampleAdmin::PASSWORD)) {
                $this->passwords->set($person, SampleAdmin::PASSWORD);
            }

            return $person;
        });
    }

    /**
     * The second sample sign-in, signing in with their sample address: the person who signs in with it, or
     * a new adult, holding the Membership role, covered by a membership and current in the agreements
     * named. What is already so is left as it is.
     *
     * @param  Plan  $plan  The plan of the membership assigned where none covers them.
     * @param  list<Document>  $agreements  The agreements they sign where they are not current in them.
     *
     * @throws \LogicException In production, when the address is held by somebody who may not sign in, or
     *                         when the Membership role is not in use.
     */
    public function sampleMembership(Plan $plan, array $agreements = []): Person
    {
        $this->refuseInProduction();
        $assigner = $this->sampleAdmin();

        return $this->database->transaction(function () use ($plan, $agreements, $assigner): Person {
            $address = SampleAdmin::MEMBERSHIP_ADDRESS;
            $person = $this->accounts->byAddress($address) ?? $this->made($address, new NewPerson(
                legalName: SampleAdmin::MEMBERSHIP_NAME,
                dateOfBirth: $this->personFixture->bornYearsAgo(34),
                email: $address,
                displayName: SampleAdmin::MEMBERSHIP_NAME,
            ));
            $held = $this->grants->grantRole($person, $this->membershipRole(), null, ActedBy::system());
            // A holding an admin gave another end since is theirs, and left as it is.
            if ($held instanceof Refusal && $held->code !== RefusalCode::RoleAlreadyHeld) {
                throw new \LogicException("The second sample sign-in's role was refused: {$held->devMessage}");
            }
            if (! $this->passwords->matches($person, SampleAdmin::MEMBERSHIP_PASSWORD)) {
                $this->passwords->set($person, SampleAdmin::MEMBERSHIP_PASSWORD);
            }
            $now = $this->clock->now();
            if (! $this->statuses->isCoveredAt($person, $now)) {
                $membership = $this->memberships->assign($person, $plan, 'The second sample sign-in.', null, ActedBy::person($assigner));
                if ($membership instanceof Refusal) {
                    throw new \LogicException("The second sample sign-in's membership was refused: {$membership->devMessage}");
                }
            }
            $toSign = array_values(array_filter($agreements, fn (Document $agreement): bool => ! $this->signatures->isCurrent($person, $agreement, $now)));
            foreach ($toSign === [] ? [] : $this->agreements->currentVersions($toSign) as $version) {
                $signed = $this->signatures->recordSignature(new RecordSignatureRequest($version, $person, $person->display_name, AgreementSigningPlace::Joining, null));
                if ($signed instanceof Refusal) {
                    throw new \LogicException("The second sample sign-in's signature was refused: {$signed->devMessage}");
                }
            }

            return $person;
        });
    }

    /**
     * Stop where the sample admins may not be made.
     *
     * @throws \LogicException In production.
     */
    private function refuseInProduction(): void
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('The sample admins are made only in development and in a test run.');
        }
    }

    /**
     * The Membership starting role, by its key.
     *
     * @throws \LogicException When it is not in use.
     */
    private function membershipRole(): Role
    {
        $key = StartingRoles::keyOf(StartingRoles::MEMBERSHIP) ?? throw new \LogicException('The membership role is a starting role with a key.');
        $role = $this->roleGrants->inUse()->where('starting_key', $key)->first();
        if (! $role instanceof Role) {
            throw new \LogicException('The Membership role is not in use, so the second sample sign-in cannot hold it.');
        }

        return $role;
    }

    /**
     * A new person signing in with an address.
     *
     * @param  string  $address  The address, which nobody who may sign in holds.
     * @param  NewPerson  $details  The person to make.
     *
     * @throws \LogicException When a person merged or suspended holds the address.
     */
    private function made(string $address, NewPerson $details): Person
    {
        if ($this->signInAddresses->isSignInAddressTaken($address)) {
            throw new \LogicException('A sample admin\'s address is held by somebody who may not sign in.');
        }
        $person = $this->people->create($details);
        if ($this->signInAddresses->changeOwnAddress($person, $address) !== SignInAddressResult::Changed) {
            throw new \LogicException('A new person is given a sign-in address nobody has.');
        }

        return $person;
    }
}
