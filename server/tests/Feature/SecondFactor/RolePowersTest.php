<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Contracts\Permissions\RolePowers;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\SecondFactor\SessionRolePowers;
use App\Support\Api\Caller;
use App\Support\SignIn\SignInSettings;

/**
 * A role's powers and their two timers (docs/design.md SEC-2, SEC-21, PRM-11), through the whole API
 * layer and the real permission function: a role counts only in a browser's session where a second
 * factor was proven, for a set time after it and a shorter time idle. Where only a role would give the
 * permission and its powers are not live, the answer is that the second factor is needed, on an
 * operation and on a record alike; what a person may do as a member is untouched.
 */
final class RolePowersTest extends SecondFactorTestCase
{
    public function test_an_admin_with_no_factor_proven_is_told_a_second_factor_is_needed_on_an_operation_and_on_a_record(): void
    {
        $admin = $this->withAuthenticator()['person'];
        $this->giveRole($admin, [Area::Members->value => Level::View]);
        $member = $this->people->withSignIn();
        $signedIn = $this->callers->signedIn($admin, secondFactor: false);

        $list = $this->callOperation('GET', '/api/v1/people', headers: $signedIn['headers']);
        $record = $this->callOperation('GET', '/api/v1/people/'.$member->public_id, headers: $signedIn['headers']);
        $own = $this->callOperation('GET', '/api/v1/people/'.$admin->public_id, headers: $signedIn['headers']);

        $list->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $record->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $own->assertStatus(200)->assertJsonPath('id', $admin->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value, headers: $signedIn['headers'])->assertStatus(404);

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
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $signedIn['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id, headers: $signedIn['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);
    }

    public function test_powers_lapse_after_the_idle_time_even_with_no_call_since_the_reauthentication_and_return_when_it_is_proven_again(): void
    {
        $admin = $this->people->withSignIn();
        $this->giveRole($admin);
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
        $this->giveRole($admin);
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

    public function test_a_personal_token_a_key_and_a_session_that_is_not_the_callers_have_no_powers(): void
    {
        $admin = $this->people->withSignIn();
        $this->giveRole($admin);
        $powers = $this->app->make(RolePowers::class);
        $other = $this->callers->signedIn();

        $this->assertInstanceOf(SessionRolePowers::class, $powers, 'The one real answer is bound, and nothing stands in for it.');
        $this->assertFalse(class_exists('App\\Support\\Permissions\\LiveRolePowers'));
        $this->assertTrue($powers->areLive($this->callers->caller($admin)));
        $this->assertFalse($powers->areLive($this->callers->caller($admin, TokenScope::PersonalToken)));
        $this->assertFalse($powers->areLive(new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->ids->next())));
        $this->assertFalse($powers->areLive(new Caller(CredentialType::Token, $admin->publicId(), $other['session']->publicId(), [TokenScope::Everything])));
        $this->assertFalse($powers->areLive(new Caller(CredentialType::Token, $admin->publicId(), $this->ids->next(), [TokenScope::Everything])));
    }

    public function test_a_reauthentication_counts_only_for_a_person_who_has_a_second_factor_set_up(): void
    {
        $admin = $this->people->withSignIn();
        $this->giveRole($admin);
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
        $this->giveRole($admin);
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
