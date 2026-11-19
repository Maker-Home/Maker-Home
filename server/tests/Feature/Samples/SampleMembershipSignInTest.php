<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\Permission;
use App\Enums\EnvironmentName;
use App\Enums\Memberships\Standing;
use App\Models\Permissions\Role;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Permissions\StartingRoles;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\Samples\OrganizationSamples;
use Tests\Feature\FrontendSignIn\FrontendSignInTestCase;

/**
 * The second sample sign-in of a developer's machine (docs/design.md OPS-37): after a load of the samples
 * the person who signs in as `membership` is there, an adult member in good standing who signed the
 * waiver, holding the Membership role with no limit and no end and no other role; the load's output names
 * them, and a second load adds nothing. On a developer's machine they sign in through a first-party
 * frontend with no second factor asked and the role's powers live: they reach what the role gives, are
 * refused what it does not, and hold the permissions any holder of the role holds, from which the admin's
 * menu is drawn.
 */
final class SampleMembershipSignInTest extends FrontendSignInTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // As for the other sample people: the class's own settings name no waiver, which the load needs.
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, OrganizationSamples::WAIVER);
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('signs in with '.SampleAdmin::MEMBERSHIP_ADDRESS.', or as '.SampleAdmin::MEMBERSHIP_SHORT_NAME.' on a developer\'s machine, with the password '.SampleAdmin::MEMBERSHIP_PASSWORD.'.', $output);
    }

    public function test_after_a_load_the_second_sample_sign_in_is_a_member_in_good_standing_holding_the_membership_role_alone(): void
    {
        $person = $this->app->make(SignInAccounts::class)->byAddress(SampleAdmin::MEMBERSHIP_ADDRESS);
        $this->assertNotNull($person);
        $this->assertSame(SampleAdmin::MEMBERSHIP_NAME, $person->display_name);

        $held = $this->app->make(RoleGrantService::class)->heldBy($person);
        $this->assertCount(1, $held, 'One role and no other.');
        $this->assertSame(StartingRoles::keyOf(StartingRoles::MEMBERSHIP), $held[0]->role->starting_key);
        $this->assertNull($held[0]->grant->ends_at);
        $this->assertNull($held[0]->grant->limit_type);
        $this->assertSame(Standing::Good, $this->app->make(MembershipStandings::class)->personNow($person)->standing);
        $waiver = $this->app->make(AgreementBook::class)->find(OrganizationSamples::WAIVER);
        $this->assertNotNull($waiver);
        $this->assertTrue($this->app->make(AgreementSignatures::class)->isCurrent($person, $waiver, new \DateTimeImmutable));
        $this->assertNotNull($person->date_of_birth);
        $this->assertGreaterThanOrEqual(18, (new \DateTimeImmutable($person->date_of_birth))->diff(new \DateTimeImmutable)->y);

        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Sample people: 0 made', $output, 'A later load adds nothing.');
        $this->assertCount(1, $this->app->make(RoleGrantService::class)->heldBy($person));
    }

    public function test_on_a_developers_machine_they_sign_in_with_live_powers_and_reach_what_the_role_gives_and_nothing_else(): void
    {
        $this->inEnvironment(EnvironmentName::Local);

        $answer = $this->signIn(SampleAdmin::MEMBERSHIP_SHORT_NAME, SampleAdmin::MEMBERSHIP_PASSWORD);

        $answer->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $headers = $this->tokenFor($this->handleOf($answer));
        $this->callOperation('GET', '/api/v1/people', headers: $headers)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403);
        $current = $this->callOperation('GET', '/api/v1/tokens/current', headers: $headers)->assertStatus(200)
            ->assertJsonPath('rolePowersLive', true)
            ->assertJsonPath('factors.1.factor', 'developmentSignIn');
        $role = $this->app->make(RoleHoldings::class)->inUse()->where('starting_key', StartingRoles::keyOf(StartingRoles::MEMBERSHIP))->sole();
        $this->assertInstanceOf(Role::class, $role);
        $given = array_map(static fn (Permission $permission): string => $permission->value, $this->app->make(RoleHoldings::class)->gives($role));
        $standing = array_map(static fn (Permission $permission): string => $permission->value, array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->heldInGoodStanding()));
        $expected = array_values(array_unique([...$given, ...$standing]));
        $held = $current->json('permissionsHeld');
        sort($expected);
        sort($held);
        $this->assertSame($expected, $held, 'The permissions any holder of the role in good standing holds, and no other.');
    }
}
