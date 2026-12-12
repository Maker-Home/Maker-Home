<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\EnvironmentName;
use App\Enums\SignIn\SignInFactor;
use App\Services\SignInPages\PasswordChecks;
use App\Services\SignInPages\Passwords;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SignInPages\SampleAdmins;

/**
 * The development sign-in through a first-party frontend (docs/design.md OPS-37, SEC-21), as on the
 * server's page: on a development machine the token the frontend gets for a sign-in by password has the
 * role's powers live at once, with no second factor asked and none recorded, for a sample admin and for
 * anyone else, with a second factor set up or none, and no one is led to set one up; in a test run as it
 * normally is and in production the sample password is refused as too short, and a sample password stays
 * too short for anyone but a sample admin there too.
 */
final class DevelopmentSignInTest extends FrontendSignInTestCase
{
    use SampleAdmins;

    #[DataProvider('sampleAdmins')]
    public function test_on_a_developers_machine_the_token_of_the_sample_admins_sign_in_has_live_powers(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);

        $response = $this->signIn($shortName, $password);

        $response->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $headers = $this->tokenFor($this->handleOf($response));
        $this->callOperation('GET', $roleOperation, headers: $headers)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $headers)->assertStatus(200)
            ->assertJsonPath('rolePowersLive', true)
            ->assertJsonPath('factors.1.factor', 'developmentSignIn');
    }

    #[DataProvider('sampleAdmins')]
    public function test_in_a_test_run_and_in_production_the_sample_password_is_refused_as_too_short(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        foreach ([EnvironmentName::Testing, EnvironmentName::Production] as $environment) {
            $this->inEnvironment($environment);
            $before = count($this->sessionsOf($admin));

            $this->signIn($address, $password)
                ->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort')->assertJsonPath('error.message', PasswordChecks::TOO_SHORT);
            $this->assertCount($before, $this->sessionsOf($admin), $environment->value);
        }
    }

    #[DataProvider('sampleAdmins')]
    public function test_on_a_development_machine_another_role_holder_with_no_second_factor_gets_a_development_sign_in_and_is_not_led_to_set_one_up(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $other = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($other);
        $this->givePassword($other, $password);
        $this->inEnvironment(EnvironmentName::Local);
        $long = mb_strlen($password) >= $this->app->make(Passwords::class)->minPasswordLength($other);

        $response = $this->signIn($this->addressOf($other), $password);

        if ($long) {
            $response->assertStatus(200)->assertJsonPath('state', 'signedIn');
            $this->askCode($this->handleOf($response))['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', false);
            $sessions = $this->sessionsOf($other);
            $this->assertCount(1, $sessions);
            $this->assertNotNull($sessions[0]->provenAt(SignInFactor::DevelopmentSignIn));
        } else {
            // The password's own refusals stand: a sample password is too short for anyone but a sample admin.
            $response->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort');
            $this->assertSame([], $this->sessionsOf($other));
        }
    }

    public function test_on_a_development_machine_a_role_holder_with_an_authenticator_signs_in_with_the_password_alone_and_their_token_has_live_powers(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->grant($made['person']);
        $this->inEnvironment(EnvironmentName::Local);

        $response = $this->signIn($this->addressOf($made['person']), self::PASSWORD);

        $response->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->callOperation('GET', '/api/v1/roles', headers: $this->tokenFor($this->handleOf($response)))->assertStatus(200);
        $this->assertNotSame([], $this->factors->authenticatorsOf($made['person']), 'The authenticator set up stays in place.');
    }
}
