<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Enums\EnvironmentName;
use App\Enums\SignIn\SignInFactor;
use App\Services\SignInPages\PasswordChecks;
use App\Services\SignInPages\SignInFlows;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SignInPages\SampleAdmins;

/**
 * Each sample admin of a developer's machine through a first-party frontend (docs/design.md OPS-37),
 * exactly as the sign-in page lets them: there, the short name with the sample password signs the sample
 * admin in, recorded as a development sign-in with no second factor asked, and a wrong password for the
 * short name is the ordinary refusal; in a test run as it normally is and in production the short name is
 * an address nobody has, and the sample password is refused as too short even at the full address.
 */
final class SampleAdminSignInTest extends FrontendSignInTestCase
{
    use SampleAdmins;

    #[DataProvider('sampleAdmins')]
    public function test_on_a_developers_machine_the_short_name_with_its_password_signs_the_sample_admin_in_with_a_development_sign_in(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);
        $before = count($this->openSessionsOf($admin));

        $response = $this->signIn($shortName, $password);

        $response->assertStatus(200)->assertExactJson(['state' => 'signedIn']);
        $sessions = $this->openSessionsOf($admin);
        $this->assertCount($before + 1, $sessions);
        $session = $sessions[count($sessions) - 1];
        $this->assertNotNull($session->provenAt(SignInFactor::Password));
        $this->assertNotNull($session->provenAt(SignInFactor::DevelopmentSignIn));
        $this->assertNull($session->secondFactorProvenAt());
        $this->askCode($this->handleOf($response))['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', false);
    }

    #[DataProvider('sampleAdmins')]
    public function test_on_a_developers_machine_a_wrong_password_for_the_short_name_is_the_ordinary_refusal(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);
        $before = count($this->openSessionsOf($admin));

        $this->signIn($shortName, 'not the password of anybody')
            ->assertStatus(422)->assertJsonPath('error.code', 'signInRefused')->assertJsonPath('error.message', SignInFlows::WRONG);
        $this->assertCount($before, $this->openSessionsOf($admin));
    }

    #[DataProvider('sampleAdmins')]
    public function test_in_a_test_run_and_in_production_the_short_name_is_nobody_and_the_sample_password_is_too_short(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        foreach ([EnvironmentName::Testing, EnvironmentName::Production] as $environment) {
            $this->inEnvironment($environment);
            $before = count($this->openSessionsOf($admin));

            $short = $this->signIn($shortName, $password);
            $full = $this->signIn($address, $password);

            $short->assertStatus(422)->assertJsonPath('error.code', 'signInRefused');
            $full->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort')->assertJsonPath('error.message', PasswordChecks::TOO_SHORT);
            $this->assertCount($before, $this->openSessionsOf($admin), $environment->value);
        }
    }
}
