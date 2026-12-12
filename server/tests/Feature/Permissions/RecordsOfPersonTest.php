<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;

/**
 * The records of the other parts that belong to one person, as the real permission function reaches
 * them (docs/design.md PRM-15, SEC-10): a membership through its holder and a sign-in session through
 * the person it signs in.
 */
final class RecordsOfPersonTest extends PermissionsTestCase
{
    public function test_a_membership_is_reached_through_its_holder(): void
    {
        $authorizer = $this->app->make(Authorizer::class);
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $holder = $this->person();

        $this->assertTrue($authorizer->checkRecord($this->callerOf($holder), Permission::MembersMembershipMineView, self::membershipOf($holder)));
        $this->assertTrue($authorizer->checkRecord($this->callerOf($payer), Permission::MembersMembershipMineView, self::membershipOf($adult)));
        $this->assertNotTrue($authorizer->checkRecord($this->callerOf($this->person()), Permission::MembersMembershipMineView, self::membershipOf($holder)));
    }

    public function test_a_sign_in_session_is_reached_by_its_own_person_and_no_one_else(): void
    {
        $authorizer = $this->app->make(Authorizer::class);
        $person = $this->person();
        $session = new SignInSession(['person_id' => $person->id]);

        $this->assertTrue($authorizer->checkRecord($this->callerOf($person), Permission::MembersSignInMineView, $session));
        $this->assertNotTrue($authorizer->checkRecord($this->callerOf($this->person()), Permission::MembersSignInMineView, $session));
    }

    /**
     * A membership held by a person, not stored: the permission function reads only whose it is.
     *
     * @param  Person  $holder  Who holds it.
     */
    private static function membershipOf(Person $holder): Membership
    {
        return new Membership(['person_id' => $holder->id, 'payer_person_id' => $holder->id]);
    }
}
