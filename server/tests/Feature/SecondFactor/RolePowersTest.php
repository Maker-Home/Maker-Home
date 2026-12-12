<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\RolePowers;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\People\Suspension;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SecondFactor\SessionRolePowers;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Permissions\RoleDefinition;
use App\Support\SignIn\SignInSettings;

/**
 * A role's powers and their two timers (docs/design.md SEC-2, SEC-21, PRM-11), through the whole API
 * layer and the real permission function: a role counts in a browser's session where a second factor was
 * proven, for a set time after it and a shorter time idle, and for a personal token while its person has a
 * second factor set up, with no timer, read at each call. Where only a role would give the
 * permission and its powers are not live, the answer is that the second factor is needed, on an
 * operation, on a record and on an id of nobody alike; what a person may do as a member is untouched.
 */
final class RolePowersTest extends SecondFactorTestCase
{
    public function test_an_admin_with_no_factor_proven_is_told_a_second_factor_is_needed_on_an_operation_and_on_a_record(): void
    {
        $admin = $this->withAuthenticator()['person'];
        $this->grantRoleTo($admin, [Permission::MembersPersonListView, Permission::MembersPersonView]);
        $member = $this->people->withSignIn();
        $signedIn = $this->callers->signedIn($admin, secondFactor: false);

        $list = $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers']);
        $record = $this->callOperation('GET', '/api/v1/people/'.$member->public_id, headers: $signedIn['headers']);
        $own = $this->callOperation('GET', '/api/v1/people/'.$admin->public_id, headers: $signedIn['headers']);

        $list->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $record->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $own->assertStatus(200)->assertJsonPath('id', $admin->public_id);
        $nobody = $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value, headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame($record->json('error'), $nobody->json('error'), 'A record and an id of nobody are answered alike.');

        $this->callers->proveSecondFactor($signedIn['session']);

        $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id, headers: $signedIn['headers'])->assertStatus(200)->assertJsonPath('id', $member->public_id);
    }

    public function test_a_member_without_a_role_is_refused_as_lacking_the_permission_and_keeps_their_own_operations(): void
    {
        $member = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        $signedIn = $this->callers->signedIn($member, secondFactor: false);

        $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id, headers: $signedIn['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);
    }

    public function test_powers_lapse_after_the_idle_time_even_with_no_call_since_the_reauthentication_and_return_when_it_is_proven_again(): void
    {
        $admin = $this->people->withSignIn();
        $this->grantRoleTo($admin);
        $signedIn = $this->callers->signedIn($admin);
        $idle = $this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS);

        $this->travel($idle + 60)->seconds();
        $lapsed = $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers']);
        $still = $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers']);

        $lapsed->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $still->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', '/api/v1/people/'.$admin->public_id, headers: $signedIn['headers'])->assertStatus(200);
        $this->callers->proveSecondFactor($signedIn['session']);
        $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers'])->assertStatus(200);
    }

    public function test_powers_lapse_at_their_greatest_age_while_the_session_is_in_use(): void
    {
        $this->settings->set(SignInSettings::ROLE_POWERS_IDLE_SECONDS, 600);
        $this->settings->set(SignInSettings::ROLE_POWERS_SECONDS, 1500);
        $admin = $this->people->withSignIn();
        $this->grantRoleTo($admin);
        $signedIn = $this->callers->signedIn($admin);

        foreach ([500, 500, 450] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers'])->assertStatus(200);
        }
        $this->travel(100)->seconds();
        $aged = $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers']);

        $aged->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200)->assertJsonPath('rolePowersLive', false);
        $this->callers->proveSecondFactor($signedIn['session']);
        $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers'])->assertStatus(200);
    }

    public function test_a_key_and_a_session_that_is_not_the_callers_have_no_powers_and_a_personal_token_has_them_while_its_person_has_a_factor(): void
    {
        $admin = $this->people->withSignIn();
        $this->grantRoleTo($admin);
        $powers = $this->app->make(RolePowers::class);
        $other = $this->callers->signedIn();

        $this->assertInstanceOf(SessionRolePowers::class, $powers, 'The one real answer is bound, and nothing stands in for it.');
        $this->assertFalse(class_exists('App\\Support\\Permissions\\LiveRolePowers'));
        $this->assertTrue($powers->isLive($this->callers->caller($admin)));
        $this->assertTrue($powers->isLive($this->callers->personalTokenCaller($admin)), 'The admin has a factor set up.');
        $this->assertFalse($powers->isLive($this->callers->personalTokenCaller($this->people->withSignIn())), 'A person with none set up.');
        $this->assertFalse($powers->isLive(new Caller(CredentialType::PersonalToken, $admin->publicId(), $other['session']->publicId(), [TokenScope::Everything])), 'A session not the token\'s own.');
        $this->assertFalse($powers->isLive(new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->ids->next())));
        $this->assertFalse($powers->isLive(new Caller(CredentialType::Token, $admin->publicId(), $other['session']->publicId(), [TokenScope::Everything])));
        $this->assertFalse($powers->isLive(new Caller(CredentialType::Token, $admin->publicId(), $this->ids->next(), [TokenScope::Everything])));
    }

    public function test_an_admins_personal_token_does_admin_work_with_no_timer_while_a_factor_is_set_up_and_is_asked_one_without_and_after_a_reset(): void
    {
        $this->settings->set(SignInSettings::ROLE_POWERS_IDLE_SECONDS, 600);
        $this->settings->set(SignInSettings::ROLE_POWERS_SECONDS, 1500);
        $admin = $this->withAuthenticator()['person'];
        $this->grantRoleTo($admin, [Permission::MembersPersonListView, Permission::MembersPersonView]);
        $member = $this->people->withSignIn();
        $personal = $this->callers->withPersonalToken($admin);
        $without = $this->people->withSignIn();
        $this->grantRoleTo($without, [Permission::MembersPersonListView, Permission::MembersPersonView]);
        $noFactor = $this->callers->withPersonalToken($without);

        $this->callOperation('GET', '/api/v1/people', headers: $personal['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id, headers: $personal['headers'])->assertStatus(200)->assertJsonPath('id', $member->public_id);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200)->assertJsonPath('rolePowersLive', true)->assertJsonPath('rolePowersUntil', null);
        $this->travel(3600)->seconds();
        $this->callOperation('GET', '/api/v1/people', headers: $personal['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people', headers: $noFactor['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', '/api/v1/people/'.$without->public_id, headers: $noFactor['headers'])->assertStatus(200);

        $this->assertTrue($this->factors->reset($admin, ActedBy::person($this->people->withSignIn())));

        $this->callOperation('GET', '/api/v1/people', headers: $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200)->assertJsonPath('rolePowersLive', false);
        $this->callOperation('GET', '/api/v1/people/'.$admin->public_id, headers: $personal['headers'])->assertStatus(200);
    }

    public function test_an_admins_personal_token_loses_a_roles_powers_when_the_role_ends_and_is_refused_once_its_person_is_suspended(): void
    {
        $admin = $this->withAuthenticator()['person'];
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, [Permission::MembersPersonListView, Permission::MembersPersonView]));
        $grant = $this->app->make(RoleGrantService::class)->grantRole($admin, $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);
        $personal = $this->callers->withPersonalToken($admin);
        $this->callOperation('GET', '/api/v1/people', headers: $personal['headers'])->assertStatus(200);

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));

        $this->callOperation('GET', '/api/v1/people', headers: $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertInstanceOf(Suspension::class, $this->app->make(SuspensionRepository::class)->suspend($admin, 'For the test.', ActedBy::person($this->people->withSignIn())));
        $this->callOperation('GET', '/api/v1/people/'.$admin->public_id, headers: $personal['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertTrue($this->app->make(SuspensionRepository::class)->reinstate($admin, ActedBy::person($this->people->withSignIn())));
        $this->callOperation('GET', '/api/v1/people/'.$admin->public_id, headers: $personal['headers'])->assertStatus(401);
    }

    public function test_a_reauthentication_counts_only_for_a_person_who_has_a_second_factor_set_up(): void
    {
        $admin = $this->people->withSignIn();
        $this->grantRoleTo($admin);
        $signedIn = $this->callers->signedIn($admin);
        $authenticators = $this->factors->authenticatorsOf($admin);

        foreach ($authenticators as $authenticator) {
            $this->factors->removeAuthenticator($authenticator);
        }

        $this->assertNotNull($this->stored($signedIn['session'])->authenticator_code_proven_at);
        $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }

    public function test_the_current_token_says_the_powers_are_not_live_once_the_last_factor_is_removed(): void
    {
        $admin = $this->people->withSignIn();
        $this->grantRoleTo($admin);
        $signedIn = $this->callers->signedIn($admin);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200)->assertJsonPath('rolePowersLive', true);

        foreach ($this->factors->authenticatorsOf($admin) as $authenticator) {
            $this->factors->removeAuthenticator($authenticator);
        }
        $token = $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers']);

        $token->assertStatus(200)->assertJsonPath('rolePowersLive', false)->assertJsonPath('rolePowersUntil', null);
        $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }
}
