<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\EnvironmentName;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\PermissionFunction;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SignIn\ReauthenticationService;
use App\Services\SignIn\SignInSessionService;
use App\Services\SignInPages\PasswordChecks;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SignIn\SignInSettings;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\SignInPages\SampleAdmins;

/**
 * The development sign-in (docs/design.md OPS-37, D192, SEC-21, SEC-59): on a development machine anyone
 * signing in with their password, the sample admin with the sample password among them, has the role's
 * powers live at once, with no second factor asked, recorded as a development sign-in and never as a
 * second factor, and a second factor they set up stays in place; the two timers still run, and signing in
 * again brings the powers back; a reauthentication is given with the password. In a test run as it
 * normally is and in production the sample password is refused outright, as too short, at the sign-in
 * and at the reauthentication (R99), and a person with a second factor is asked for it. The sample
 * password stays too short for anyone but a sample admin, there too. The refusal at the sign-in in a
 * test run and in production is pinned for each sample admin.
 *
 * The sample admin is one person for the whole run, so a test that sets a second factor up on them
 * removes it before it ends.
 */
final class DevelopmentSignInTest extends SecondFactorPagesTestCase
{
    use SampleAdmins;

    public function test_on_a_developers_machine_the_sample_admin_signs_in_with_live_powers_and_no_second_factor_asked(): void
    {
        $admin = $this->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);

        $signedIn = $this->signInWithPassword(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);

        $this->assertSame('/signIn/security', $this->pathOf($signedIn), 'Neither sent to give a second factor nor to set one up.');
        $session = $this->newestSessionOf($admin);
        $this->assertNotNull($session->provenAt(SignInFactor::Password));
        $this->assertNotNull($session->provenAt(SignInFactor::DevelopmentSignIn));
        $this->assertNull($session->secondFactorProvenAt(), 'No second factor is recorded as proven.');
        $headers = $this->tokenFor($session);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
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
            $this->cookie = null;
            $before = count($this->sessionsOf($admin));

            $refused = $this->signInWithPassword($address, $password);

