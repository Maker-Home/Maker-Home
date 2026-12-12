<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Referrals\Referral;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The starting roles read one person's referrals (docs/design.md PRM-3, REF-4): each of the six starting
 * roles but the system admin, which lists every referral, also lists those another person made,
 * `listPersonReferrals`; a role an admin made that gives the permission to list every referral alone is
 * still refused one person's.
 */
final class StartingRolesPersonReferralsTest extends MembershipsTestCase
{
    /** The six starting roles that read one person's referrals, by their starting names. */
    private const array READERS = [StartingRoles::BOARD, StartingRoles::MEMBERSHIP, 'Treasurer', StartingRoles::EVENTS, 'Communications', 'Employee'];

    public function test_each_of_the_six_starting_roles_reads_another_persons_referrals(): void
    {
        $member = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->sole();
        $made = $this->referral($member);

        foreach (self::READERS as $name) {
            $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/referrals', null, $this->holding($name))->assertStatus(200)
                ->assertJsonPath('items.0.id', $made->public_id);
        }
    }

    public function test_a_role_an_admin_made_with_the_permission_to_list_every_referral_alone_is_refused_one_persons(): void
    {
        $member = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->sole();
        $this->referral($member);
        [, $admin] = $this->signedIn([Permission::MembersReferralView]);

        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/referrals', null, $admin)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * The headers of a new person signed in who holds a starting role, with a second factor just proven.
     *
     * @param  string  $name  The starting role's name.
     * @return array<string, string>
     */
    private function holding(string $name): array
    {
        $made = $this->callers->signedIn();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf($name))->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($made['person'], $role, null, ActedBy::system()));
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * A referral by a member of a new person who joined, written as placing writes one.
     *
     * @param  Person  $referrer  The member.
     */
    private function referral(Person $referrer): Referral
    {
        $membership = $this->fixture->inGoodStanding();
        $referral = new Referral(['referrer_person_id' => $referrer->id, 'referred_person_id' => $membership->person_id, 'membership_id' => $membership->id, 'code' => 'AB'.strtoupper(bin2hex(random_bytes(3)))]);
        DB::transaction(static fn (): bool => $referral->save());

        return $referral;
    }
}
