<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Services\SignInPages\PasswordChecks;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\Str;

/**
 * Wrong passwords through a first-party frontend, counted by the address typed and the browser's stated
 * source exactly as the sign-in page counts them, by the same limits (docs/design.md SEC-7, SEC-20, SEC-63,
 * R97): each wrong guess is counted before it is checked and stays counted though the call is refused;
 * past the free guesses the source's next one is held unchecked and answered `overLimit` with the seconds
 * to wait, while another source is checked at once; the wait doubles from two seconds to the longest; and
 * past the day's ceiling for the address only a browser that signed in with it before is checked.
 */
final class WrongPasswordsTest extends FrontendSignInTestCase
{
    private const string WRONG = 'a wrong password tried';

    public function test_past_the_free_guesses_the_source_waits_and_another_source_is_checked_at_once(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 2);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS, 30);
        $this->freezeTime();
        $guesser = self::randomAddress('2001:db8:40', '1');
        $this->browserAddress = $guesser;
        foreach (range(1, 3) as $guess) {
            $this->signIn($this->addressOf($person), self::WRONG)->assertStatus(422)->assertJsonPath('error.code', 'signInRefused');
        }

        $this->hasher->checks = 0;
        $held = $this->signIn($this->addressOf($person));
        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame('2', $held->headers->get('Retry-After'));
        $this->assertStringContainsString('Wait 2 seconds', (string) $held->json('error.message'));
        $this->assertSame(['password'], array_keys((array) $held->json('error.fields')));
        $this->assertSame(0, $this->hasher->checks, 'A held guess is not checked.');
        $this->assertSame([], $this->openSessionsOf($person));

        $this->browserAddress = self::randomAddress('2001:db8:41', '1');
        $this->signIn($this->addressOf($person))->assertStatus(200)->assertJsonPath('state', 'signedIn');

        $this->browserAddress = $guesser;
        $this->travel(2)->seconds();
        $this->signIn($this->addressOf($person))->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    public function test_the_wait_doubles_with_each_guess_past_the_free_ones_and_never_passes_the_longest(): void
    {
        $address = 'waits-'.Str::lower(Str::random(10)).'@example.org';
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS, 5);
        $this->freezeTime();
        $this->signIn($address, 'the free wrong password');
        $waits = [];
        foreach (range(1, 5) as $guess) {
            $this->signIn($address, self::WRONG)->assertStatus(422);
            $waits[] = (int) $this->signIn($address, 'another wrong one')->assertStatus(429)->headers->get('Retry-After');
            $this->travel(60)->seconds();
        }

        $this->assertSame([2, 4, 5, 5, 5], $waits);
    }

    public function test_past_the_days_ceiling_only_a_browser_that_signed_in_with_the_address_before_is_checked(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 5);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_PER_ADDRESS_PER_DAY, 3);
        $own = $this->handleOf($this->signOut($this->signedIn($person)['handle']));
        foreach (range(1, 3) as $source) {
            $this->browserAddress = self::randomAddress('2001:db8:42', (string) $source);
            $this->signIn($this->addressOf($person), self::WRONG)->assertStatus(422);
        }

        $this->browserAddress = self::randomAddress('2001:db8:43', '1');
        $this->hasher->checks = 0;
        $held = $this->signIn($this->addressOf($person));
        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit')->assertJsonPath('error.message', PasswordChecks::PAST_CEILING);
        $this->assertNull($held->headers->get('Retry-After'), 'The ceiling names no wait: a link is the way in.');
        $this->assertSame(0, $this->hasher->checks);

        $this->signIn($this->addressOf($person), handle: $own)->assertStatus(200)->assertJsonPath('state', 'signedIn');

        $this->travel(1)->days();
        $this->travel(1)->minutes();
        $this->signIn($this->addressOf($person))->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    public function test_a_held_answer_is_the_same_for_an_address_on_file_and_one_that_is_not(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->freezeTime();
        $responses = [];
        foreach ([$this->addressOf($person), 'nobody-'.Str::lower(Str::random(10)).'@example.org'] as $address) {
            $this->signIn($address, self::WRONG);
            $this->signIn($address, self::WRONG);
            $responses[] = $this->seen($this->signIn($address, self::WRONG));
        }

        $this->assertSame($responses[0], $responses[1]);
        $this->assertSame(429, $responses[0]['status']);
    }
}