            $this->assertSame('/signIn', $this->pathOf($refused), $environment->value);
            $this->follow($refused)->assertSee(PasswordChecks::TOO_SHORT);
            $this->assertCount($before, $this->sessionsOf($admin), 'Nobody is signed in: '.$environment->value);
        }
    }

    public function test_on_a_developers_machine_another_role_holder_with_the_sample_password_is_not_given_live_powers(): void
    {
        $other = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($other);
        $this->givePassword($other, SampleAdmin::PASSWORD);
        $this->inEnvironment(EnvironmentName::Local);

        $refused = $this->signInWithPassword($this->addressOf($other), SampleAdmin::PASSWORD);

        $this->assertSame('/signIn', $this->pathOf($refused));
        $this->follow($refused)->assertSee(PasswordChecks::TOO_SHORT);
        $this->assertSame([], $this->sessionsOf($other), 'The sample password is too short for anyone but the sample admin.');
    }

    public function test_on_a_development_machine_a_role_holder_with_an_authenticator_signs_in_with_the_password_alone_and_live_powers(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->grant($made['person']);
        $this->inEnvironment(EnvironmentName::Local);

        $signedIn = $this->signInWithPassword($this->addressOf($made['person']));

        $this->assertSame('/signIn/security', $this->pathOf($signedIn), 'Neither sent to give the second factor nor to set one up.');
        $session = $this->newestSessionOf($made['person']);
        $this->assertNotNull($session->provenAt(SignInFactor::DevelopmentSignIn));
        $this->assertNull($session->secondFactorProvenAt(), 'No second factor is recorded as proven.');
        $this->assertNotSame([], $this->factors->authenticatorsOf($made['person']), 'The authenticator set up stays in place.');
        $this->callOperation('GET', '/api/v1/roles', headers: $this->tokenFor($session))->assertStatus(200);
    }

    public function test_outside_a_development_machine_a_role_holder_with_an_authenticator_is_asked_for_it(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->grant($made['person']);
        $this->inEnvironment(EnvironmentName::Testing);

        $asked = $this->signInWithPassword($this->addressOf($made['person']));

        $this->assertSame('/signIn/secondFactor', $this->pathOf($asked));
        $this->assertSame([], $this->sessionsOf($made['person']), 'Nothing is signed in on the password alone.');
    }

    public function test_the_development_sign_ins_powers_lapse_idle_and_signing_in_again_brings_them_back(): void
    {
        $admin = $this->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);
        $this->signInWithPassword(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);
        $headers = $this->tokenFor($this->newestSessionOf($admin));
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);

        $this->travel($this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS) + 60)->seconds();

        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->signInWithPassword(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);
        $this->callOperation('GET', '/api/v1/roles', headers: $this->tokenFor($this->newestSessionOf($admin)))->assertStatus(200);
    }

    public function test_on_a_developers_machine_the_sample_admin_gives_a_reauthentication_with_the_password_and_finishes_the_action(): void
    {
        $admin = $this->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);
        $this->signInWithPassword(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);
        [$headers, $returnAddress] = $this->tokenAndReturnFor($this->newestSessionOf($admin));

        $reauthenticationId = $this->askForReauthentication($returnAddress, $headers);
        $this->browse('GET', '/signIn/reauthentication/'.$reauthenticationId)->assertStatus(200);
        $given = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => SampleAdmin::PASSWORD]);

        $this->assertStringStartsWith($returnAddress.'?', (string) $given->headers->get('Location'));
        $this->assertSame(SignInFactor::Password, $this->reauthentication($reauthenticationId)->given_with, 'The reauthentication says it was given with the password.');
        $this->registerClient($headers)->assertStatus(201);
    }

    public function test_on_a_development_machine_a_person_with_an_authenticator_gives_a_reauthentication_with_the_password(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->grant($made['person']);
        $this->inEnvironment(EnvironmentName::Local);
        $this->signInWithPassword($this->addressOf($made['person']));
        [$headers, $returnAddress] = $this->tokenAndReturnFor($this->newestSessionOf($made['person']));

        $reauthenticationId = $this->askForReauthentication($returnAddress, $headers);
        $this->browse('GET', '/signIn/reauthentication/'.$reauthenticationId)->assertStatus(200);
        $given = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => self::PASSWORD]);

        $this->assertStringStartsWith($returnAddress.'?', (string) $given->headers->get('Location'));
        $this->assertSame(SignInFactor::Password, $this->reauthentication($reauthenticationId)->given_with);
        $this->registerClient($headers)->assertStatus(201);
    }

    #[DataProvider('sampleAdmins')]
    public function test_in_production_the_sample_admins_reauthentication_by_password_is_refused_as_too_short_and_finishes_no_action(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);
        $this->signInWithPassword($shortName, $password);
        [$headers, $returnAddress] = $this->tokenAndReturnFor($this->newestSessionOf($admin));
        $this->inEnvironment(EnvironmentName::Production);

        $reauthenticationId = $this->askForReauthentication($returnAddress, $headers);
        $refused = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => $password]);

        $this->assertSame('/signIn/reauthentication/'.$reauthenticationId, $this->pathOf($refused));
        $this->follow($refused)->assertSee(PasswordChecks::TOO_SHORT);
        $this->assertNull($this->reauthentication($reauthenticationId)->given_with, 'No reauthentication is given.');
        $this->callOperation('GET', $roleOperation, headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }

    /**
     * The sample admin, as the sample data makes them, with the sample password.
     */
    private function sampleAdmin(): Person
    {
        return $this->app->make(SampleAdminFixture::class)->sampleAdmin();
    }

    /**
     * Run what follows as though in an environment: the services that hold the environment, and those
     * that hold them, are made afresh, as a process started there would make them.
     *
     * @param  EnvironmentName  $name  The environment.
     */
    private function inEnvironment(EnvironmentName $name): void
    {
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment($name));
        foreach ([SignInSessionService::class, SignInSessionRepository::class, SessionRolePowers::class, RolePowers::class, PermissionFunction::class, Authorizer::class, ReauthenticationService::class, ReauthenticationRepository::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
    }

    /**
     * The person's newest browser's session that has not ended.
     *
     * @param  Person  $person  The person.
     */
    private function newestSessionOf(Person $person): SignInSession
    {
        $sessions = $this->sessionsOf($person);
        $this->assertNotSame([], $sessions);

        return $sessions[count($sessions) - 1];
    }

    /**
     * A token a client got for a browser's session, through the authorization code flow.
     *
     * @param  SignInSession  $session  The session.
     * @return array<string, string> The headers that carry it.
     */
    private function tokenFor(SignInSession $session): array
    {
        return $this->tokenAndReturnFor($session)[0];
    }

    /**
     * A token a client got for a browser's session, and the client's return address.
     *
     * @param  SignInSession  $session  The session.
     * @return array{0: array<string, string>, 1: string}
     */
    private function tokenAndReturnFor(SignInSession $session): array
    {
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($session, $client));

        return [['Authorization' => 'Bearer '.$tokens['access_token']], $client['returnAddress']];
    }

    /**
     * Ask for a reauthentication for registering a client.
     *
     * @param  string  $returnAddress  The client's return address.
     * @param  array<string, string>  $headers  The caller's token.
     */
    private function askForReauthentication(string $returnAddress, array $headers): string
    {
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'registerClient',
            'pathParameters' => (object) [],
            'returnAddress' => $returnAddress,
            'state' => 'state-of-the-sample-client',
        ], $headers);
        $asked->assertStatus(201);

        return (string) $asked->json('id');
    }

    /**
     * A reauthentication, read afresh.
     *
     * @param  string  $reauthenticationId  Its id.
     */
    private function reauthentication(string $reauthenticationId): Reauthentication
    {
        return (new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail();
    }

    /**
     * Register a client, the action the reauthentication was asked for.
     *
     * @param  array<string, string>  $headers  The caller's token.
     * @return TestResponse<Response>
     */
    private function registerClient(array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/clients', [
            'name' => 'Client '.Str::random(8),
            'returnAddresses' => ['https://client-'.Str::lower(Str::random(8)).'.example.org/back'],
        ], $headers);
    }
}
