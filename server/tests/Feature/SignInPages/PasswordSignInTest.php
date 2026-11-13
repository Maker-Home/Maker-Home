<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SignIn\SignInSessionEnd;
use App\Http\Controllers\SignIn\SignInPage;
use App\Http\Middleware\SignInPages\PreventForgery;
use App\Models\SignIn\SignInSession;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Signing in with a password on the sign-in page (docs/design.md API-13, API-14, SEC-16, SEC-18,
 * SEC-20, D167): a right password signs the browser in under a new session id and goes on where it was
 * sent from, the authorization address when a client sent it, which returns a code whose token names
 * that sign-in session; a wrong password, an unknown address and a person with no password are told the
 * same thing after the same work; wrong passwords for one address slow it down and never lock it out;
 * an undeclared field is refused; a form without the forgery secret is refused; and every page carries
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
        $this->follow($signedIn)->assertStatus(200)->assertSee($person->name);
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
            'redirect_uri' => $client['returnAddress'],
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
        $this->assertStringStartsWith($client['returnAddress'].'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($state, $query['state'] ?? null);
        $this->assertIsString($query['code'] ?? null);
        $exchanged = $this->tokenAddress([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'redirect_uri' => $client['returnAddress'],
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ]);
        $exchanged->assertStatus(200);
        $session = $this->openSessionsOf($person)[0];
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$exchanged->json('access_token')])
            ->assertStatus(200)
            ->assertJsonPath('signInSessionId', $session->public_id)
            ->assertJsonPath('personId', $person->public_id);
    }

    public function test_a_wrong_password_an_unknown_address_and_no_password_are_told_the_same_after_the_same_work(): void
    {
        $known = $this->people->withSignIn();
        $this->givePassword($known);
        $withoutPassword = $this->people->withSignIn();
        $answers = [];
        $checks = [];
        foreach ([$this->addressOf($known), 'nobody-'.Str::lower(Str::random(10)).'@example.org', $this->addressOf($withoutPassword)] as $address) {
            $this->cookie = null;
            $this->hasher->checks = 0;
            $answer = $this->signInWithPassword($address, 'not the password of anybody');
            $page = $this->follow($answer);
            $body = (string) preg_replace('/name="_token" value="[^"]+"/', '', str_replace(e($address), '', (string) $page->getContent()));
            $answers[] = [$answer->getStatusCode(), $this->pathOf($answer), $body];
            $checks[] = $this->hasher->checks;
        }

        $this->assertSame($answers[0], $answers[1], 'An unknown address is told what a wrong password is.');
        $this->assertSame($answers[0], $answers[2], 'A person with no password is told the same.');
        $this->assertSame([1, 1, 1], $checks, 'Each answer checked one hash.');
        $this->assertStringContainsString(e(SignInPage::WRONG), $answers[0][2]);
        $this->assertSame([], $this->openSessionsOf($known));
        $this->assertSame([], $this->openSessionsOf($withoutPassword));
    }

    public function test_wrong_passwords_for_one_address_slow_its_answers_from_every_source_and_never_lock_it_out(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 2);
        foreach (['2001:db8:30::1', '2001:db8:31::1', '2001:db8:32::1', '2001:db8:33::1'] as $source) {
            $this->browserAddress = $source;
            $this->signInWithPassword($this->addressOf($person), 'a wrong password tried')->assertStatus(303);
        }

        $this->browserAddress = '2001:db8:34::1';
        $signedIn = $this->signInWithPassword($this->addressOf($person));

        $this->assertSame([0, 0, 0, 500, 1000], $this->pause->waits, 'The answers slow once past the number, and keep slowing.');
        $this->assertSame('/signIn/security', $this->pathOf($signedIn), 'The right password still signs in.');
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

        $answer = $this->browse('POST', '/signIn/password', ['address' => $this->addressOf($person), 'password' => self::PASSWORD, 'remember' => 'yes']);

        $answer->assertStatus(302);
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
        foreach (['/signIn', '/signIn/reset', '/signIn/linkSent', '/signIn/linkNotWorking', '/signIn/signOut', '/signIn/secondFactorUnavailable'] as $page) {
            $this->cookie = null;
            $answer = $this->browse('GET', $page);

            $answer->assertStatus(200);
            $policy = (string) $answer->headers->get('Content-Security-Policy');
            $this->assertStringStartsWith("default-src 'none'; style-src 'self'; img-src 'self';", $policy, $page);
            $this->assertStringContainsString("frame-ancestors 'none'", $policy, $page);
            $this->assertStringContainsString("form-action 'self'", $policy, $page);
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'), $page);
            $this->assertSame('no-referrer', $answer->headers->get('Referrer-Policy'), $page);
            $names = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $answer->headers->getCookies());
            $this->assertSame([self::COOKIE], $names, $page.' sets the one cookie and no forgery cookie.');
            $cookie = $answer->headers->getCookies()[0];
            $this->assertTrue($cookie->isSecure() && $cookie->isHttpOnly() && $cookie->getDomain() === null, $page);
            $body = (string) $answer->getContent();
            $this->assertStringNotContainsStringIgnoringCase('<script', $body, $page);
            $this->assertStringNotContainsStringIgnoringCase('style=', $body, $page);
            $this->assertStringNotContainsStringIgnoringCase('<style', $body, $page);
            $this->assertStringContainsString('<html lang="en" data-bs-theme="dark">', $body, $page.' shows the kit\'s dark theme.');
            $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/vendor/tabler/tabler\.min\.css\?v=\d+">#', $body, $page);
        }
    }

    public function test_over_the_limit_a_person_sees_a_page_with_the_time_to_wait(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 2);
        $answers = [];
        for ($try = 0; $try < 3; $try++) {
            $answers[] = $this->signInWithPassword('someone-'.$try.'@example.org', 'a wrong password tried');
        }

        $answers[2]->assertStatus(429)->assertSee('Too many tries from here.');
        $this->assertGreaterThan(0, (int) $answers[2]->headers->get('Retry-After'));
        $this->assertStringStartsWith('text/html', (string) $answers[2]->headers->get('Content-Type'));
    }
}
