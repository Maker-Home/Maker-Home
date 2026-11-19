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
 * The sample admins' development sign-in through a first-party frontend (docs/design.md OPS-37, SEC-21),
 * as on the server's page: on a developer's machine the token the frontend gets for that sign-in
 * has the role's powers live at once, with no second factor asked and none recorded; in a test run as it
 * normally is and in production the sample password is refused as too short; another role holder with the
 * sample password is never treated so; and a sample admin who has set up a second factor is asked for it.
 * Each is pinned for each sample admin, but for the other role holder.
 *
 * Each sample admin is one person for the whole run, so a test that sets a second factor up on them
 * removes it before it ends.
 */
final class DevelopmentSignInTest extends FrontendSignInTestCase
{
    use SampleAdmins;

    #[DataProvider('sampleAdmins')]
    public function test_on_a_developers_machine_the_token_of_the_sample_admins_sign_in_has_live_powers(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);

        $answer = $this->signIn($shortName, $password);

        $answer->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $headers = $this->tokenFor($this->handleOf($answer));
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
    public function test_on_a_developers_machine_another_role_holder_with_a_sample_password_gets_an_ordinary_sign_in_and_never_a_development_one(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $other = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->make($other);
        $this->givePassword($other, $password);
        $this->inEnvironment(EnvironmentName::Local);
        $long = mb_strlen($password) >= $this->app->make(Passwords::class)->minPasswordLength($other);

        $answer = $this->signIn($this->addressOf($other), $password);

        if ($long) {
            // A password long enough for anyone signs them in as it would anybody: a role holder with no second factor.
            $answer->assertStatus(200)->assertJsonPath('state', 'signedIn');
            $this->askCode($this->handleOf($answer))['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', true);
        } else {
            $answer->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort');
        }
        foreach ($this->sessionsOf($other) as $session) {
            $this->assertNull($session->provenAt(SignInFactor::DevelopmentSignIn), 'Never a development sign-in.');
        }
        $this->assertCount($long ? 1 : 0, $this->sessionsOf($other));
    }

    #[DataProvider('sampleAdmins')]
    public function test_on_a_developers_machine_a_sample_admin_with_a_second_factor_is_asked_for_it(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);
        $this->withAuthenticator($admin);
        try {
            $this->givePassword($admin, $password);
            $before = $this->sessionsOf($admin);

            $asked = $this->signIn($shortName, $password);

            $asked->assertStatus(200)->assertJsonPath('state', 'secondFactorNeeded');
            $this->assertCount(count($before), $this->sessionsOf($admin), 'Nothing is signed in on the password alone.');
        } finally {
            foreach ($this->factors->authenticatorsOf($admin) as $authenticator) {
                $this->factors->removeAuthenticator($authenticator);
            }
            $this->sampleAdminAt($address);
        }
    }
}
