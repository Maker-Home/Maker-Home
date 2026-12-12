<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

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
 * The sample admin's reauthentication through a first-party frontend's dialog (docs/design.md OPS-37, D192,
 * R127): on a developer's machine the sample password gives the reauthentication and records the development
 * sign-in again, so the one answer brings the role's powers back too and the action is done; in
 * production the sample password is refused as too short and gives nothing, exactly as the server's
 * reauthentication page refuses it.
 *
 * The sample admin is one person for the whole run, so each test ends the sessions it opened.
 */
final class SampleAdminTest extends FrontendReauthenticationTestCase
{
    use SampleAdmins;

    public function test_on_a_developers_machine_the_sample_admin_gives_the_reauthentication_with_the_sample_password_and_the_action_is_done(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        try {
            $this->inEnvironment(EnvironmentName::Local);
            $browser = $this->sampleBrowser($admin);
            $this->travel(60)->seconds();
            $reauthenticationId = (string) $this->begin($browser)->json('id');

            $given = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => SampleAdmin::PASSWORD]);

            $given->assertStatus(204);
            $this->assertSame(SignInFactor::Password, $this->reauthentication($reauthenticationId)->given_with);
            $renewed = $this->stored($browser['session'])->provenAt(SignInFactor::DevelopmentSignIn);
            $this->assertNotNull($renewed, 'The development sign-in is recorded again with the reauthentication.');
            $this->assertTrue($renewed->greaterThan(now()->subSeconds(5)));
            $this->callOperation('POST', '/api/v1/clients', ['name' => 'Sample client', 'returnAddresses' => ['https://sample.example.org/back']], $browser['token'])->assertStatus(201);
        } finally {
            $this->endSessionsOf($admin);
        }
    }

    #[DataProvider('sampleAdmins')]
    public function test_in_production_the_sample_password_is_refused_as_too_short_and_gives_no_reauthentication(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        try {
            $this->inEnvironment(EnvironmentName::Local);
            $browser = $this->sampleBrowser($admin);
            $this->inEnvironment(EnvironmentName::Production);
            $reauthenticationId = (string) $this->begin($browser)->json('id');

            $refused = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => $password]);

            $refused->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort');
            $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
        } finally {
            $this->endSessionsOf($admin);
        }
    }

    /**
     * The sample admin signed in as a development sign-in does it, with a token and a browser signed in
     * through the frontend.
     *
     * @param  Person  $admin  The sample admin.
     * @return array{person: Person, session: SignInSession, token: array<string, string>, handle: string}
     */
    private function sampleBrowser(Person $admin): array
    {
        $signedIn = $this->callers->signedIn($admin, secondFactor: false);
        DB::transaction(function () use ($signedIn): void {
            $this->app->make(SignInSessionRepository::class)->verifyFactor($signedIn['session'], SignInFactor::DevelopmentSignIn);
        });

        return [
            'person' => $admin,
            'session' => $signedIn['session'],
            'token' => $signedIn['headers'],
            'handle' => $this->frontends->signedInHandle($this->frontend, $signedIn['session']),
        ];
    }

    /**
     * Run what follows as though in an environment, the services that hold it made afresh.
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
     * End every open browser session of the sample admin, whom the whole run shares.
     *
     * @param  Person  $person  The person.
     */
    private function endSessionsOf(Person $person): void
    {
        DB::transaction(function () use ($person): void {
            $sessions = $this->app->make(SignInSessionRepository::class);
            foreach ((new SignInSession)->newQuery()->where('person_id', $person->id)->whereNull('ended_at')->get() as $session) {
                $sessions->end($session, SignInSessionEnd::SignedOut);
            }
        });
    }
}
