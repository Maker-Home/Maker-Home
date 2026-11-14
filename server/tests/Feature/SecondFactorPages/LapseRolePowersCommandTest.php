<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\EnvironmentName;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\SignInSessionService;
use App\Support\Database\RuntimeEnvironment;
use Database\Fixtures\SecondFactorPagesFixture;

/**
 * `mh dev lapse-role-powers` (docs/design.md SEC-21, R127): on a developer's machine and in a test run it
 * lapses a signed-in person's role powers at once, through the sign-in sessions' service, so their next
 * call that only a role allows answers `secondFactorNeeded` and the second factor given again brings the
 * powers back; in production it is refused and changes nothing.
 */
final class LapseRolePowersCommandTest extends SecondFactorPagesTestCase
{
    /** A client's state, as long as a client must send. */
    private const string STATE = 'state-of-the-sample-client-lapse';

    public function test_the_persons_powers_lapse_at_once_and_come_back_with_the_second_factor_given_again(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->make($made['person']);
        $session = $this->signInWithCode($made);
        [$headers, $againAddress] = $this->tokenFor($session);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);

        [$exitCode, $output] = $this->runCommand('mh:dev:lapse-role-powers', ['address' => $this->addressOf($made['person'])]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Lapsed the role powers in 1 live sign-in session.', $output);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', '/api/v1/people/'.$made['person']->public_id, headers: $headers)->assertStatus(200);
        $this->assertFalse($this->app->make(SecondFactorPagesFixture::class)->rolePowersLive($this->addressOf($made['person'])));
        $this->assertCount(1, $this->sessionsOf($made['person']), 'No sign-in session was ended.');
        $this->browse('GET', $againAddress)->assertStatus(200);
        $this->browse('POST', '/signIn/secondFactor/again/code', ['code' => $this->nextCode($made['secret'])]);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
    }

    public function test_the_fixture_lapses_them_through_the_same_service(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->make($made['person']);
        [$headers] = $this->tokenFor($this->signInWithCode($made));

        $this->assertSame(1, $this->app->make(SecondFactorPagesFixture::class)->lapseRolePowers($this->addressOf($made['person'])));

        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }

    public function test_production_refuses_the_command_and_nothing_changes(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->make($made['person']);
        [$headers] = $this->tokenFor($this->signInWithCode($made));
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));

        [$exitCode, $output] = $this->runCommand('mh:dev:lapse-role-powers', ['address' => $this->addressOf($made['person'])]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('refused outside a developer\'s machine', $output);
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Testing));
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
    }

    public function test_with_production_bound_the_service_itself_refuses_and_no_stamp_changes(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->make($made['person']);
        $session = $this->signInWithCode($made);
        [$headers] = $this->tokenFor($session);
        $sessions = $this->app->make(SignInSessions::class);
        $before = $sessions->rolePowersUntil($session);
        $this->assertNotNull($before);
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));
        $inProduction = $this->app->build(SignInSessionService::class);

        try {
            $inProduction->lapseRolePowersOf($made['person']);
            $this->fail('The lapse is refused in production, whoever calls it.');
        } catch (\LogicException $refused) {
            $this->assertStringContainsString('developer\'s machine', $refused->getMessage());
        }

        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Testing));
        $this->assertEquals($before, $sessions->rolePowersUntil($session), 'No stamp changed.');
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
    }

    public function test_an_address_nobody_signs_in_with_changes_nothing(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:dev:lapse-role-powers', ['address' => 'nobody-'.bin2hex(random_bytes(4)).'@example.org']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Nobody signs in with that address.', $output);
    }

    /**
     * A token a client got for a browser's session, and the address the client sends the browser to when
     * a call is refused as `secondFactorNeeded`.
     *
     * @param  SignInSession  $session  The session.
     * @return array{0: array<string, string>, 1: string}
     */
    private function tokenFor(SignInSession $session): array
    {
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($session, $client));

        return [
            ['Authorization' => 'Bearer '.$tokens['access_token']],
            '/signIn/secondFactor/again?'.http_build_query(['client' => $client['client']->public_id, 'returnAddress' => $client['returnAddress'], 'state' => self::STATE]),
        ];
    }
}
