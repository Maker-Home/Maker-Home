<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * All permissions is every permission a role can give and nothing more (docs/design.md PRM-3, PRM-7, SEC-61,
 * MEM-14, MEM-21): what the code refuses a person on their own record it refuses a holder of the global admin
 * permission too. Each limit is asked through its operation, by a system admin on their own record, and
 * nothing is written: merging their own record with one that holds a permission they lack, which a
 * system admin never does, so a system admin merges a record into their own, changing their own sign-in address by the
 * admin's operation, resetting their own second factor, giving free months to their own membership, and
 * extending the grace of their own membership. Their own roles, a raise of a role or a certification they
 * hold, and the five limits of a private photo, a legal name and a date of birth are held where those parts
 * are tested (`GlobalAdminHasAllTest`, `RolesOperationsTest`, `CertificationPermissionsSetTest`,
 * `PrivateDetailsTest`), and granting oneself a certification that carries permissions or that a role one
 * holds needs where those are (`CarriedPermissionGrantsTest`, `RoleNeedsOperationsTest`).
 */
final class OwnRecordLimitsTest extends MembershipsTestCase
{
    private const string REASON = 'Between jobs; will pay at the end of the month.';

    public function test_a_system_admin_merges_a_record_that_holds_a_role_and_a_plain_one_into_their_own(): void
    {
        [$admin, $as] = $this->systemAdmin();
        $other = $this->people->withSignIn();
        $this->grantRoleWithPermissions($other, self::everyPermissionOf([Area::Events]));
        $plain = $this->people->person();

        $this->callOperation('POST', '/api/v1/people/'.$admin->public_id.'/mergeWithSignIn', ['mergedPersonId' => $other->public_id, 'keepSignInOfPersonId' => $admin->public_id], $this->withTagOf('/api/v1/people/'.$admin->public_id, $as))
            ->assertStatus(200)->assertJsonPath('id', $admin->public_id);
        $this->callOperation('POST', '/api/v1/people/'.$admin->public_id.'/mergeWithSignIn', ['mergedPersonId' => $plain->public_id, 'keepSignInOfPersonId' => $admin->public_id], $this->withTagOf('/api/v1/people/'.$admin->public_id, $as))
            ->assertStatus(200)->assertJsonPath('id', $admin->public_id);

        $this->assertNull($this->stored(Person::class)->whereKey($admin->id)->value('merged_into_person_id'));
        $this->assertSame($admin->id, $this->stored(Person::class)->whereKey($other->id)->value('merged_into_person_id'));
        $this->assertSame($admin->id, $this->stored(Person::class)->whereKey($plain->id)->value('merged_into_person_id'));
    }

    public function test_a_system_admin_does_not_change_their_own_sign_in_address_by_the_admins_operation(): void
    {
        [$admin, $as] = $this->systemAdmin();
        $this->callOperation('POST', '/api/v1/people/'.$admin->public_id.'/changeSignInAddress', ['newAddress' => 'mine-'.$this->unknownId()->value.'@example.org', 'idTypeSeen' => 'Passport'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $admin->id)->count());
    }

    public function test_a_system_admin_does_not_reset_their_own_second_factor(): void
    {
        [$admin, $as] = $this->systemAdmin();

        $this->callOperation('POST', '/api/v1/people/'.$admin->public_id.'/secondFactors/reset', headers: $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownSecondFactor');

        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($admin));
    }

    public function test_a_system_admin_does_not_give_free_months_to_their_own_membership(): void
    {
        [$admin, $as] = $this->systemAdmin();
        $own = $this->fixture->inGoodStanding(holder: $admin);

        $this->callOperation('POST', '/api/v1/memberships/'.$own->public_id.'/freeMonthGrants', ['months' => 1, 'reason' => self::REASON], [...$as, 'Idempotency-Key' => 'own-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->where('membership_id', $own->id)->count());
    }

    public function test_a_system_admin_does_not_extend_the_grace_of_their_own_membership(): void
    {
        [$admin, $as] = $this->systemAdmin();
        $own = $this->app->make(MembershipRepository::class)->create(new NewMembership($admin, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $own);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(MembershipRepository::class)->recordPeriod($own, $this->fixture->day(-33), $this->fixture->day(-3), MembershipWriter::Payment));

        $this->callOperationFromRead('PUT', '/api/v1/memberships/'.$own->public_id.'/graceExtension', ['until' => $this->fixture->day(5), 'reason' => self::REASON], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(GraceExtension::class)->where('membership_id', $own->id)->count());
    }

    /**
     * A person signed in with a second factor set up and just proven, who holds a role carrying the global
     * admin permission alone.
     *
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    private function systemAdmin(): array
    {
        return $this->signedIn([Permission::SystemGlobalAdmin]);
    }
}
