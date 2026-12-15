<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SignIn\SignInSessionEnd;
use App\Http\Controllers\SignIn\SignInPage;
use App\Http\Middleware\SignInPages\PreventForgery;
use App\Models\SignIn\SignInSession;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SecondFactorPages\SecondFactorPagesUrls;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\Sessions\SessionTaught;

/**
 * Signing in with a password on the sign-in page (docs/design.md API-13, API-14, SEC-16, SEC-18,
 * SEC-20, D167): a right password signs the browser in under a new session id and goes on where it was
 * sent from, the authorization address when a client sent it, which returns a code whose token names
 * that sign-in session; a wrong password, an unknown address and a person with no password are told the
 * same thing after the same work; wrong passwords for one address slow it down and never lock it out;
 * a person who holds a role or teaches a class and has no second factor is led to set one up; an
 * undeclared field is refused; a form without the forgery secret is refused; and every page carries
 * the pages' headers and one cookie.
 */
final class PasswordSignInTest extends SignInPagesTestCase
{
    public function test_a_right_password_signs_the_browser_in_under_a_new_session_id(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->browse('GET', '/signIn')->assertStatus(200);
        $before = $this->cookie;

        $signedIn = $this->signInWithPassword(strtoupper($this->addressOf($person)));

        $this->assertSame('/signIn/security', $this->pathOf($signedIn));
        $this->assertNotNull($before);
        $this->assertNotNull($this->cookie);
        $this->assertNotSame($before, $this->cookie, 'Signing in gives the browser a new session id.');
        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->password_proven_at);
        $this->follow($signedIn)->assertStatus(200)->assertSee($person->display_name);
    }

    public function test_a_finished_sign_in_returns_a_code_to_the_client_and_its_token_names_the_sign_in_session(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $client = $this->callers->client();
        $verifier = Str::random(64);
        $state = 'state-'.Str::random(16);
        $authorize = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['redirectUri'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => $state,
            'scope' => 'everything',
        ]);

        $sentToSignIn = $this->browse('GET', $authorize);
        $this->assertSame('/signIn', $this->pathOf($sentToSignIn));
        $this->follow($sentToSignIn)->assertStatus(200);
        $signedIn = $this->signInWithPassword($this->addressOf($person));
        $back = $this->pathOf($signedIn);
        $this->assertSame('/oauth/authorize', parse_url($back, PHP_URL_PATH), 'The browser goes back to the authorization address it was sent from.');
        parse_str((string) parse_url($back, PHP_URL_QUERY), $kept);
        parse_str((string) parse_url($authorize, PHP_URL_QUERY), $sent);
        ksort($kept);
        ksort($sent);
        $this->assertSame($sent, $kept, 'It goes back with the request it was sent with.');
        $returned = $this->follow($signedIn);

        $returned->assertStatus(302);
        $location = (string) $returned->headers->get('Location');
        $this->assertStringStartsWith($client['redirectUri'].'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($state, $query['state'] ?? null);
        $this->assertIsString($query['code'] ?? null);
        $exchanged = $this->tokenAddress([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'redirect_uri' => $client['redirectUri'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ]);
        $exchanged->assertStatus(200);
        $session = $this->openSessionsOf($person)[0];
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$exchanged->json('access_token')])
            ->assertStatus(200)
            ->assertJsonPath('signInSessionId', $session->public_id)
            ->assertJsonPath('person.id', $person->public_id);
    }

    public function test_a_wrong_password_an_unknown_address_and_no_password_are_told_the_same_after_the_same_work(): void
    {
        $known = $this->people->withSignIn();
        $this->givePassword($known);
        $withoutPassword = $this->people->withSignIn();
        $responses = [];
        $checks = [];
        foreach ([$this->addressOf($known), 'nobody-'.Str::lower(Str::random(10)).'@example.org', $this->addressOf($withoutPassword)] as $address) {
            $this->cookie = null;
            $this->hasher->checks = 0;
            $response = $this->signInWithPassword($address, 'not the password of anybody');
            $page = $this->follow($response);
            $body = (string) preg_replace(['/name="_token" value="[^"]+"/', '/data-options="[^"]+"/'], '', str_replace(e($address), '', (string) $page->getContent()));
            $responses[] = [$response->getStatusCode(), $this->pathOf($response), $body];
            $checks[] = $this->hasher->checks;
        }

        $this->assertSame($responses[0], $responses[1], 'An unknown address is told what a wrong password is.');
        $this->assertSame($responses[0], $responses[2], 'A person with no password is told the same.');
        $this->assertSame([1, 1, 1], $checks, 'Each answer checked one hash.');
        $this->assertStringContainsString(e(SignInPage::WRONG), $responses[0][2]);
        $this->assertSame([], $this->openSessionsOf($known));
        $this->assertSame([], $this->openSessionsOf($withoutPassword));
    }

    public function test_a_role_holder_with_no_second_factor_is_led_to_set_one_up_and_the_client_is_kept_for_after(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->app->make(SystemAdmins::class)->grant($person);
        $client = $this->callers->client();
        $authorize = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['redirectUri'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-'.Str::random(16),
            'scope' => 'everything',
        ]);
        $this->browse('GET', $authorize);

        $signedIn = $this->signInWithPassword($this->addressOf($person));

        $this->assertSame(SecondFactorPagesUrls::FACTORS, $this->pathOf($signedIn));
        $this->assertCount(1, $this->openSessionsOf($person), 'The browser is signed in.');
        $this->assertStringStartsWith('/oauth/authorize?', (string) data_get($this->sessionValues(), 'secondFactorPages.setUpReturn.address'), 'The client is kept for when the person has set one up.');
    }

    public function test_a_person_who_teaches_a_class_and_has_no_second_factor_is_led_to_set_one_up(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->app->make(SessionTaught::class)->by($person);

        $signedIn = $this->signInWithPassword($this->addressOf($person));

        $this->assertSame(SecondFactorPagesUrls::FACTORS, $this->pathOf($signedIn));
        $page = $this->browse('GET', SecondFactorPagesUrls::FACTORS)->assertStatus(200);
        $page->assertSee('data-testid="teaching-needs-second-factor"', false)->assertDontSee('data-testid="role-needs-second-factor"', false);
    }

    public function test_a_person_who_teaches_a_private_class_is_led_and_one_who_teaches_a_canceled_class_or_hosts_an_event_nobody_registers_for_is_not(): void
    {
        $private = $this->people->withSignIn();
        $this->givePassword($private);
        $this->app->make(SessionTaught::class)->privateBy($private);
        $this->assertSame(SecondFactorPagesUrls::FACTORS, $this->pathOf($this->signInWithPassword($this->addressOf($private))), 'A private class counts as any other.');

        $canceled = $this->people->withSignIn();
        $this->givePassword($canceled);
        $this->app->make(SessionTaught::class)->canceledBy($canceled);
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($canceled))), 'A canceled class counts for nothing.');

        $host = $this->people->withSignIn();
        $this->givePassword($host);
        $this->app->make(SessionTaught::class)->hostedWithoutRegistration($host);
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($host))), 'An event nobody registers for here has no roster to take.');
    }

    public function test_a_person_with_no_role_is_not_led_to_set_up_a_second_factor(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))));
    }

    public function test_past_the_free_guesses_one_source_is_held_unchecked_until_a_short_wait_ends_and_another_source_is_checked_at_once(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 2);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS, 30);
        $this->freezeTime();
        $this->browserAddress = self::randomAddress('2001:db8:30', '1');
        foreach (range(1, 3) as $guess) {
            $this->cookie = null;
            $this->signInWithPassword($this->addressOf($person), 'a wrong password tried')->assertStatus(303);
        }

        $this->cookie = null;
        $this->hasher->checks = 0;
        $held = $this->signInWithPassword($this->addressOf($person));
        $this->assertSame('/signIn', $this->pathOf($held), 'The guessing source\'s right password is held while the wait runs.');
        $this->follow($held)->assertSee('too many wrong passwords for this address. Wait 2 seconds');
        $this->assertSame(0, $this->hasher->checks, 'A held guess is not checked.');
        $this->assertSame([], $this->openSessionsOf($person));

        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:34', '1');
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))), 'A source that has not guessed wrong is checked with no wait.');

        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:30', '1');
        $this->travel(2)->seconds();
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))), 'Once the wait ends the right password signs in.');
    }

    public function test_the_owner_signs_in_while_another_source_keeps_guessing_as_each_wait_ends(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS, 30);
        $this->freezeTime();
        $guesser = self::randomAddress('2001:db8:35', '1');
        $owner = self::randomAddress('2001:db8:36', '1');
        $signedIn = [];
        foreach (range(1, 4) as $round) {
            $this->cookie = null;
            $this->browserAddress = $guesser;
            $this->signInWithPassword($this->addressOf($person), 'a wrong password tried');
            $this->cookie = null;
            $this->browserAddress = $owner;
            $signedIn[] = $this->pathOf($this->signInWithPassword($this->addressOf($person)));
            $this->travel(30)->seconds();
        }

        $this->assertSame(array_fill(0, 4, '/signIn/security'), $signedIn);
    }

    public function test_past_the_days_ceiling_of_wrong_guesses_only_a_browser_that_signed_in_before_checks_a_password_and_a_link_still_works(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 5);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_PER_ADDRESS_PER_DAY, 3);
        $this->browserAddress = self::randomAddress('2001:db8:37', '1');
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/signOut');
        $own = $this->cookie;
        foreach (range(1, 3) as $source) {
            $this->cookie = null;
            $this->browserAddress = self::randomAddress('2001:db8:38', (string) $source);
            $this->signInWithPassword($this->addressOf($person), 'a wrong password tried');
        }

        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:39', '1');
        $this->hasher->checks = 0;
        $held = $this->signInWithPassword($this->addressOf($person));
        $this->assertSame('/signIn', $this->pathOf($held), 'A new source is not checked past the ceiling.');
        $this->assertSame(0, $this->hasher->checks);
        $this->follow($held)->assertSee('too many wrong passwords for this address today');

        $this->cookie = $own;
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))), 'The owner\'s browser is still checked.');
        $this->browse('POST', '/signIn/signOut');

        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:39', '2');
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $this->follow($this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person))));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/emailedLink')), 'An emailed link still signs in.');

        $this->travel(1)->days();
        $this->travel(1)->minutes();
        $this->cookie = null;
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))), 'The next day a new source is checked.');
    }

    public function test_a_known_browsers_count_of_wrong_passwords_outlives_signing_out(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 5);
        $this->freezeTime();
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/signOut');
        foreach (range(1, 5) as $guess) {
            $this->signInWithPassword($this->addressOf($person), 'a wrong password tried');
        }
        $this->browse('POST', '/signIn/signOut');
        $this->signInWithPassword($this->addressOf($person), 'a sixth wrong one');

        $this->hasher->checks = 0;
        $held = $this->signInWithPassword($this->addressOf($person));
        $this->assertSame('/signIn', $this->pathOf($held), 'The sixth guess claimed a wait that signing out did not end.');
        $this->assertSame(0, $this->hasher->checks);
    }

    public function test_the_wait_grows_with_each_guess_past_the_free_ones_and_never_passes_the_longest(): void
    {
        $address = 'waits-'.Str::lower(Str::random(10)).'@example.org';
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS, 5);
        $this->freezeTime();
        $this->signInWithPassword($address, 'the free wrong password');
        $waits = [];
        foreach (range(1, 5) as $guess) {
            $this->cookie = null;
            $this->signInWithPassword($address, 'a wrong password tried');
            $this->cookie = null;
            $words = (string) $this->follow($this->signInWithPassword($address, 'another wrong one'))->getContent();
            $waits[] = preg_match('/Wait (\d+) seconds/', $words, $found) === 1 ? (int) $found[1] : 0;
            $this->travel(60)->seconds();
        }

        $this->assertSame([2, 4, 5, 5, 5], $waits);
    }

    public function test_a_held_answer_is_the_same_for_an_address_on_file_and_one_that_is_not(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->freezeTime();
        $responses = [];
        foreach ([$this->addressOf($person), 'nobody-'.Str::lower(Str::random(10)).'@example.org'] as $address) {
            foreach (range(1, 2) as $guess) {
                $this->cookie = null;
                $this->signInWithPassword($address, 'a wrong password tried');
            }
            $this->cookie = null;
            $page = $this->follow($this->signInWithPassword($address, 'a wrong password tried'));
            $responses[] = (string) preg_replace(['/name="_token" value="[^"]+"/', '/data-options="[^"]+"/'], '', str_replace(e($address), '', (string) $page->getContent()));
        }

        $this->assertSame($responses[0], $responses[1]);
        $this->assertStringContainsString('Wait', $responses[0]);
    }

    public function test_a_browser_that_signed_in_with_the_address_before_is_not_held_by_guesses_made_elsewhere(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/signOut');
        $own = $this->cookie;
        foreach (range(1, 3) as $guess) {
            $this->cookie = null;
            $this->signInWithPassword($this->addressOf($person), 'a wrong password tried');
        }

        $this->cookie = $own;
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))), 'The owner\'s browser signs in while strangers wait.');
    }

    public function test_signing_in_again_ends_the_session_the_browser_held(): void
    {
        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        $this->givePassword($first);
        $this->givePassword($second);
        $this->signInWithPassword($this->addressOf($first));
        $held = $this->openSessionsOf($first)[0];

        $this->signInWithPassword($this->addressOf($second));

        $this->assertSame(SignInSessionEnd::SignedOut, (new SignInSession)->newQuery()->whereKey($held->id)->firstOrFail()->end_reason);
        $this->assertCount(1, $this->openSessionsOf($second));
    }

    public function test_a_field_the_form_does_not_declare_is_refused_and_signs_nobody_in(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $response = $this->browse('POST', '/signIn/password', ['address' => $this->addressOf($person), 'password' => self::PASSWORD, 'remember' => 'yes']);

        $response->assertStatus(302);
        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertSame(0, $this->hasher->checks);
    }

    public function test_a_form_sent_without_the_forgery_secret_is_refused_and_one_with_it_passes(): void
    {
        $this->app->bind(PreventForgery::class, static fn (Application $app): PreventForgery => new class($app, $app->make(Encrypter::class)) extends PreventForgery
        {
            /**
             * The check is made under the tests too.
             */
            #[\Override]
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $form = (string) $this->browse('GET', '/signIn')->getContent();
        $this->assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $form, $found));

        $forged = $this->browse('POST', '/signIn/password', ['address' => $this->addressOf($person), 'password' => self::PASSWORD], ['HTTP_SEC_FETCH_SITE' => 'same-site']);
        $forged->assertStatus(419)->assertSee('The form was open too long, or did not come from this page.');
        $this->assertSame([], $this->openSessionsOf($person));

        $passed = $this->browse('POST', '/signIn/password', ['address' => $this->addressOf($person), 'password' => self::PASSWORD, '_token' => $found[1] ?? '']);
        $this->assertSame('/signIn/security', $this->pathOf($passed));
    }

    public function test_every_page_carries_the_policy_no_store_no_referrer_and_one_cookie_and_no_script_or_inline_style(): void
    {
        foreach (['/signIn', '/signIn/reset', '/signIn/linkSent', '/signIn/linkNotWorking', '/signIn/signOut'] as $page) {
            $this->cookie = null;
            $response = $this->browse('GET', $page);

            $response->assertStatus(200);
            $policy = (string) $response->headers->get('Content-Security-Policy');
            $this->assertStringStartsWith("default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self';", $policy, $page);
            $this->assertStringContainsString("frame-ancestors 'none'", $policy, $page);
            $this->assertStringContainsString("form-action 'self'", $policy, $page);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $page);
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'), $page);
            $names = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());
            $this->assertSame([self::COOKIE], $names, $page.' sets the one cookie and no forgery cookie.');
            $cookie = $response->headers->getCookies()[0];
            $this->assertTrue($cookie->isSecure() && $cookie->isHttpOnly() && $cookie->getDomain() === null, $page);
            $body = (string) $response->getContent();
            if ($page === '/signIn') {
                // The sign-in page loads the pages' one script, for its passkey (SEC-70), from this server, and nothing inline.
                $this->assertSame(1, preg_match_all('#<script src="/assets/signIn/passkey\.js\?v=\d+" defer></script>#', $body), $page);
                $body = (string) preg_replace('#<script src="/assets/signIn/passkey\.js\?v=\d+" defer></script>#', '', $body);
            }
            $this->assertStringNotContainsStringIgnoringCase('<script', $body, $page);
            $this->assertStringNotContainsStringIgnoringCase('style=', $body, $page);
            $this->assertStringNotContainsStringIgnoringCase('<style', $body, $page);
            $this->assertStringContainsString('<html lang="en" data-bs-theme="light">', $body, $page.' shows the kit\'s light theme.');
            $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/vendor/tabler/tabler\.min\.css\?v=\d+">#', $body, $page);
            $this->assertMatchesRegularExpression('#<link rel="icon" type="image/svg\+xml" href="/assets/icon\.svg\?v=\d+">#', $body, $page.' names its own icon, so a browser asks for no other.');
        }
        $this->assertStringStartsWith('<svg ', (string) file_get_contents(public_path('assets/icon.svg')), 'The icon it names is there.');
    }

    public function test_over_the_limit_a_person_sees_a_page_with_the_time_to_wait(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 2);
        $responses = [];
        for ($try = 0; $try < 3; $try++) {
            $responses[] = $this->signInWithPassword('someone-'.$try.'@example.org', 'a wrong password tried');
        }

        $responses[2]->assertStatus(429)->assertSee('Too many attempts from here.');
        $this->assertGreaterThan(0, (int) $responses[2]->headers->get('Retry-After'));
        $this->assertStringStartsWith('text/html', (string) $responses[2]->headers->get('Content-Type'));
    }
}
