<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Support\Refusal;

/**
 * What the browser specs of the portal's shell, profile and security pages build on
 * (docs/codingStandards.md, Browser tests; `docs/requirements/portal.md`): a member who signs in with a
 * password and holds a membership in good standing, and a guardian and their child who each sign in
 * with a password, the child under 18, each made through the services an operation calls.
 *
 * Every name and address carries a random tail through the fixtures it leans on, so what one spec makes
 * never meets what another made. The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class PortalGroundScreensFixture
{
    /** The child's age today: under 18, and old enough to sign in with an address of their own. */
    public const int CHILD_AGE = 14;

    /**
     * @param  SignInPagesFixture  $signIns  People who sign in with a password.
     * @param  PersonFixture  $people  A child who signs in.
     * @param  MembershipFixture  $memberships  A membership in good standing.
     * @param  GuardianshipRepository  $guardianships  Ties the guardian to the child.
     * @param  Passwords  $passwords  Gives the child a password.
     * @param  SignInAddressRepository  $signInAddresses  The child's sign-in address.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private PersonFixture $people,
        private MembershipFixture $memberships,
        private GuardianshipRepository $guardianships,
        private Passwords $passwords,
        private SignInAddressRepository $signInAddresses,
    ) {}

    /**
     * A member who signs in with a password and holds a membership in good standing today, with the name
     * the pages show them by.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, membership: Membership, name: string}
     */
    public function member(string $password): array
    {
        $made = $this->signIns->withPassword($password);

        return [...$made, 'membership' => $this->memberships->inGoodStanding(null, $made['person']), 'name' => $made['person']->display_name];
    }

    /**
     * A guardian and their child, each signing in with a password of their own.
     *
     * @param  string  $password  The password both sign in with, long enough for any account.
     * @return array{guardian: Person, guardianAddress: string, child: Person, childAddress: string}
     *
     * @throws \LogicException When the guardianship is refused, or the child has no sign-in address.
     */
    public function guardianAndChild(string $password): array
    {
        $guardian = $this->signIns->withPassword($password);
        $child = $this->people->withSignIn(self::CHILD_AGE);
        $this->passwords->set($child, $password);
        $childAddress = $this->signInAddresses->findForPerson($child)->value ?? throw new \LogicException('The fixture\'s child has a sign-in address.');
        $tied = $this->guardianships->add($guardian['person'], $child);
        if ($tied instanceof Refusal) {
            throw new \LogicException('The fixture\'s guardianship was refused: '.$tied->devMessage);
        }

        return [
            'guardian' => $guardian['person'],
            'guardianAddress' => $guardian['address'],
            'child' => $child,
            'childAddress' => $childAddress,
        ];
    }
}
