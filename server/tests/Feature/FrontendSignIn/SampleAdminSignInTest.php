<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Enums\EnvironmentName;
use App\Enums\SignIn\SignInFactor;
use App\Services\SignInPages\PasswordChecks;
use App\Services\SignInPages\SignInFlows;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\SampleAdminFixture;

/**
 * The sample admin of a developer's machine through a first-party frontend (docs/design.md OPS-37, D192),
 * exactly as the sign-in page lets them: there, `admin` with the password `admin` signs the sample admin
 * in, recorded as a development sign-in with no second factor asked, and a wrong password for `admin` is
 * the ordinary refusal; in a test run as it normally is and in production `admin` is an address nobody
 * has, and the sample password is too short to sign in even at the full address.
 */
final class SampleAdminSignInTest extends FrontendSignInTestCase
{
    public function test_on_a_developers_machine_admin_with_admin_signs_the_sample_admin_in_with_a_development_sign_in(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);
        $before = count($this->openSessionsOf($admin));

        $answer = $this->signIn(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);

        $answer->assertStatus(200)->assertExactJson(['state' => 'signedIn']);
        $sessions = $this->openSessionsOf($admin);
        $this->assertCount($before + 1, $sessions);
        $session = $sessions[count($sessions) - 1];
        $this->assertNotNull($session->provenAt(SignInFactor::Password));
        $this->assertNotNull($session->provenAt(SignInFactor::DevelopmentSignIn));
        $this->assertNull($session->secondFactorProvenAt());
        $this->askCode($this->handleOf($answer))['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', false);
    }

    public function test_on_a_developers_machine_a_wrong_password_for_admin_is_the_ordinary_refusal(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);
        $before = count($this->openSessionsOf($admin));

        $this->signIn(SampleAdmin::SHORT_NAME, 'not the password of anybody')
            ->assertStatus(422)->assertJsonPath('error.code', 'signInRefused')->assertJsonPath('error.message', SignInFlows::WRONG);
        $this->assertCount($before, $this->openSessionsOf($admin));
    }

    public function test_in_a_test_run_and_in_production_admin_is_nobody_and_the_sample_password_is_too_short(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        foreach ([EnvironmentName::Testing, EnvironmentName::Production] as $environment) {
            $this->inEnvironment($environment);
            $before = count($this->openSessionsOf($admin));

            $short = $this->signIn(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);
            $full = $this->signIn(SampleAdmin::ADDRESS, SampleAdmin::PASSWORD);

            $short->assertStatus(422)->assertJsonPath('error.code', 'signInRefused');
            $full->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort')->assertJsonPath('error.message', PasswordChecks::TOO_SHORT);
            $this->assertCount($before, $this->openSessionsOf($admin), $environment->value);
        }
    }
}
