<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Support\SecondFactorPages\SetUpReturn;
use Database\Fixtures\SecondFactorPagesFixture;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A system admin made on the command line is led from their set-up link through a password and then a
 * second factor, and their role's powers are live only once they have one (docs/design.md OPS-31, SEC-2,
 * SEC-21); removing the last factor of a person who holds a role leaves their powers off.
 */
final class AdminSetUpTest extends SecondFactorPagesTestCase
{
    public function test_a_new_system_admin_is_led_from_the_set_up_link_to_a_second_factor_and_then_has_live_powers(): void
    {
        $address = 'admin-'.Str::lower(Str::random(10)).'@example.org';
        $for = $this->people->person();
        [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $address, '--name' => 'Sample Admin', '--for' => $for->public_id]);
        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(1, preg_match('#https://\S+/signIn/links?\?secret=([A-Za-z0-9_-]{43})#', $output, $printed), $output);

        $this->follow($this->browse('GET', '/signIn/links?secret='.($printed[1] ?? '')));
        $led = $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($led), 'A person who holds a role is led on to set up a second factor.');
        $this->follow($led)->assertStatus(200)->assertSee('Your admin access starts once you set up a second factor.');
        $session = $this->onlySessionOf($address);
        $headers = $this->tokenFor($session);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $secret = $this->secretShown($page);
        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($page), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp($secret)])));

        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);
        $this->assertTrue($this->app->make(SecondFactorPagesFixture::class)->rolePowersLive($address));
        $this->browse('GET', '/signIn/security/secondFactor')->assertDontSee('Your admin access starts once you set up a second factor.');
    }

    public function test_a_role_holder_who_signs_in_from_the_authorization_address_sets_up_a_factor_and_done_returns_to_the_client(): void
    {
        $admin = $this->people->withSignIn();
        $this->givePassword($admin);
        $this->app->make(SystemAdmins::class)->grant($admin);
        $client = $this->callers->client();
        $state = 'state-of-the-sample-client-'.Str::random(8);
        $authorize = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => $state,
            'scope' => 'everything',
        ]);
        $this->browse('GET', $authorize);
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->signInWithPassword($this->addressOf($admin))));
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $codes = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($page), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp($this->secretShown($page))]);

        $this->assertSame(1, preg_match('#<a href="([^"]+)">Done</a>#', (string) $this->follow($codes)->getContent(), $done));
        $doneAt = html_entity_decode($done[1] ?? '', ENT_QUOTES | ENT_HTML5);
        $this->assertSame('/oauth/authorize', parse_url($doneAt, PHP_URL_PATH), 'Done leads back to where the client sent the browser.');
        $returned = $this->browse('GET', $doneAt);

        $returned->assertStatus(302);
        $location = (string) $returned->headers->get('Location');
        $this->assertStringStartsWith($client['returnAddress'].'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertIsString($query['code'] ?? null);
        $this->assertSame($state, $query['state'] ?? null);
    }

    public function test_a_confirm_pressed_again_after_the_codes_page_was_fetched_shows_the_same_codes_and_the_same_done(): void
    {
        $admin = $this->adminSentFromTheAuthorizationAddress();
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $confirm = ['setUp' => $this->setUpIdOn($page), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp($this->secretShown($page))];
        $first = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', $confirm);
        [$shownCodes, $shownDone] = $this->codesAndDoneOn($this->follow($first));

        $second = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', $confirm);

        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($second), 'The second press, landing after the browser fetched the codes for the first, goes to them too.');
        [$codes, $done] = $this->codesAndDoneOn($this->follow($second));
        $this->assertCount(10, $shownCodes);
        $this->assertSame($shownCodes, $codes, 'The same codes are drawn again.');
        $this->assertSame($shownDone, $done, 'With the same Done.');
        $this->assertSame('/oauth/authorize', parse_url($done, PHP_URL_PATH));
        $this->assertSame([[], '/signIn/security/secondFactor'], $this->codesAndDoneOn($this->browse('GET', '/signIn/security/secondFactor/recoveryCodes')), 'A reload shows nothing.');
        $this->assertCount(1, $this->factors->authenticatorsOf($admin));
    }

    public function test_a_first_set_up_long_after_the_sign_in_and_new_codes_after_it_never_lead_to_the_client(): void
    {
        $admin = $this->adminSentFromTheAuthorizationAddress();
        $this->travel(SetUpReturn::LIFE_SECONDS + 60)->seconds();
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $secret = $this->secretShown($page);

        $codes = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($page), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp($secret)]));

        $this->assertTrue($this->factors->isSetUp($admin));
        // The run's other tests may leave a first-party frontend registered, whose home Done then leads to.
        $this->assertContains(parse_url($this->codesAndDoneOn($codes)[1], PHP_URL_PATH), ['/signIn/security/secondFactor', '/'], 'The way on from the sign-in ran out: Done leads to the factors page or the frontend\'s home, never to the client.');
        $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');
        $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($secret)]);
        $later = $this->follow($this->browse('POST', '/signIn/security/secondFactor/recoveryCodes'));
        $this->assertSame('/signIn/security/secondFactor', $this->codesAndDoneOn($later)[1], 'New codes made afterwards lead nowhere else.');
    }

    public function test_a_member_set_up_from_a_link_is_not_led_to_a_second_factor(): void
    {
        $person = $this->people->withSignIn();
        $link = $this->app->make(SignInLinks::class)->issue($person, LinkType::SetUp)->address;

        $this->browse('GET', self::linkPath($link));
        $signedIn = $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertSame('/signIn/security', $this->pathOf($signedIn));
        $this->assertNull($this->step()->getSetUpStep($person));
    }

    public function test_removing_the_last_factor_of_a_role_holder_leaves_their_powers_off(): void
    {
        $made = $this->withAuthenticator();
        $this->app->make(SystemAdmins::class)->grant($made['person']);
        $session = $this->signInWithCode($made);
        $headers = $this->tokenFor($session);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(200);

        $remove = '/signIn/security/secondFactor/authenticators/'.$this->factors->authenticatorsOf($made['person'])[0]->public_id.'/remove';
        $this->browse('POST', $remove);
        $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])]);
        $removed = $this->browse('POST', $remove);

        $this->follow($removed)->assertSee('your role\'s permissions are off until you set one up');
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', '/api/v1/people/'.$made['person']->public_id, headers: $headers)->assertStatus(200);
        $this->assertSame('/signIn/security/secondFactor', $this->step()->getSetUpStep($made['person']));
    }

    /**
     * A system admin with no second factor, signed in with a password from a client's authorization
     * address and led to the factors page.
     */
    private function adminSentFromTheAuthorizationAddress(): Person
    {
        $admin = $this->people->withSignIn();
        $this->givePassword($admin);
        $this->app->make(SystemAdmins::class)->grant($admin);
        $client = $this->callers->client();
        $this->browse('GET', '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-of-the-sample-client-'.Str::random(8),
            'scope' => 'everything',
        ]));
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->signInWithPassword($this->addressOf($admin))));

        return $admin;
    }

    /**
     * The recovery codes a page draws and where its Done leads.
     *
     * @param  TestResponse<Response>  $page  The recovery codes page.
     * @return array{list<string>, string}
     */
    private function codesAndDoneOn(TestResponse $page): array
    {
        $html = (string) $page->getContent();
        preg_match_all('#<li><code>([0-9a-z-]{23})</code></li>#', $html, $codes);
        $this->assertSame(1, preg_match('#<a href="([^"]+)">Done</a>#', $html, $done));

        return [$codes[1], html_entity_decode($done[1] ?? '', ENT_QUOTES | ENT_HTML5)];
    }

    /**
     * The one browser's session of the person who signs in with an address.
     *
     * @param  string  $address  The address.
     */
    private function onlySessionOf(string $address): SignInSession
    {
        $person = $this->app->make(SignInAccounts::class)->byAddress($address);
        $this->assertInstanceOf(Person::class, $person);
        $sessions = $this->sessionsOf($person);
        $this->assertCount(1, $sessions);

        return $sessions[0];
    }

    /**
     * A token a client got for a browser's session, through the authorization code flow.
     *
     * @param  SignInSession  $session  The session.
     * @return array<string, string> The headers that carry it.
     */
    private function tokenFor(SignInSession $session): array
    {
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($session, $client));

        return ['Authorization' => 'Bearer '.$tokens['access_token']];
    }

    /**
     * The secret a set-up page showed.
     *
     * @param  TestResponse<Response>  $page  The set-up page, as first drawn.
     */
    private function secretShown(TestResponse $page): string
    {
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', (string) $page->getContent(), $shown));

        return str_replace(' ', '', ($shown[1] ?? ''));
    }
}
