<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\EnvironmentName;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\PermissionFunction;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\SignInSessionService;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SecondFactor\SecondFactorSettings;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SignIn\FrontendReturnAddresses;
use App\Support\SignIn\SignInSettings;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInPagesSettings;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\SignInPages\SampleAdmins;

/**
 * The second factor given again (docs/design.md SEC-21, SEC-2, R127): a client sends a signed-in person
 * whose role's powers have lapsed to `/signIn/secondFactor/again` with its id, a return address it
 * registered and its state. The step proves the browser's sign-in session and sends the browser back
 * with the state, and the powers are live again; a wrong answer is counted; a browser not signed in at
 * the pages goes back with `error=signInNeeded` and nothing proven; a client or address not registered
 * gets no step; a role holder with no second factor sets one up and is then sent back; and on a
 * development machine everyone, the sample admin and a person with an authenticator alike, gives the
 * password in its place there, and nowhere else.
 */
final class AgainStepTest extends SecondFactorPagesTestCase
{
    use SampleAdmins;

    /** A client's state, as long as a client must send. */
    private const string STATE = 'state-of-the-sample-client-again';

    public function test_powers_lapsed_idle_come_back_when_the_factor_is_given_again_and_the_browser_goes_back_with_the_state(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->grant($made['person']);
        $session = $this->signInWithCode($made);
        [$headers, $client] = $this->tokenFor($session);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
        $this->travel($this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS) + 60)->seconds();
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $page = $this->browse('GET', $this->againAddress($client));

        $page->assertStatus(200)->assertSee('Verify with your second factor to restore your admin access');
        $back = $this->browse('POST', '/signIn/secondFactor/again/code', ['code' => $this->nextCode($made['secret'])]);

