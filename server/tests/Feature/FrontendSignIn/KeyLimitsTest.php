<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Support\FirstParty\FirstPartySettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\KeyAttemptSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The numbers a first-party frontend's sign-in is held to (docs/design.md SEC-7, SEC-28, SEC-63), one test
 * for each: the sign-in class's calls a minute from one stated source; the key's password checks a minute
 * for browsers not known to the address typed, past which a known browser goes on; and the browsers one
 * key opens a minute, past which a call with no handle is refused. Each past its number is `overLimit`
 * with the seconds to wait, and checks no password.
 */
final class KeyLimitsTest extends FrontendSignInTestCase
{
    public function test_past_the_sign_in_class_number_one_stated_source_is_refused_and_another_goes_on(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 2);
        $handle = $this->newHandle();
        foreach (range(1, 2) as $try) {
            $this->signIn('someone-'.$try.'@example.org', 'a wrong password tried', $handle)->assertStatus(422);
        }
        $this->hasher->checks = 0;

        $over = $this->signIn('someone-3@example.org', 'a wrong password tried', $handle);
        $this->browserAddress = self::randomAddress('2001:db8:50', '1');
        $other = $this->signIn('someone-3@example.org', 'a wrong password tried', $handle);

        $over->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $over->headers->get('Retry-After'));
        $other->assertStatus(422)->assertJsonPath('error.code', 'signInRefused');
        $this->assertSame(1, $this->hasher->checks, 'Only the call within the number checks a password.');
    }

    public function test_past_its_password_checks_a_key_from_elsewhere_is_refused_for_strangers_and_a_known_browser_goes_on(): void
    {
        $this->settings->set(KeyAttemptSettings::PASSWORD_CHECKS_PER_MINUTE, 1);
        $signedIn = $this->signedIn();
        $known = $this->handleOf($this->signOut($signedIn['handle']));
        $this->hasher->checks = 0;

        $this->browserAddress = self::randomAddress('2001:db8:51', '1');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.78']);
        $stranger = $this->signIn($this->addressOf($signedIn['person']));
        $owner = $this->signIn($this->addressOf($signedIn['person']), handle: $known);
        $this->withServerVariables([]);

        $stranger->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $stranger->headers->get('Retry-After'));
        $owner->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertSame(1, $this->hasher->checks, 'The stranger\'s password is not checked.');
        $this->assertSame(1, $this->eventsAbout(SecurityEventType::KeyPasswordChecksOverLimit));
    }

    public function test_past_its_password_checks_strangers_through_the_frontend_server_lock_nobody_out(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(KeyAttemptSettings::PASSWORD_CHECKS_PER_MINUTE, 2);
        foreach (range(1, 4) as $source) {
            $this->browserAddress = self::randomAddress('2001:db8:52', (string) $source);
            $this->signIn('made-up-'.$source.'-'.Str::lower(Str::random(6)).'@example.org', 'a wrong password tried')->assertStatus(422);
        }
        $this->hasher->checks = 0;

        $this->browserAddress = self::randomAddress('2001:db8:53', '1');
        $owner = $this->signIn($this->addressOf($person));

        $owner->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertSame(1, $this->hasher->checks, 'The owner\'s password is checked in a new browser.');
        $this->assertSame(3, $this->eventsAbout(SecurityEventType::KeyPasswordChecksOverLimit));
        $words = 'A frontend\'s key is past its number of password checks for browsers not known to the address';
        $this->assertCount(1, array_filter($this->log->messages('error'), static fn (string $line): bool => $line === $words), 'One error line for the key, not one a call.');
    }

    public function test_past_its_browsers_a_minute_a_key_is_refused_a_new_browser_and_one_it_knows_goes_on(): void
    {
        $this->settings->set(FirstPartySettings::BROWSERS_PER_KEY_PER_MINUTE, 1);
        $address = 'nobody-'.Str::lower(Str::random(10)).'@example.org';
        $this->signIn($address, 'a wrong password tried')->assertStatus(422);
        $known = $this->newHandle();
        // Only from an address the key is not established at is a new browser refused on the key's count.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.31']);
        $this->hasher->checks = 0;

        $second = $this->signIn($address, 'a wrong password tried');
        $again = $this->signIn($address, 'a wrong password tried', $known);

        $second->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $again->assertStatus(422)->assertJsonPath('error.code', 'signInRefused');
        $this->assertSame(1, $this->hasher->checks, 'The refused browser\'s password is not checked.');
        $this->assertSame(1, $this->eventsAbout(SecurityEventType::KeyBrowsersOverLimit));
    }

    /**
     * The count of the security events of a type against the frontend's key.
     *
     * @param  SecurityEventType  $type  The type.
     */
    private function eventsAbout(SecurityEventType $type): int
    {
        return (int) DB::table('security_events')->where('type', $type->value)->where('subject', $this->frontend->key->public_id)->sum('count');
    }
}
