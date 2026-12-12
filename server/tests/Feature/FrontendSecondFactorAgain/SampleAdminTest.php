<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorAgain;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\EnvironmentName;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\PermissionFunction;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SignIn\SignInSessionService;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SignInPages\SampleAdmins;

/**
 * The sample admin of a developer's machine gives the second factor again on a first-party frontend
 * exactly as on the server's step page (docs/design.md OPS-37, D192, R127, SEC-21): there, and only there,
 * the one way is the password, and the sample password records the development sign-in again, which
 * brings the powers back. Anywhere else the sample admin is a role holder with no second factor, who is
 * told a set-up is due, and the sample password brings nothing back.
 *
 * The sample admin is one person for the whole run, so each test ends the sessions it started.
 */
final class SampleAdminTest extends AgainTestCase
{
    use SampleAdmins;

    public function test_on_a_developers_machine_the_sample_admin_is_asked_the_password_alone_and_it_brings_the_powers_back(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        try {
            $this->inEnvironment(EnvironmentName::Local);
            $browser = $this->signedInWithTheSamplePassword($admin);
            $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(200);
            $this->idleUntilPowersPause();
            $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

            $begun = $this->begin($browser);
            $wrong = $this->give($browser, ['way' => 'password', 'answer' => 'not the password at all']);
            $given = $this->give($browser, ['way' => 'password', 'answer' => SampleAdmin::PASSWORD]);

            $begun->assertStatus(200)->assertExactJson(['state' => 'ask', 'ways' => ['password'], 'passkeyOptions' => null, 'elsewhere' => false]);
            $wrong->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.answer', 'That is not your password.');
            $given->assertStatus(204);
            $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(200);
            $this->assertNowhere(['not the password at all'], [(string) $wrong->getContent()]);
        } finally {
            $this->endSessionsOf($admin);
        }
    }

    #[DataProvider('sampleAdmins')]
    public function test_anywhere_but_a_developers_machine_the_sample_admin_is_told_a_set_up_is_due_and_the_sample_password_brings_nothing_back(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        try {
            $this->inEnvironment(EnvironmentName::Local);
            $browser = $this->signedInWithTheSamplePassword($admin);
            $this->idleUntilPowersPause();

            foreach ([EnvironmentName::Testing, EnvironmentName::Production] as $environment) {
                $this->inEnvironment($environment);

                $this->begin($browser)->assertStatus(200)->assertExactJson(['state' => 'setUpDue', 'ways' => [], 'passkeyOptions' => null, 'elsewhere' => false]);
                $this->give($browser, ['way' => 'password', 'answer' => $password])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
                $this->callOperation('GET', $roleOperation, headers: $browser['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
            }
        } finally {
            $this->endSessionsOf($admin);
        }
    }

    /**
     * The sample admin signed in with the sample password on a developer's machine, as the sign-in does
     * there: the password and the development sign-in recorded on a new browser's session, with a token
     * for it and a handle signed in to it.
     *
     * @param  Person  $admin  The sample admin.
     * @return array{session: SignInSession, headers: array<string, string>, handle: string}
     */
    private function signedInWithTheSamplePassword(Person $admin): array
    {
        $sessions = $this->app->make(SignInSessionRepository::class);
        $session = $sessions->verifyFactor($sessions->start($admin, SignInFactor::Password, 'Sample browser', '203.0.113.40'), SignInFactor::DevelopmentSignIn);
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($session, $client));

        return [
            'session' => $session,
            'headers' => ['Authorization' => 'Bearer '.$tokens['access_token']],
            'handle' => $this->frontends->signedInHandle($this->frontend, $session),
        ];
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
        foreach ([SignInSessionService::class, SignInSessionRepository::class, SessionRolePowers::class, RolePowers::class, PermissionFunction::class, Authorizer::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
    }

    /**
     * End every browser's session of the sample admin's that has not ended, so the run's other tests that
     * read that person's sessions find none of this test's.
     *
     * @param  Person  $person  The person.
     */
    private function endSessionsOf(Person $person): void
    {
        DB::transaction(function () use ($person): void {
            foreach ($this->openSessionsOf($person) as $session) {
                $this->app->make(SignInSessionRepository::class)->end($session, SignInSessionEnd::SignedOut);
            }
        });
    }
}