        $this->assertSame($client->redirect_uris[0].'?'.http_build_query(['state' => self::STATE]), (string) $back->headers->get('Location'));
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
        $this->assertCount(1, $this->sessionsOf($made['person']), 'The session the browser held was proven; none was started.');
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/secondFactor/again')), 'The way back is used up.');
    }

    public function test_a_frontends_address_as_it_builds_it_is_taken_and_the_browser_goes_back_to_its_reauthentication_return(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $frontend = $this->app->make(ClientService::class)->register('Sample frontend', FrontendReturnAddresses::withReauthentications(['https://frontend.example.org/signIn/return']))->client;
        $returnAddress = 'https://frontend.example.org'.FrontendReturnAddresses::REAUTHENTICATION_PATH;
        // As the reference frontend writes it: its client id, its one return address and a state of 24 random bytes, RFC 3986.
        $state = 'Ab-Cd_Ef0123456789GhIjKlMnOpQrSt';
        $address = '/signIn/secondFactor/again?'.http_build_query(['client' => $frontend->public_id, 'returnAddress' => $returnAddress, 'state' => $state], '', '&', PHP_QUERY_RFC3986);

        $this->browse('GET', $address)->assertStatus(200)->assertSee('Verify with your second factor to restore your admin access');
        $back = $this->browse('POST', '/signIn/secondFactor/again/code', ['code' => $this->nextCode($made['secret'])]);

        $this->assertSame($returnAddress.'?state='.$state, (string) $back->headers->get('Location'));
    }

    public function test_a_wrong_answer_is_counted_on_the_session_and_past_the_free_ones_a_right_one_waits(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        [, $client] = $this->tokenFor($session);
        $this->browse('GET', $this->againAddress($client));

        $wrong = $this->browse('POST', '/signIn/secondFactor/again/code', ['code' => $this->wrongCode($made['secret'])]);
        $this->browse('POST', '/signIn/secondFactor/again/recoveryCode', ['code' => 'aaaaa-aaaaa-aaaaa-aaaaa']);
        $waits = $this->browse('POST', '/signIn/secondFactor/again/code', ['code' => $this->nextCode($made['secret'])]);

        $this->assertSame('/signIn/secondFactor/again', $this->pathOf($wrong));
        $this->assertSame('/signIn/secondFactor/again', $this->pathOf($waits));
        $this->follow($waits)->assertSee('Too many failed attempts');
        $this->assertSame(1, DB::table('security_events')->where('subject', 'secondFactor:session:'.$session->public_id)->count(), 'Counted for the session in which the factor was proven before.');
    }

    public function test_a_browser_not_signed_in_at_the_pages_goes_back_with_sign_in_needed_and_nothing_is_proven(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        [, $client] = $this->tokenFor($session);
        $before = $this->stored($session)->authenticator_code_proven_at;
        $this->cookie = null;

        $back = $this->browse('GET', $this->againAddress($client));

        $this->assertSame($client->redirect_uris[0].'?'.http_build_query(['state' => self::STATE, 'error' => 'signInNeeded']), (string) $back->headers->get('Location'));
        $this->assertEquals($before, $this->stored($session)->authenticator_code_proven_at);
        $this->assertCount(1, $this->sessionsOf($made['person']), 'No sign-in session was started for the browser.');
    }

    public function test_a_client_or_an_address_not_registered_or_a_short_state_gets_no_step_and_nothing_is_kept(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        [, $client] = $this->tokenFor($session);

        foreach ([
            '/signIn/secondFactor/again?'.http_build_query(['client' => str_repeat('A', 22), 'returnAddress' => $client->redirect_uris[0], 'state' => self::STATE]),
            '/signIn/secondFactor/again?'.http_build_query(['client' => $client->public_id, 'returnAddress' => $client->redirect_uris[0].'/elsewhere', 'state' => self::STATE]),
            '/signIn/secondFactor/again?'.http_build_query(['client' => $client->public_id, 'returnAddress' => $client->redirect_uris[0], 'state' => 'short']),
            $this->againAddress($client).'&more=1',
        ] as $address) {
            $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $address)), $address);
        }
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/secondFactor/again/code', ['code' => $this->nextCode($made['secret'])])), 'No way back was kept, so nothing is checked.');
    }

    public function test_a_role_holder_with_no_second_factor_sets_one_up_and_is_then_sent_back_and_one_with_no_role_is_sent_back_at_once(): void
    {
        $admin = $this->people->withSignIn();
        $this->givePassword($admin);
        $this->app->make(SystemAdmins::class)->grant($admin);
        $this->signInWithPassword($this->addressOf($admin));
        [$headers, $client] = $this->tokenFor($this->sessionsOf($admin)[0]);
        $expected = $client->redirect_uris[0].'?'.http_build_query(['state' => self::STATE]);

        $led = $this->browse('GET', $this->againAddress($client));

        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($led));
        $this->follow($led)->assertSee('Your admin access starts once you set up a second factor. Set one up here, and you go straight back.');
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', (string) $page->getContent(), $shown));
        $secret = str_replace(' ', '', ($shown[1] ?? ''));
        $codes = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($page), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp($secret)]);
        $done = (string) $this->follow($codes)->getContent();
        $this->assertStringContainsString('<a href="'.htmlspecialchars($expected, ENT_QUOTES | ENT_HTML5).'">Done</a>', $done, 'Done leads back to the client.');
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);

        $member = $this->people->withSignIn();
        $this->givePassword($member);
        $this->cookie = null;
        $this->signInWithPassword($this->addressOf($member));
        [, $memberClient] = $this->tokenFor($this->sessionsOf($member)[0]);
        $this->assertSame($memberClient->redirect_uris[0].'?'.http_build_query(['state' => self::STATE]), (string) $this->browse('GET', $this->againAddress($memberClient))->headers->get('Location'));
    }

    public function test_a_set_up_confirmed_eleven_minutes_after_arrival_still_leads_back_to_the_client(): void
    {
        [$admin, $client] = $this->roleHolderWithNoFactorSentAgain();
        $expected = $client->redirect_uris[0].'?'.http_build_query(['state' => self::STATE]);
        $this->travel(5)->minutes();
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $this->travel(6)->minutes();

        $done = (string) $this->follow($this->confirmShownApp($page))->getContent();

        $this->assertTrue($this->factors->isSetUp($admin));
        $this->assertStringContainsString('<a href="'.htmlspecialchars($expected, ENT_QUOTES | ENT_HTML5).'">Done</a>', $done, 'The way back is kept while the step it serves is open.');
    }

    public function test_a_way_back_that_lapsed_ends_at_done_on_the_factors_page_saying_to_go_back(): void
    {
        $this->roleHolderWithNoFactorSentAgain();
        $this->travel(AgainReturn::LIFE_SECONDS + 60)->seconds();
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));

        $codes = $this->follow($this->confirmShownApp($page));
        $done = $this->browse('GET', '/signIn/security/secondFactor');

        $this->assertStringContainsString('<a href="/signIn/security/secondFactor">Done</a>', (string) $codes->getContent());
        $done->assertStatus(200)->assertSee(AgainReturn::LAPSED);
    }

    public function test_a_right_code_pressed_twice_at_the_again_step_is_one_answer_recorded_as_the_persons_doing(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        [, $client] = $this->tokenFor($session);
        $this->browse('GET', $this->againAddress($client));
        $code = $this->nextCode($made['secret']);
        $expected = $client->redirect_uris[0].'?'.http_build_query(['state' => self::STATE]);

        $first = $this->browse('POST', '/signIn/secondFactor/again/code', ['code' => $code]);
        $second = $this->browse('POST', '/signIn/secondFactor/again/code', ['code' => $code]);

        $this->assertSame($expected, (string) $first->headers->get('Location'));
        $this->assertSame($expected, (string) $second->headers->get('Location'), 'The second press goes where the first did.');
        $this->assertSame([], $this->log->messages('warning'), 'Nothing was checked again, refused or counted.');
        $reauthentication = DB::table('audit_entries')->where('record_public_id', $session->public_id)->where('action', 'updated')->orderByDesc('sequence')->first(['actor_type', 'actor_person_id', 'sign_in_session_id']);
        $this->assertNotNull($reauthentication);
        $this->assertSame(['person', $made['person']->public_id, $session->public_id], [$reauthentication->actor_type, $reauthentication->actor_person_id, $reauthentication->sign_in_session_id], 'The reauthentication recorded at the step is the person\'s, naming the session.');
    }

    #[DataProvider('sampleAdmins')]
    public function test_on_a_developers_machine_the_sample_admin_brings_the_powers_back_with_the_password_and_elsewhere_is_sent_to_set_up(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);
        $this->signInWithPassword($shortName, $password);
        // Each sample admin is one person for the whole run, and other tests leave sessions of theirs open.
        $sessions = $this->sessionsOf($admin);
        $session = $sessions[count($sessions) - 1];
        [$headers, $client] = $this->tokenFor($session);
        $this->travel($this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS) + 60)->seconds();
        $this->callOperation('GET', $roleOperation, headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $page = $this->browse('GET', $this->againAddress($client));

        $page->assertStatus(200)->assertSee('enter your password to restore admin access');
        $this->assertSame('/signIn/secondFactor/again', $this->pathOf($this->browse('POST', '/signIn/secondFactor/again/password', ['password' => 'not the password'])));
        $back = $this->browse('POST', '/signIn/secondFactor/again/password', ['password' => $password]);
        $this->assertSame($client->redirect_uris[0].'?'.http_build_query(['state' => self::STATE]), (string) $back->headers->get('Location'));
        $this->assertNotNull($this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn));
        $this->callOperation('GET', $roleOperation, headers: $headers)->assertStatus(200);

        $this->inEnvironment(EnvironmentName::Production);
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', $this->againAddress($client))), 'Elsewhere the same person is a role holder with no second factor.');
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/secondFactor/again/password', ['password' => $password])), 'And the password stands in for nothing.');
    }

    public function test_on_a_development_machine_a_person_with_an_authenticator_brings_the_powers_back_with_the_password(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->grant($made['person']);
        $this->inEnvironment(EnvironmentName::Local);
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($made['person']))));
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        [$headers, $client] = $this->tokenFor($sessions[0]);
        $this->travel($this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS) + 60)->seconds();
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $this->browse('GET', $this->againAddress($client))->assertStatus(200)->assertSee('enter your password to restore admin access');
        $back = $this->browse('POST', '/signIn/secondFactor/again/password', ['password' => self::PASSWORD]);

        $this->assertSame($client->redirect_uris[0].'?'.http_build_query(['state' => self::STATE]), (string) $back->headers->get('Location'));
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
    }

    public function test_the_sample_admins_password_held_after_too_many_wrong_ones_proves_nothing_and_is_told_to_wait(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);
        $this->signInWithPassword(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);
        // The sample admin is one person for the whole run, and other tests leave sessions of theirs open.
        $sessions = $this->sessionsOf($admin);
        $session = $sessions[count($sessions) - 1];
        [, $client] = $this->tokenFor($session);
        $this->travel($this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS) + 60)->seconds();
        $this->browse('GET', $this->againAddress($client))->assertStatus(200);
        $proven = $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->freezeTime();
        $this->browse('POST', '/signIn/secondFactor/again/password', ['password' => 'not the password']);
        $this->browse('POST', '/signIn/secondFactor/again/password', ['password' => 'nor is this one']);

        $held = $this->browse('POST', '/signIn/secondFactor/again/password', ['password' => SampleAdmin::PASSWORD]);

        $this->assertSame('/signIn/secondFactor/again', $this->pathOf($held));
        $this->follow($held)->assertSee('too many wrong passwords for this address. Wait 2 seconds');
        $this->assertEquals($proven, $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn), 'A held password stands in for nothing.');
    }

    /**
     * A system admin with a password and no second factor, signed in, whose client has sent the browser to
     * give the second factor again, which led them to set one up; and the client.
     *
     * @return array{0: Person, 1: Client}
     */
    private function roleHolderWithNoFactorSentAgain(): array
    {
        $admin = $this->people->withSignIn();
        $this->givePassword($admin);
        $this->app->make(SystemAdmins::class)->grant($admin);
        $this->signInWithPassword($this->addressOf($admin));
        [, $client] = $this->tokenFor($this->sessionsOf($admin)[0]);
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', $this->againAddress($client))));

        return [$admin, $client];
    }

    /**
     * Confirm the app whose secret a set-up page shows, with its code now.
     *
     * @param  TestResponse<Response>  $page  The set-up page, as first drawn.
     * @return TestResponse<Response>
     */
    private function confirmShownApp(TestResponse $page): TestResponse
    {
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', (string) $page->getContent(), $shown));
        $confirmed = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($page), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp(str_replace(' ', '', ($shown[1] ?? '')))]);
        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($confirmed));

        return $confirmed;
    }

    /**
     * The address a client sends the browser to.
     *
     * @param  Client  $client  The client.
     */
    private function againAddress(Client $client): string
    {
        return '/signIn/secondFactor/again?'.http_build_query(['client' => $client->public_id, 'returnAddress' => $client->redirect_uris[0], 'state' => self::STATE]);
    }

    /**
     * A token a client got for a browser's session, and the client.
     *
     * @param  SignInSession  $session  The session.
     * @return array{0: array<string, string>, 1: Client}
     */
    private function tokenFor(SignInSession $session): array
    {
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($session, $client));

        return [['Authorization' => 'Bearer '.$tokens['access_token']], $client['client']];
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
}
