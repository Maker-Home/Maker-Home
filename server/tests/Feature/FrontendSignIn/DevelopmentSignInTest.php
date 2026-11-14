<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\EnvironmentName;
use App\Models\People\Person;
use App\Services\SignInPages\PasswordProofs;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\SampleAdminFixture;

/**
 * The sample admin's development sign-in through a first-party frontend (docs/design.md OPS-37, D192,
 * SEC-21), as on the server's page: on a developer's machine the token the frontend gets for that sign-in
 * has the role's powers live at once, with no second factor asked and none recorded; in a test run as it
 * normally is and in production the sample password is refused as too short; another role holder with the
 * sample password is never treated so; and a sample admin who has set up a second factor is asked for it.
 *
 * The sample admin is one person for the whole run, so a test that sets a second factor up on them
 * removes it before it ends.
 */
final class DevelopmentSignInTest extends FrontendSignInTestCase
{
    public function test_on_a_developers_machine_the_token_of_the_sample_admins_sign_in_has_live_powers(): void
    {
        $this->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);

        $answer = $this->signIn(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);

        $answer->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $headers = $this->tokenFor($this->handleOf($answer));
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $headers)->assertStatus(200)
            ->assertJsonPath('rolePowersLive', true)
            ->assertJsonPath('factors.1.factor', 'developmentSignIn');
    }

    public function test_in_a_test_run_and_in_production_the_sample_password_is_refused_as_too_short(): void
    {
        $admin = $this->sampleAdmin();
        foreach ([EnvironmentName::Testing, EnvironmentName::Production] as $environment) {
            $this->inEnvironment($environment);
            $before = count($this->sessionsOf($admin));

            $this->signIn(SampleAdmin::ADDRESS, SampleAdmin::PASSWORD)
                ->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort')->assertJsonPath('error.message', PasswordProofs::TOO_SHORT);
            $this->assertCount($before, $this->sessionsOf($admin), $environment->value);
        }
    }

    public function test_on_a_developers_machine_another_role_holder_with_the_sample_password_is_refused_as_too_short(): void
    {
        $other = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->make($other);
        $this->givePassword($other, SampleAdmin::PASSWORD);
        $this->inEnvironment(EnvironmentName::Local);

        $this->signIn($this->addressOf($other), SampleAdmin::PASSWORD)->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort');
        $this->assertSame([], $this->sessionsOf($other));
    }

    public function test_on_a_developers_machine_a_sample_admin_with_a_second_factor_is_asked_for_it(): void
    {
        $admin = $this->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);
        $this->withAuthenticator($admin);
        try {
            $this->givePassword($admin, SampleAdmin::PASSWORD);
            $before = $this->sessionsOf($admin);

            $asked = $this->signIn(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);

            $asked->assertStatus(200)->assertJsonPath('state', 'secondFactorNeeded');
            $this->assertCount(count($before), $this->sessionsOf($admin), 'Nothing is signed in on the password alone.');
        } finally {
            foreach ($this->factors->authenticatorsOf($admin) as $authenticator) {
                $this->factors->removeAuthenticator($authenticator);
            }
            $this->sampleAdmin();
        }
    }

    /**
     * The sample admin, as the sample data makes them, with the sample password.
     */
    private function sampleAdmin(): Person
    {
        return $this->app->make(SampleAdminFixture::class)->sampleAdmin();
    }
}
